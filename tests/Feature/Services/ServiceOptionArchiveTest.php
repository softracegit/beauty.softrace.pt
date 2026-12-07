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
use App\Models\ServiceOption;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Variantes retiradas de um serviço: arquivadas se já têm marcações, apagadas se nunca foram usadas.
 * Contagem de marcações futuras por variante na lista e na edição do serviço.
 */
class ServiceOptionArchiveTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $fx;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organization::query()->create(['name' => 'Org Var', 'slug' => 'org-var', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Var', 'slug' => 'loja-var']);
        $admin = User::query()->create([
            'name' => 'Admin Var', 'email' => 'admin-var@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $store->id, 'name' => 'Admin Var', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$store->id]);

        $category = Category::query()->create(['store_id' => $store->id, 'organization_id' => $org->id, 'name' => 'Manicure', 'sort_order' => 1]);
        $service = Service::query()->create([
            'store_id' => $store->id, 'organization_id' => $org->id, 'category_id' => $category->id, 'name' => 'Unhas de Acrílico',
            'duration' => 70, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $client = Client::query()->create(['store_id' => $store->id, 'organization_id' => $org->id, 'name' => 'Cliente Var', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);

        app(SyncServiceOptionsAction::class)->execute($service, true, $this->rows());
        $opts = $service->options()->get()->keyBy('name');

        $this->fx = compact('org', 'store', 'admin', 'category', 'service', 'client') + ['opts' => $opts];
    }

    /** @return list<array<string, mixed>> */
    private function rows(?array $only = null): array
    {
        $all = [
            ['name' => 'Sobre unha natural', 'duration' => 70, 'price' => 30, 'online_price' => 30, 'is_baseline' => true],
            ['name' => 'Com extensão', 'duration' => 100, 'price' => 40, 'online_price' => 40],
            ['name' => 'Manutenção', 'duration' => 90, 'price' => 35, 'online_price' => 35],
        ];
        $rows = [];
        foreach ($all as $i => $row) {
            if ($only !== null && ! in_array($row['name'], $only, true)) {
                continue;
            }
            $existing = isset($this->fx['opts']) ? $this->fx['opts']->get($row['name']) : null;
            $rows[] = $row + ['sort_order' => $i] + ($existing ? ['id' => $existing->id] : []);
        }

        return $rows;
    }

    private function marcacao(ServiceOption $opt, string $when = '+2 days', string $status = CalendarEvent::STATUS_AGENDADO): CalendarEvent
    {
        $start = now()->modify($when)->startOfHour();
        $event = CalendarEvent::query()->create([
            'store_id' => $this->fx['store']->id, 'client_id' => $this->fx['client']->id, 'user_id' => $this->fx['admin']->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'title' => 'Cliente Var - Acrílico',
            'start_at' => $start, 'end_at' => $start->copy()->addMinutes($opt->duration), 'service_id' => $this->fx['service']->id,
        ]);
        CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $this->fx['service']->id,
            'service_option_id' => $opt->id, 'option_name' => $opt->name, 'option_duration' => $opt->duration,
            'option_price' => $opt->price, 'option_online_price' => $opt->online_price,
            'duration' => $opt->duration, 'price' => $opt->price, 'original_price' => $opt->price, 'sort_order' => 0,
        ]);

        return $event;
    }

    private function asAdmin()
    {
        return $this->actingAs($this->fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $this->fx['store']->id]);
    }

    public function test_variante_com_marcacoes_fica_arquivada_e_sem_marcacoes_e_apagada(): void
    {
        $extensao = $this->fx['opts']['Com extensão'];
        $manutencao = $this->fx['opts']['Manutenção'];
        $event = $this->marcacao($extensao, '-10 days', CalendarEvent::STATUS_TERMINADO); // só uma marcação passada

        app(SyncServiceOptionsAction::class)->execute($this->fx['service'], true, $this->rows(['Sobre unha natural']));

        $this->assertNull(ServiceOption::query()->find($manutencao->id), 'Sem marcações: apagada');
        $arquivada = ServiceOption::query()->find($extensao->id);
        $this->assertNotNull($arquivada?->archived_at, 'Com marcações: arquivada');

        $service = $this->fx['service']->fresh();
        $this->assertSame(['Sobre unha natural'], $service->options->pluck('name')->all(), 'Fora das variantes ativas (booking, agenda, lista)');
        $this->assertCount(2, $service->allOptions);

        $line = CalendarEventService::query()->where('calendar_event_id', $event->id)->first();
        $this->assertSame($extensao->id, (int) $line->service_option_id, 'A marcação mantém a ligação à variante');
    }

    public function test_desligar_variantes_arquiva_as_que_tem_marcacoes(): void
    {
        $this->marcacao($this->fx['opts']['Com extensão']);

        app(SyncServiceOptionsAction::class)->execute($this->fx['service'], false, []);

        $all = $this->fx['service']->fresh()->allOptions;
        $this->assertSame(['Com extensão'], $all->pluck('name')->all());
        $this->assertNotNull($all->first()->archived_at);
        $this->assertTrue($this->fx['service']->fresh()->options->isEmpty());
    }

    public function test_editar_marcacao_mantem_variante_arquivada_mas_nova_marcacao_nao_a_aceita(): void
    {
        $extensao = $this->fx['opts']['Com extensão'];
        $event = $this->marcacao($extensao);
        app(SyncServiceOptionsAction::class)->execute($this->fx['service'], true, $this->rows(['Sobre unha natural', 'Manutenção']));

        $line = [
            'service_id' => $this->fx['service']->id, 'service_option_id' => $extensao->id,
            'duration' => 100, 'price' => 40, 'original_price' => 40,
        ];

        // Editar a marcação (ex.: mudar a nota) sem trocar de variante: aceite.
        $this->asAdmin()
            ->putJson(route('agenda.events.update', $event), [
                'description' => 'Trazer referência da forma',
                'services' => [$line],
            ])
            ->assertOk();

        $pivot = CalendarEventService::query()->where('calendar_event_id', $event->id)->first();
        $this->assertSame($extensao->id, (int) $pivot->service_option_id);
        $this->assertSame('Com extensão', $pivot->option_name);

        // Marcação nova com a variante arquivada: recusada.
        $start = now()->addDays(3)->startOfHour();
        $this->asAdmin()
            ->postJson(route('agenda.events.store'), [
                'title' => 'Cliente Var - Acrílico',
                'start_at' => $start->toIso8601String(),
                'end_at' => $start->copy()->addMinutes(100)->toIso8601String(),
                'event_type' => CalendarEvent::TYPE_MARCACAO,
                'user_id' => $this->fx['admin']->id,
                'client_id' => $this->fx['client']->id,
                'service_id' => $this->fx['service']->id,
                'services' => [$line],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['services.0.service_option_id']);
    }

    public function test_contagem_de_marcacoes_futuras_por_variante(): void
    {
        $natural = $this->fx['opts']['Sobre unha natural'];
        $extensao = $this->fx['opts']['Com extensão'];
        $this->marcacao($extensao, '+1 day');
        $this->marcacao($extensao, '+5 days');
        $this->marcacao($extensao, '+6 days', CalendarEvent::STATUS_CANCELADO); // não conta
        $this->marcacao($extensao, '-3 days', CalendarEvent::STATUS_TERMINADO); // passada, não conta
        $this->marcacao($natural, '+2 days');

        $json = $this->asAdmin()
            ->getJson(route('services.byCategory', $this->fx['category']))
            ->assertOk()
            ->json('services.0.options');
        $counts = collect($json)->pluck('future_marcacoes_count', 'name')->all();
        $this->assertSame(['Sobre unha natural' => 1, 'Com extensão' => 2, 'Manutenção' => 0], $counts);

        $this->asAdmin()
            ->get(route('services.index'))
            ->assertOk()
            ->assertSee('2 marcações')
            ->assertSee('1 marcação')
            ->assertDontSee('Sem marcações')
            ->assertDontSee('0 marcações</span>', false);
    }
}
