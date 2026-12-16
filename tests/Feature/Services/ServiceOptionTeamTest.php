<?php

namespace Tests\Feature\Services;

use App\Actions\SyncServiceOptionsAction;
use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Category;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Services\OnlineBookingCheckoutService;
use App\Support\AgentServiceOptions;
use App\Support\CurrentStore;
use App\Support\StoreContextPreference;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Variantes por equipa: cada técnica pode fazer só algumas variantes de um serviço.
 */
class ServiceOptionTeamTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private Agent $ana;

    private Agent $rita;

    private Service $gel;

    private Service $simples;

    /** @var array<string, int> */
    private array $opt;

    protected function setUp(): void
    {
        parent::setUp();

        // Terça-feira, de manhã
        $this->travelTo(Carbon::parse('2026-11-17 09:00', 'Europe/Lisbon'));

        $org = Organization::query()->create(['name' => 'Org Variantes', 'slug' => 'org-variantes', 'status' => 'active']);
        $this->store = Store::query()->create([
            'organization_id' => $org->id, 'name' => 'Loja Variantes', 'slug' => 'loja-variantes', 'timezone' => 'Europe/Lisbon',
        ]);
        $this->admin = $this->member($org, 'Admin', User::ROLE_ADMIN)[0];
        $this->ana = $this->member($org, 'Ana', User::ROLE_PRESTADOR)[1];
        $this->rita = $this->member($org, 'Rita', User::ROLE_PRESTADOR)[1];

        $category = Category::query()->create([
            'organization_id' => $org->id, 'store_id' => $this->store->id, 'name' => 'Unhas', 'sort_order' => 1,
        ]);
        $make = fn (string $name, int $order): Service => Service::query()->create([
            'organization_id' => $org->id, 'store_id' => $this->store->id, 'category_id' => $category->id,
            'name' => $name, 'duration' => 60, 'price' => 20, 'online_price' => 20, 'sort_order' => $order,
        ]);
        $this->gel = $make('Verniz gel', 1);
        $this->simples = $make('Manicure simples', 2);
        foreach ([$this->gel, $this->simples] as $service) {
            $service->agents()->sync([$this->ana->id, $this->rita->id]);
        }
        $this->saveOptions([
            ['name' => 'Curto', 'duration' => 60, 'price' => 20, 'online_price' => 20, 'sort_order' => 0, 'is_baseline' => true],
            ['name' => 'Longo', 'duration' => 90, 'price' => 30, 'online_price' => 30, 'sort_order' => 1],
            ['name' => 'Nail art', 'duration' => 15, 'price' => 5, 'online_price' => 5, 'sort_order' => 2, 'type' => 'addon'],
        ]);
    }

    /** @return array{0: User, 1: Agent} */
    private function member(Organization $org, string $name, string $role): array
    {
        $user = User::query()->create([
            'name' => $name, 'email' => strtolower($name).'@variantes.test', 'password' => Hash::make('password'),
            'role' => $role, 'organization_id' => $org->id,
        ]);
        $user->stores()->sync([$this->store->id]);
        $agent = Agent::query()->create([
            'user_id' => $user->id, 'store_id' => $this->store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE,
            'visible_in_booking' => true, 'visible_in_agenda' => true, 'booking_slug' => strtolower($name),
        ]);

        return [$user, $agent];
    }

    /** @param list<array<string, mixed>> $rows */
    private function saveOptions(array $rows): void
    {
        app(SyncServiceOptionsAction::class)->execute($this->gel, true, $rows);
        $this->opt = $this->gel->options()->pluck('id', 'name')->map(fn ($id) => (int) $id)->all();
    }

    /** @param list<string> $names */
    private function exclude(Agent $agent, array $names): void
    {
        foreach ($names as $name) {
            DB::table('agent_service_option_exclusions')->insert([
                'agent_id' => $agent->id, 'service_option_id' => $this->opt[$name], 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** @return list<string> */
    private function excludedNames(Agent $agent): array
    {
        $ids = AgentServiceOptions::excludedByAgent([$agent->id])[$agent->id] ?? [];

        return array_values(array_keys(array_intersect($this->opt, $ids)));
    }

    private function asAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id]);
    }

    /**
     * @param  array<int, list<int>>  $services
     * @param  array<int, list<int>>  $options
     */
    private function saveMatrix(array $services, array $options)
    {
        return $this->asAdmin()->post(route('services.tecnicos.sync'), [
            StoreContextPreference::QUERY_STORE => $this->store->id,
            'matrix' => json_encode(['services' => $services, 'options' => $options]),
        ]);
    }

    /** @return list<int> */
    private function gelAgentIds(): array
    {
        return $this->gel->agents()->orderBy('agents.id')->pluck('agents.id')->map(fn ($id) => (int) $id)->all();
    }

    private function marcacao(Agent $agent, string $option): CalendarEvent
    {
        $client = Client::query()->create([
            'organization_id' => $this->store->organization_id, 'store_id' => $this->store->id,
            'name' => 'Cliente', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        $event = CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $client->id, 'user_id' => $agent->user_id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => CalendarEvent::STATUS_AGENDADO,
            'title' => 'Cliente', 'start_at' => now()->addDay(), 'end_at' => now()->addDay()->addHour(),
            'service_id' => $this->gel->id,
        ]);
        CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $this->gel->id, 'service_option_id' => $this->opt[$option],
            'duration' => 60, 'price' => 20, 'sort_order' => 0,
        ]);

        return $event;
    }

    /** @return array<string, mixed> */
    private function line(string $option): array
    {
        return [
            'service_id' => $this->gel->id, 'service_option_id' => $this->opt[$option],
            'duration' => 60, 'price' => 20, 'original_price' => 20,
        ];
    }

    public function test_everyone_does_every_variant_until_unchecked_including_new_ones(): void
    {
        $this->assertSame([], $this->excludedNames($this->ana));

        $this->exclude($this->ana, ['Longo']);
        $rows = $this->gel->options()->get()->map(fn ($o) => [
            'id' => $o->id, 'name' => $o->name, 'duration' => $o->duration, 'price' => $o->price,
            'online_price' => $o->online_price, 'sort_order' => $o->sort_order, 'is_baseline' => $o->is_baseline, 'type' => $o->type,
        ])->all();
        $this->saveOptions([...$rows, ['name' => 'Extra longo', 'duration' => 120, 'price' => 40, 'online_price' => 40, 'sort_order' => 9]]);

        $this->assertSame(['Longo'], $this->excludedNames($this->ana));
    }

    public function test_page_lists_variants_inside_the_service(): void
    {
        $this->exclude($this->ana, ['Longo']);

        $html = $this->asAdmin()->get(route('services.tecnicos'))->assertOk()
            ->assertSee('3 variantes')->assertSee('Nail art')->assertSee('(adicional)')->getContent();

        $checked = fn (Agent $agent, string $name): bool => (bool) preg_match(
            '/id="o'.$this->opt[$name].'a'.$agent->id.'"[^>]*\schecked/', $html,
        );
        $this->assertTrue($checked($this->ana, 'Curto'));
        $this->assertFalse($checked($this->ana, 'Longo'));
        $this->assertTrue($checked($this->rita, 'Longo'));
    }

    public function test_saving_the_page_stores_partial_selection(): void
    {
        $ana = $this->ana->id;
        $rita = $this->rita->id;

        $this->saveMatrix(
            [$this->gel->id => [$ana, $rita], $this->simples->id => [$rita]],
            [$this->opt['Curto'] => [$ana, $rita], $this->opt['Longo'] => [$rita], $this->opt['Nail art'] => [$rita]],
        )->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([$ana, $rita], $this->gelAgentIds());
        $this->assertSame(['Longo', 'Nail art'], $this->excludedNames($this->ana));
        $this->assertSame([], $this->excludedNames($this->rita));
        $this->assertSame([$rita], $this->simples->agents()->pluck('agents.id')->all());
    }

    public function test_only_addons_checked_means_not_doing_the_service_and_regranting_starts_clean(): void
    {
        $ana = $this->ana->id;
        $rita = $this->rita->id;
        $this->exclude($this->ana, ['Longo']);

        $this->saveMatrix(
            [$this->gel->id => [$ana, $rita]],
            [$this->opt['Curto'] => [$rita], $this->opt['Longo'] => [$rita], $this->opt['Nail art'] => [$ana, $rita]],
        )->assertSessionHasNoErrors();

        $this->assertSame([$rita], $this->gelAgentIds());
        $this->assertSame([], $this->excludedNames($this->ana));
    }

    public function test_unsent_services_and_variants_are_untouched_and_broken_form_changes_nothing(): void
    {
        $this->exclude($this->ana, ['Longo']);

        $this->saveMatrix([$this->gel->id => [$this->ana->id, $this->rita->id]], [])->assertSessionHasNoErrors();
        $this->assertSame(['Longo'], $this->excludedNames($this->ana));
        $this->assertCount(2, $this->simples->agents()->get());

        foreach (['', '{"services":{"1":[', null] as $broken) {
            $this->asAdmin()->post(route('services.tecnicos.sync'), ['matrix' => $broken])->assertSessionHasErrors('assignments');
        }
        $this->assertCount(2, $this->gelAgentIds());
    }

    public function test_agenda_lists_only_the_variants_of_the_technician(): void
    {
        $this->exclude($this->ana, ['Longo']);
        $services = fn (): array => collect($this->asAdmin()
            ->getJson(route('agenda.members.services', $this->ana->user_id))->assertOk()->json('categories'))
            ->flatMap(fn ($c) => $c['services'])->keyBy('name')->all();

        $this->assertSame(['Curto', 'Nail art'], array_column($services()['Verniz gel']['options'], 'name'));

        $this->exclude($this->ana, ['Curto']);
        $this->assertSame(['Manicure simples'], array_keys($services()));
    }

    public function test_agenda_blocks_creating_with_a_variant_the_technician_does_not_do(): void
    {
        $this->exclude($this->ana, ['Longo']);
        $client = $this->marcacao($this->rita, 'Longo')->client_id;
        $payload = fn (string $option): array => [
            'title' => 'Nova', 'client_id' => $client, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'start_at' => now()->addDays(3)->toIso8601String(), 'end_at' => now()->addDays(3)->addHour()->toIso8601String(),
            'user_id' => $this->ana->user_id, 'service_id' => $this->gel->id, 'services' => [$this->line($option)],
        ];

        $this->asAdmin()->postJson(route('agenda.events.store'), $payload('Longo'))
            ->assertStatus(422)
            ->assertJsonFragment(['services.0.service_option_id' => ['Ana não faz a variante «Longo» em Verniz gel.']]);
        $this->asAdmin()->postJson(route('agenda.events.store'), $payload('Curto'))->assertSuccessful();
    }

    public function test_agenda_blocks_moving_to_a_technician_without_the_variant(): void
    {
        $this->exclude($this->ana, ['Longo']);
        $longo = $this->marcacao($this->rita, 'Longo');
        $curto = $this->marcacao($this->rita, 'Curto');

        // Arrastar: só vai o user_id, sem a lista de serviços
        $this->asAdmin()->putJson(route('agenda.events.update', $longo), ['user_id' => $this->ana->user_id])
            ->assertStatus(422)->assertJsonValidationErrors(['services.0.service_option_id']);
        $this->assertSame((int) $this->rita->user_id, (int) $longo->fresh()->user_id);

        $this->asAdmin()->putJson(route('agenda.events.update', $curto), ['user_id' => $this->ana->user_id])->assertSuccessful();

        // Desmarcar todas as variantes tira o serviço à técnica: continua bloqueado
        $this->gel->agents()->detach($this->ana->id);
        AgentServiceOptions::forget([$this->ana->id], [$this->gel->id]);
        $this->asAdmin()->putJson(route('agenda.events.update', $longo), ['user_id' => $this->ana->user_id])->assertStatus(422);
    }

    public function test_existing_marcacao_keeps_its_variant_when_edited(): void
    {
        $event = $this->marcacao($this->ana, 'Longo');
        $this->exclude($this->ana, ['Longo']);

        $this->asAdmin()->putJson(route('agenda.events.update', $event), [
            'user_id' => $this->ana->user_id, 'services' => [$this->line('Longo')],
        ])->assertSuccessful();
    }

    public function test_booking_hides_a_variant_only_when_nobody_does_it(): void
    {
        $catalog = fn (array $params = []): string => $this->get(route($params ? 'booking.agent' : 'booking.index', [
            'store' => $this->store->slug, ...$params,
        ]))->assertOk()->getContent();

        $this->exclude($this->ana, ['Longo']);
        $this->assertStringContainsString('"name":"Longo"', $catalog());
        $this->assertStringNotContainsString('"name":"Longo"', $catalog(['agent' => 'ana']));
        $this->assertStringContainsString('"name":"Longo"', $catalog(['agent' => 'rita']));

        $this->exclude($this->rita, ['Longo']);
        $this->assertStringNotContainsString('"name":"Longo"', $catalog());
        $this->assertStringContainsString('"name":"Curto"', $catalog());

        $this->exclude($this->ana, ['Curto']);
        $this->exclude($this->rita, ['Curto']);
        $this->assertStringNotContainsString('Verniz gel', $catalog());
        $this->assertStringContainsString('Manicure simples', $catalog());
    }

    public function test_booking_payload_carries_the_category_name(): void
    {
        $html = $this->get(route('booking.index', ['store' => $this->store->slug]))->assertOk()->getContent();

        // Com e sem variantes
        $this->assertStringContainsString('"name":"Verniz gel","categoryName":"Unhas"', $html);
        $this->assertStringContainsString('"name":"Manicure simples","categoryName":"Unhas"', $html);
    }

    public function test_booking_slots_count_only_technicians_that_do_the_cart_variants(): void
    {
        $this->exclude($this->ana, ['Longo']);
        $slots = fn (string|int $agent, string $option): array => $this->getJson(route('booking.availability', [
            'store' => $this->store->slug, 'date' => '2026-11-19', 'agent_id' => $agent, 'duration' => 60,
            'service_ids' => $this->gel->id, 'option_ids' => $this->opt[$option],
        ]))->assertOk()->json('slots');

        $this->assertNotEmpty($slots($this->ana->id, 'Curto'));
        $this->assertSame([], $slots($this->ana->id, 'Longo'));
        $this->assertNotEmpty($slots('any', 'Longo'));

        $this->exclude($this->rita, ['Longo']);
        $this->assertSame([], $slots('any', 'Longo'));

        $this->get(route('booking.technician', ['store' => $this->store->slug]))->assertOk()
            ->assertSee("data-tech-excluded-options='[".$this->opt['Longo']."]'", false);
    }

    public function test_checkout_picks_who_does_the_variant_and_never_fails_after_payment(): void
    {
        app(CurrentStore::class)->set($this->store);
        $this->exclude($this->ana, ['Longo']);
        $checkout = app(OnlineBookingCheckoutService::class);
        $resolve = new \ReflectionMethod($checkout, 'resolveSlotCandidateCore');
        $payload = fn (string $agent): array => [
            'agent_id' => $agent, 'date' => '2026-11-19', 'time' => '11:00',
            'services' => [['id' => $this->gel->id, 'service_option_id' => $this->opt['Longo']]],
        ];

        $this->assertSame((int) $this->rita->user_id, $resolve->invoke($checkout, $payload('any'))['userId']);
        try {
            $resolve->invoke($checkout, $payload((string) $this->ana->id));
            $this->fail('Devia recusar a técnica que não faz a variante.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('agent_id', $e->errors());
        }

        // Já pagou: mantém a técnica escolhida ou reservada, mesmo com a variante desmarcada entretanto
        $anaUser = (int) $this->ana->user_id;
        $this->assertSame($anaUser, $resolve->invoke($checkout, $payload((string) $this->ana->id), true, $anaUser)['userId']);
        $this->assertSame($anaUser, $resolve->invoke($checkout, $payload('any'), true, $anaUser)['userId']);
        $this->exclude($this->rita, ['Longo']);
        $this->assertGreaterThan(0, $resolve->invoke($checkout, $payload('any'), true, null)['userId']);
    }

    public function test_api_exposes_excluded_variants(): void
    {
        $this->exclude($this->ana, ['Longo']);

        $technicians = collect($this->getJson('/api/v1/stores/'.$this->store->slug.'/technicians')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame([$this->opt['Longo']], $technicians['Ana']['excluded_option_ids']);
        $this->assertSame([], $technicians['Rita']['excluded_option_ids']);

        $this->exclude($this->rita, ['Longo']);
        $options = $this->getJson('/api/v1/stores/'.$this->store->slug.'/catalog')->assertOk()->json('data.categories.0.services.0.options');
        $this->assertSame(['Curto', 'Nail art'], array_column($options, 'name'));
    }
}
