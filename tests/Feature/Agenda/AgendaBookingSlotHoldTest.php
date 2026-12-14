<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\BookingSlotHold;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Category;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceOption;
use App\Models\Store;
use App\Models\User;
use App\Services\BookingSlotHoldService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Reservas online (booking) vistas da agenda: aviso enquanto a cliente escolhe, bloqueio enquanto paga.
 */
class AgendaBookingSlotHoldTest extends TestCase
{
    use RefreshDatabase;

    private string $tz = 'Europe/Lisbon';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{store: Store, rececao: User, tecnica: User, outra: User, service: Service}
     */
    private function fixture(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-10-21 08:00:00', $this->tz)->utc());

        $org = Organization::query()->create(['name' => 'Org Hold Agenda', 'slug' => 'org-hold-agenda', 'status' => 'active']);
        $store = Store::query()->create([
            'organization_id' => $org->id,
            'name' => 'Loja Hold Agenda',
            'slug' => 'loja-hold-agenda',
            'timezone' => 'Europe/Lisbon',
        ]);
        $category = Category::query()->create(['organization_id' => $org->id, 'store_id' => $store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $service = Service::query()->create([
            'organization_id' => $org->id, 'store_id' => $store->id, 'category_id' => $category->id,
            'name' => 'Manicure', 'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);

        $rececao = User::query()->create([
            'name' => 'Receção', 'email' => 'rececao-hold-agenda@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_RECECAO, 'organization_id' => $org->id,
        ]);
        $rececao->stores()->sync([$store->id]);

        $users = [];
        foreach (['Ana', 'Beatriz'] as $i => $name) {
            $u = User::query()->create([
                'name' => $name, 'email' => 'tecnica'.$i.'-hold-agenda@test.test', 'password' => Hash::make('password'),
                'role' => User::ROLE_PRESTADOR, 'organization_id' => $org->id,
            ]);
            Agent::query()->create([
                'user_id' => $u->id, 'store_id' => $store->id, 'name' => $name,
                'status' => Agent::STATUS_ACTIVE, 'visible_in_agenda' => true, 'visible_in_booking' => true,
            ]);
            $u->stores()->sync([$store->id]);
            $users[] = $u;
        }

        return ['store' => $store, 'rececao' => $rececao, 'tecnica' => $users[0], 'outra' => $users[1], 'service' => $service];
    }

    private function hold(array $fx, User $tecnica, bool $inPayment = false): BookingSlotHold
    {
        return BookingSlotHold::query()->create([
            'store_id' => $fx['store']->id,
            'public_id' => (string) Str::ulid(),
            'session_token' => 'sessao-cliente-online-1234',
            'selected_user_id' => $tecnica->id,
            'slot_date' => '2026-10-21',
            'slot_start_at' => Carbon::parse('2026-10-21 10:00', $this->tz)->utc(),
            'slot_end_at' => Carbon::parse('2026-10-21 11:00', $this->tz)->utc(),
            'duration_minutes' => 60,
            'agent_id_raw' => 'any',
            'services_signature' => 'x',
            'expires_at' => now()->addMinutes(6),
            'payment_started_at' => $inPayment ? now() : null,
            'meta' => ['services' => [['id' => $fx['service']->id]]],
        ]);
    }

    private function asRececao(array $fx)
    {
        return $this->actingAs($fx['rececao'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function newEventPayload(User $tecnica, string $from = '10:30', string $to = '11:30'): array
    {
        return [
            'title' => 'Bloqueio',
            'event_type' => 'manual',
            'user_id' => $tecnica->id,
            'start_at' => Carbon::parse('2026-10-21 '.$from, $this->tz)->toIso8601String(),
            'end_at' => Carbon::parse('2026-10-21 '.$to, $this->tz)->toIso8601String(),
        ];
    }

    public function test_marcar_por_cima_de_reserva_em_escolha_pede_confirmacao_e_depois_liberta_a_reserva(): void
    {
        $fx = $this->fixture();
        $hold = $this->hold($fx, $fx['tecnica']);

        $this->asRececao($fx)
            ->postJson(route('agenda.events.store'), $this->newEventPayload($fx['tecnica']))
            ->assertStatus(409)
            ->assertJson(['code' => 'booking_hold_active', 'requires_confirmation' => true]);
        $this->assertSame(0, CalendarEvent::query()->count());
        $this->assertNull($hold->fresh()->released_at);

        $this->asRececao($fx)
            ->postJson(route('agenda.events.store'), $this->newEventPayload($fx['tecnica']) + ['confirm_hold_override' => true])
            ->assertOk()
            ->assertJson(['success' => true]);
        $this->assertSame(1, CalendarEvent::query()->count());
        $this->assertSame('agenda_override', $hold->fresh()->release_reason);
    }

    public function test_marcar_por_cima_de_reserva_em_pagamento_e_bloqueado_mesmo_a_confirmar(): void
    {
        $fx = $this->fixture();
        $hold = $this->hold($fx, $fx['tecnica'], inPayment: true);

        $this->asRececao($fx)
            ->postJson(route('agenda.events.store'), $this->newEventPayload($fx['tecnica']) + ['confirm_hold_override' => true])
            ->assertStatus(409)
            ->assertJson(['code' => 'booking_hold_in_payment']);

        $this->assertSame(0, CalendarEvent::query()->count());
        $this->assertNull($hold->fresh()->released_at);
    }

    public function test_outra_tecnica_ou_outro_horario_nao_e_afetado(): void
    {
        $fx = $this->fixture();
        $this->hold($fx, $fx['tecnica'], inPayment: true);

        $this->asRececao($fx)
            ->postJson(route('agenda.events.store'), $this->newEventPayload($fx['outra']))
            ->assertOk();
        $this->asRececao($fx)
            ->postJson(route('agenda.events.store'), $this->newEventPayload($fx['tecnica'], '11:00', '12:00'))
            ->assertOk();

        $this->assertSame(2, CalendarEvent::query()->count());
    }

    public function test_mover_marcacao_para_cima_de_reserva_pede_confirmacao(): void
    {
        $fx = $this->fixture();
        $hold = $this->hold($fx, $fx['tecnica']);
        $event = CalendarEvent::query()->create([
            'store_id' => $fx['store']->id,
            'user_id' => $fx['outra']->id,
            'event_type' => 'manual',
            'status' => CalendarEvent::STATUS_AGENDADO,
            'title' => 'Bloqueio',
            'start_at' => Carbon::parse('2026-10-21 10:00', $this->tz)->utc(),
            'end_at' => Carbon::parse('2026-10-21 11:00', $this->tz)->utc(),
        ]);

        // Mudar só de técnica (arrastar de coluna) para a técnica com reserva.
        $this->asRececao($fx)
            ->postJson(route('agenda.events.update.post', $event), ['user_id' => $fx['tecnica']->id])
            ->assertStatus(409)
            ->assertJson(['code' => 'booking_hold_active']);
        $this->assertSame((int) $fx['outra']->id, (int) $event->fresh()->user_id);

        $this->asRececao($fx)
            ->postJson(route('agenda.events.update.post', $event), ['user_id' => $fx['tecnica']->id, 'confirm_hold_override' => true])
            ->assertOk();
        $this->assertSame((int) $fx['tecnica']->id, (int) $event->fresh()->user_id);
        $this->assertSame('agenda_override', $hold->fresh()->release_reason);
    }

    public function test_endpoint_lista_reservas_ativas_e_prestadora_so_ve_as_suas(): void
    {
        $fx = $this->fixture();
        $this->hold($fx, $fx['tecnica'], inPayment: true);
        $this->hold($fx, $fx['outra']);
        $expired = $this->hold($fx, $fx['outra']);
        $expired->update(['expires_at' => now()->subMinute()]);

        $range = ['start' => '2026-10-21T00:00:00+01:00', 'end' => '2026-10-22T00:00:00+01:00'];

        $res = $this->asRececao($fx)->getJson(route('agenda.holds', $range))->assertOk()->json();
        $this->assertCount(2, $res);
        $byUser = collect($res)->keyBy(fn ($h) => $h['resourceId']);
        $this->assertTrue($byUser[(string) $fx['tecnica']->id]['extendedProps']['in_payment']);
        $this->assertFalse($byUser[(string) $fx['outra']->id]['extendedProps']['in_payment']);
        $this->assertSame('Manicure', $byUser[(string) $fx['outra']->id]['extendedProps']['service_name']);

        $mine = $this->actingAs($fx['outra'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->getJson(route('agenda.holds', $range))->assertOk()->json();
        $this->assertCount(1, $mine);
        $this->assertSame((string) $fx['outra']->id, $mine[0]['resourceId']);
    }

    public function test_nome_da_tecnica_liga_a_ficha_so_para_quem_a_pode_ver(): void
    {
        $fx = $this->fixture();
        $admin = User::query()->create([
            'name' => 'Admin', 'email' => 'admin-hold-agenda@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $fx['store']->organization_id,
        ]);
        $admin->stores()->sync([$fx['store']->id]);
        $agent = Agent::query()->where('user_id', $fx['tecnica']->id)->first();

        $res = collect($this->actingAs($admin)->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->getJson(route('agenda.resources'))->assertOk()->json())->keyBy('id');
        $this->assertSame(route('equipa.show', ['agente' => $agent->id]), $res[(string) $fx['tecnica']->id]['extendedProps']['agentUrl']);

        // A receção não tem acesso às fichas da equipa.
        $res = $this->asRececao($fx)->getJson(route('agenda.resources'))->assertOk()->json();
        $this->assertNull($res[0]['extendedProps']['agentUrl']);
    }

    public function test_reserva_mostra_nome_da_cliente_e_ficha_so_para_rececao(): void
    {
        $fx = $this->fixture();
        $client = Client::query()->create([
            'store_id' => $fx['store']->id, 'organization_id' => $fx['store']->organization_id,
            'name' => 'Marta Booking', 'phone' => '912000301', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        $clientUser = User::query()->create([
            'name' => 'Marta Booking', 'email' => 'marta-hold@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_CLIENTE, 'client_id' => $client->id, 'organization_id' => $fx['store']->organization_id,
        ]);
        $comCliente = $this->hold($fx, $fx['outra']);
        $gel = ServiceOption::query()->create([
            'service_id' => $fx['service']->id, 'name' => 'Gel', 'duration' => 60, 'price' => 35, 'online_price' => 35, 'sort_order' => 1,
        ]);
        $comCliente->update(['meta' => ['services' => [['id' => $fx['service']->id, 'service_option_id' => $gel->id]]]]);
        $convidada = $this->hold($fx, $fx['tecnica']);
        $convidada->update(['session_token' => 'sessao-convidada-online-5678']);

        // Escolheu a hora sem sessão e iniciou sessão depois: a reserva passa a ser dela.
        $holds = app(BookingSlotHoldService::class);
        $this->assertTrue($holds->claimForClient($comCliente->public_id, 'sessao-cliente-online-1234', $clientUser));
        $this->assertFalse($holds->claimForClient($comCliente->public_id, 'sessao-errada-online-0000', $clientUser));
        $this->assertSame($clientUser->id, (int) $comCliente->fresh()->booking_user_id);

        $range = ['start' => '2026-10-21T00:00:00+01:00', 'end' => '2026-10-22T00:00:00+01:00'];
        $res = collect($this->asRececao($fx)->getJson(route('agenda.holds', $range))->assertOk()->json())
            ->keyBy(fn ($h) => $h['resourceId']);
        $this->assertSame('Marta Booking', $res[(string) $fx['outra']->id]['extendedProps']['client_name']);
        $this->assertSame(route('clientes.show', $client), $res[(string) $fx['outra']->id]['extendedProps']['client_url']);
        $this->assertNull($res[(string) $fx['tecnica']->id]['extendedProps']['client_name']);
        $this->assertSame('Manicure - Gel', $res[(string) $fx['outra']->id]['extendedProps']['service_name']);
        $this->assertSame('Manicure', $res[(string) $fx['tecnica']->id]['extendedProps']['service_name']);

        // A prestadora vê o nome, mas não a ligação para a ficha.
        $mine = $this->actingAs($fx['outra'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->getJson(route('agenda.holds', $range))->assertOk()->json();
        $this->assertSame('Marta Booking', $mine[0]['extendedProps']['client_name']);
        $this->assertNull($mine[0]['extendedProps']['client_url']);

        // O aviso ao marcar por cima diz quem é.
        $this->asRececao($fx)
            ->postJson(route('agenda.events.store'), $this->newEventPayload($fx['outra']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'booking_hold_active');
        $msg = $this->asRececao($fx)->postJson(route('agenda.events.store'), $this->newEventPayload($fx['outra']))->json('message');
        $this->assertStringContainsString('reservado por Marta Booking', $msg);
    }

    public function test_booking_ao_pagar_marca_em_pagamento_e_prolonga_para_mb_way(): void
    {
        $fx = $this->fixture();
        $hold = $this->hold($fx, $fx['tecnica']);

        $extended = app(BookingSlotHoldService::class)->extend($hold->public_id, 'sessao-cliente-online-1234', null, forPayment: true);

        $this->assertNotNull($extended->payment_started_at);
        $this->assertGreaterThanOrEqual(
            BookingSlotHoldService::PAYMENT_HOLD_MIN_SECONDS - 1,
            (int) now()->diffInSeconds($extended->expires_at),
        );
    }

    public function test_booking_depois_de_a_rececao_marcar_por_cima_diz_horario_ocupado(): void
    {
        $fx = $this->fixture();
        $hold = $this->hold($fx, $fx['tecnica']);
        app(BookingSlotHoldService::class)->releaseForAgendaOverride([$hold]);

        try {
            app(BookingSlotHoldService::class)->extend($hold->public_id, 'sessao-cliente-online-1234', null, forPayment: true);
            $this->fail('Esperava horário ocupado.');
        } catch (ValidationException $e) {
            $this->assertSame(__('booking.validation.slot_taken'), $e->errors()['time'][0] ?? null);
        }
        $this->assertNull($hold->fresh()->payment_started_at);
    }
}
