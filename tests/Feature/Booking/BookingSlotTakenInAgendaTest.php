<?php

namespace Tests\Feature\Booking;

use App\Models\Agent;
use App\Models\BookingSlotHold;
use App\Models\CalendarEvent;
use App\Models\Category;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Services\BookingSlotHoldService;
use App\Services\OnlineBookingCheckoutService;
use App\Support\CurrentStore;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Horário ocupado na agenda (receção) enquanto a cliente está no booking online:
 * antes de pagar → recusa e liberta a reserva; depois de pagar → cria na mesma e avisa a receção.
 */
class BookingSlotTakenInAgendaTest extends TestCase
{
    use RefreshDatabase;

    private string $tz = 'Europe/Lisbon';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{store: Store, service: Service, agent: Agent, agent2: Agent, client: Client, rececao: User}
     */
    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org Slot', 'slug' => 'org-slot', 'status' => 'active']);
        $store = Store::query()->create([
            'organization_id' => $org->id,
            'name' => 'Loja Slot',
            'slug' => 'loja-slot',
            'timezone' => 'Europe/Lisbon',
            'weekly_schedule' => Store::defaultWeeklySchedule(),
        ]);
        $category = Category::query()->create([
            'organization_id' => $org->id, 'store_id' => $store->id, 'name' => 'Unhas', 'sort_order' => 1,
        ]);
        $service = Service::query()->create([
            'organization_id' => $org->id, 'store_id' => $store->id, 'category_id' => $category->id,
            'name' => 'Manicure', 'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);

        $agents = [];
        foreach (['Ana', 'Beatriz'] as $i => $name) {
            $staff = User::query()->create([
                'name' => $name,
                'email' => 'tecnica'.$i.'-slot@test.test',
                'password' => Hash::make('password'),
                'role' => User::ROLE_PRESTADOR,
                'organization_id' => $org->id,
            ]);
            $agent = Agent::query()->create([
                'user_id' => $staff->id, 'store_id' => $store->id, 'name' => $name,
                'status' => Agent::STATUS_ACTIVE, 'visible_in_booking' => true, 'visible_in_agenda' => true,
            ]);
            $agent->services()->sync([$service->id]);
            $agents[] = $agent;
        }

        $rececao = User::query()->create([
            'name' => 'Receção',
            'email' => 'rececao-slot@test.test',
            'password' => Hash::make('password'),
            'role' => User::ROLE_RECECAO,
            'organization_id' => $org->id,
        ]);
        $rececao->stores()->attach($store->id);

        $client = Client::query()->create([
            'organization_id' => $org->id, 'store_id' => $store->id, 'name' => 'Cliente Online',
            'email' => 'cliente-slot@test.test', 'phone' => '+351912345678', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);

        app(CurrentStore::class)->set($store);
        Carbon::setTestNow(Carbon::parse('2026-10-21 08:00:00', $this->tz)->utc());

        return ['store' => $store, 'service' => $service, 'agent' => $agents[0], 'agent2' => $agents[1], 'client' => $client, 'rececao' => $rececao];
    }

    /**
     * @return array<string, mixed>
     */
    private function bookingPayload(array $fx, string $agentId, string $time = '10:00'): array
    {
        return [
            'name' => 'Cliente Online',
            'email' => 'cliente-slot@test.test',
            'phone' => '+351912345678',
            'date' => '2026-10-21',
            'time' => $time,
            'agent_id' => $agentId,
            'services' => [['id' => $fx['service']->id]],
        ];
    }

    private function holdFor(array $fx, Agent $agent, string $token = 'sessao-cliente'): BookingSlotHold
    {
        return BookingSlotHold::query()->create([
            'store_id' => $fx['store']->id,
            'public_id' => (string) Str::ulid(),
            'session_token' => $token,
            'selected_user_id' => $agent->user_id,
            'slot_date' => '2026-10-21',
            'slot_start_at' => Carbon::parse('2026-10-21 10:00', $this->tz)->utc(),
            'slot_end_at' => Carbon::parse('2026-10-21 11:00', $this->tz)->utc(),
            'duration_minutes' => 60,
            'agent_id_raw' => (string) $agent->id,
            'services_signature' => 'x',
            'expires_at' => now()->addMinutes(6),
            'meta' => ['services' => [['id' => $fx['service']->id]]],
        ]);
    }

    private function agendaMarcacaoFor(array $fx, Agent $agent, string $from = '10:30', string $to = '11:30'): CalendarEvent
    {
        return CalendarEvent::query()->create([
            'store_id' => $fx['store']->id,
            'title' => 'Marcada na receção',
            'start_at' => Carbon::parse('2026-10-21 '.$from, $this->tz)->utc(),
            'end_at' => Carbon::parse('2026-10-21 '.$to, $this->tz)->utc(),
            'event_type' => CalendarEvent::TYPE_MARCACAO,
            'user_id' => $agent->user_id,
            'status' => CalendarEvent::STATUS_AGENDADO,
        ]);
    }

    private function assertTimeValidationError(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Esperava ValidationException em "time".');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('time', $e->errors());
            $this->assertSame(__('booking.validation.slot_taken'), $e->errors()['time'][0]);
        }
    }

    public function test_prolongar_reserva_recusa_e_liberta_quando_a_agenda_ocupou_o_horario(): void
    {
        $fx = $this->fixture();
        $hold = $this->holdFor($fx, $fx['agent']);
        $this->agendaMarcacaoFor($fx, $fx['agent']);

        $this->assertTimeValidationError(fn () => app(BookingSlotHoldService::class)->extend($hold->public_id, 'sessao-cliente', null));

        $hold->refresh();
        $this->assertNotNull($hold->released_at, 'A reserva tem de ficar libertada (não pode ser desfeita pelo rollback).');
        $this->assertSame('agenda_conflict', $hold->release_reason);
    }

    public function test_prolongar_reserva_sem_conflito_continua_a_funcionar(): void
    {
        $fx = $this->fixture();
        $hold = $this->holdFor($fx, $fx['agent']);
        $this->agendaMarcacaoFor($fx, $fx['agent2']);

        $extended = app(BookingSlotHoldService::class)->extend($hold->public_id, 'sessao-cliente', null);

        $this->assertNull($extended->released_at);
        $this->assertTrue($extended->expires_at->gt(now()));
    }

    public function test_iniciar_pagamento_recusa_com_horario_ocupado_mesmo_com_qualquer_tecnica(): void
    {
        $fx = $this->fixture();
        $hold = $this->holdFor($fx, $fx['agent']);
        $this->agendaMarcacaoFor($fx, $fx['agent']);

        // Com "qualquer técnica" a outra técnica está livre, mas a reserva era da primeira: tem de dizer que o horário foi ocupado.
        $this->assertTimeValidationError(fn () => app(BookingSlotHoldService::class)->assertCheckoutHold(
            $this->bookingPayload($fx, 'any'),
            $hold->public_id,
            'sessao-cliente',
            null,
        ));

        $hold->refresh();
        $this->assertSame('agenda_conflict', $hold->release_reason);
    }

    public function test_depois_de_pagar_cria_a_marcacao_sobreposta_e_avisa_a_rececao(): void
    {
        $fx = $this->fixture();
        $this->agendaMarcacaoFor($fx, $fx['agent']);
        $checkout = app(OnlineBookingCheckoutService::class);
        $payload = $this->bookingPayload($fx, (string) $fx['agent']->id);

        // Antes de pagar: recusado.
        try {
            $checkout->resolveValidatedBookingPayload($payload);
            $this->fail('Antes de pagar o horário ocupado tem de ser recusado.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('time', $e->errors());
        }

        // Depois de pagar: resolve na mesma, deteta o conflito e cria a marcação.
        $resolved = $checkout->resolveValidatedBookingPayloadAfterPayment($payload, null, (int) $fx['agent']->user_id);
        $this->assertSame((int) $fx['agent']->user_id, (int) $resolved['userId']);
        $this->assertTrue($checkout->resolvedSlotHasCalendarConflict($resolved));

        try {
            $checkout->persistMarcacao($resolved, $fx['client']);
            $this->fail('Sem autorização explícita não pode criar sobreposta.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('time', $e->errors());
        }

        $event = $checkout->persistMarcacao($resolved, $fx['client'], allowCalendarConflict: true);
        $this->assertSame((int) $fx['agent']->user_id, (int) $event->user_id);
        $this->assertSame(2, CalendarEvent::query()->where('user_id', $fx['agent']->user_id)->count());

        Notification::fake();
        $checkout->notifyTechnician($event, (int) $event->user_id, calendarConflict: true);

        Notification::assertSentTo(
            $fx['rececao'],
            AppointmentNotification::class,
            fn (AppointmentNotification $n) => $n->type === AppointmentNotification::TYPE_ONLINE_BOOKING_CONFLICT && $n->forReception,
        );
        Notification::assertNotSentTo(
            $fx['rececao'],
            AppointmentNotification::class,
            fn (AppointmentNotification $n) => $n->type === 'assigned',
        );

        $data = (new AppointmentNotification((int) $event->id, AppointmentNotification::TYPE_ONLINE_BOOKING_CONFLICT, forReception: true))
            ->toArray($fx['rececao']);
        $this->assertStringContainsString('Marcação online sobreposta', $data['title']);
    }

    public function test_depois_de_pagar_com_qualquer_tecnica_mantem_a_tecnica_da_reserva(): void
    {
        $fx = $this->fixture();
        $this->agendaMarcacaoFor($fx, $fx['agent']);
        $checkout = app(OnlineBookingCheckoutService::class);

        $resolved = $checkout->resolveValidatedBookingPayloadAfterPayment(
            $this->bookingPayload($fx, 'any'),
            null,
            (int) $fx['agent']->user_id,
        );

        $this->assertSame((int) $fx['agent']->user_id, (int) $resolved['userId']);
    }

    public function test_depois_de_pagar_nao_recusa_por_antecedencia_minima(): void
    {
        $fx = $this->fixture();
        // Pagamento demorado: já passou a antecedência mínima (30 min) quando chega o "complete".
        Carbon::setTestNow(Carbon::parse('2026-10-21 09:50:00', $this->tz)->utc());
        $checkout = app(OnlineBookingCheckoutService::class);
        $payload = $this->bookingPayload($fx, (string) $fx['agent']->id);

        try {
            $checkout->resolveValidatedBookingPayload($payload);
            $this->fail('Antes de pagar a antecedência mínima aplica-se.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('time', $e->errors());
        }

        $resolved = $checkout->resolveValidatedBookingPayloadAfterPayment($payload, null, (int) $fx['agent']->user_id);
        $this->assertFalse($checkout->resolvedSlotHasCalendarConflict($resolved));
    }
}
