<?php

namespace Tests\Feature\Cancellation;

use App\Exceptions\AppointmentCancellationException;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\ClientWalletTransaction;
use App\Models\CrmSetting;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Notifications\ClientAppointmentCancelledNotification;
use App\Services\AppointmentCancellationService;
use App\Services\CancellationPolicyService;
use App\Services\ClientWalletService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AppointmentCancellationServiceTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organization::query()->create([
            'name' => 'Org Cancel',
            'slug' => 'org-cancel',
            'status' => 'active',
        ]);
        $this->store = Store::query()->create([
            'organization_id' => $org->id,
            'name' => 'Loja Cancel',
            'slug' => 'loja-cancel',
            'timezone' => 'Europe/Lisbon',
        ]);
        $this->client = Client::query()->create([
            'store_id' => $this->store->id,
            'name' => 'Cliente Cancel',
            'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);

        CrmSetting::setInt(
            CrmSetting::KEY_BOOKING_CANCELLATION_NOTICE_HOURS,
            3,
            $this->store->id,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cancel_within_notice_period_credits_wallet(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        $this->createPaidBooking($event, 20.0);

        $result = app(AppointmentCancellationService::class)->cancel($event, [
            'cancellation_reason' => 'Teste',
        ]);

        $event->refresh();
        $this->client->refresh();

        $this->assertTrue($result->walletCredited);
        $this->assertSame(2000, $result->walletCreditAmountCents);
        $this->assertSame(CalendarEvent::STATUS_CANCELADO, $event->status);
        $this->assertTrue($event->avisou_dentro_prazo);
        $this->assertTrue($event->refund_reserva);
        $this->assertSame(2000, $this->client->wallet_balance_cents);
        $this->assertSame(1, ClientWalletTransaction::query()->where('client_id', $this->client->id)->count());
    }

    public function test_cancel_outside_notice_period_forfeits_deposit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 13:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        $this->createPaidBooking($event, 25.0);

        $result = app(AppointmentCancellationService::class)->cancel($event);

        $event->refresh();
        $this->client->refresh();

        $this->assertFalse($result->walletCredited);
        $this->assertSame(0, $result->walletCreditAmountCents);
        $this->assertFalse($event->avisou_dentro_prazo);
        $this->assertFalse($event->refund_reserva);
        $this->assertSame(0, $this->client->wallet_balance_cents);
    }

    public function test_cancelado_pela_loja_fora_do_prazo_devolve_creditos_e_nao_conta_falta(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 13:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        $this->createPaidBooking($event, 25.0);

        $result = app(AppointmentCancellationService::class)->cancel($event, ['cancelled_by' => CalendarEvent::CANCELLED_BY_STORE]);

        $event->refresh();
        $this->assertTrue($result->walletCredited);
        $this->assertSame(2500, $this->client->fresh()->wallet_balance_cents);
        $this->assertTrue($event->avisou_dentro_prazo);   // não conta como falta
        $this->assertSame(CalendarEvent::CANCELLED_BY_STORE, $event->cancelled_by);
        $this->assertFalse($event->notice_overridden);
    }

    public function test_rececao_corrige_o_prazo_quando_a_cliente_avisou_a_tempo(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 13:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        $this->createPaidBooking($event, 20.0);

        $result = app(AppointmentCancellationService::class)->cancel($event, [
            'cancelled_by' => CalendarEvent::CANCELLED_BY_CLIENT,
            'notice_override' => true,
        ]);

        $event->refresh();
        $this->assertTrue($result->walletCredited);
        $this->assertSame(2000, $this->client->fresh()->wallet_balance_cents);
        $this->assertTrue($event->avisou_dentro_prazo);
        $this->assertTrue($event->notice_overridden);
        $this->assertSame(CalendarEvent::CANCELLED_BY_CLIENT, $event->cancelled_by);
    }

    public function test_correcao_do_prazo_nao_se_aplica_dentro_do_prazo(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        app(AppointmentCancellationService::class)->cancel($event, ['cancelled_by' => 'cliente', 'notice_override' => true]);

        $event->refresh();
        $this->assertTrue($event->avisou_dentro_prazo);
        $this->assertFalse($event->notice_overridden); // já estava dentro do prazo: nada a corrigir
    }

    public function test_pre_pagamento_feito_na_rececao_tambem_volta_em_creditos(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 13:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        // Sinal pago na Agenda (MB WAY na receção): fatura de reserva, sem booking online.
        \App\Models\Sale::query()->create([
            'store_id' => $this->store->id, 'calendar_event_id' => $event->id, 'client_id' => $this->client->id,
            'numero_fatura' => 'FR AG/1', 'data_emissao' => '2026-06-14', 'total' => 12, 'valor_pago' => 12,
            'payment_method' => \App\Models\Sale::PAYMENT_MBWAY, 'scope' => \App\Models\Sale::SCOPE_BOOKING_RESERVA,
            'status' => \App\Models\Sale::STATUS_PAGO,
        ]);

        $result = app(AppointmentCancellationService::class)->cancel($event, ['cancelled_by' => CalendarEvent::CANCELLED_BY_STORE]);

        $this->assertTrue($result->walletCredited);
        $this->assertSame(1200, $result->walletCreditAmountCents);
        $this->assertSame(1200, $this->client->fresh()->wallet_balance_cents);
        $this->assertTrue($event->fresh()->refund_reserva);
    }

    public function test_historico_regista_quem_cancelou_e_os_creditos(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 13:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        $this->createPaidBooking($event, 25.0);
        app(AppointmentCancellationService::class)->cancel($event, [
            'cancelled_by' => CalendarEvent::CANCELLED_BY_STORE,
            'cancellation_reason' => 'Técnica doente',
        ]);

        $log = \App\Models\Activity::query()->where('event', 'cancelamento')->where('subject_id', $event->id)->first();
        $this->assertNotNull($log);
        $lines = $log->properties['alteracoes'];
        $this->assertContains('Cancelado por: Loja', $lines);
        $this->assertContains('Motivo: Técnica doente', $lines);
        $this->assertContains('Conta como falta: Não', $lines);
        $this->assertContains('Créditos devolvidos à cliente: 25,00 €', $lines);

        // Fora do prazo pela cliente: fica retido.
        $other = $this->createMarcacaoAtLocal('2026-06-15 14:30:00');
        $this->createPaidBooking($other, 10.0);
        app(AppointmentCancellationService::class)->cancel($other, ['cancelled_by' => CalendarEvent::CANCELLED_BY_CLIENT]);
        $lines = \App\Models\Activity::query()->where('event', 'cancelamento')->where('subject_id', $other->id)->first()->properties['alteracoes'];
        $this->assertContains('Pré-pagamento retido pela loja: 10,00 €', $lines);
        $this->assertContains('Conta como falta: Sim', $lines);
    }

    public function test_cancel_credit_is_idempotent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 09:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        $this->createPaidBooking($event, 15.0);

        $service = app(AppointmentCancellationService::class);
        $service->cancel($event);
        $second = $service->cancel($event->fresh());

        $this->client->refresh();

        $this->assertTrue($second->alreadyCancelled);
        $this->assertSame(1500, $this->client->wallet_balance_cents);
        $this->assertSame(1, ClientWalletTransaction::query()->where('client_id', $this->client->id)->count());
    }

    public function test_cancel_outside_notice_without_deposit_blocked_for_client_flow(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 13:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');

        $this->expectException(AppointmentCancellationException::class);
        $this->expectExceptionMessage(__('booking.validation.cancel_too_late_contact_store', [
            'deadline' => app(CancellationPolicyService::class)->resolveForEvent($event)->deadlineFormatted(),
        ]));

        app(AppointmentCancellationService::class)->cancel($event, [
            'block_if_outside_notice_period' => true,
        ]);
    }

    public function test_cancel_past_notice_deadline_blocked_for_client_flow(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 14:45:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');

        $this->expectException(AppointmentCancellationException::class);
        $this->expectExceptionMessage(__('booking.validation.cancel_too_late_contact_store', [
            'deadline' => app(CancellationPolicyService::class)->resolveForEvent($event)->deadlineFormatted(),
        ]));

        app(AppointmentCancellationService::class)->cancel($event, [
            'block_if_outside_notice_period' => true,
        ]);
    }

    public function test_cancel_outside_notice_with_deposit_blocked_for_client_flow(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 13:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        $this->createPaidBooking($event, 25.0);

        $this->expectException(AppointmentCancellationException::class);

        app(AppointmentCancellationService::class)->cancel($event, [
            'block_if_outside_notice_period' => true,
        ]);
    }

    public function test_policy_can_cancel_online_respects_notice_deadline(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 11:00:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        $policy = app(CancellationPolicyService::class)->resolveForEvent($event);

        $this->assertTrue($policy->canCancelOnline());
        $this->assertFalse($policy->isPastOnlineCancellationCutoff());

        Carbon::setTestNow(Carbon::parse('2026-06-15 12:01:00', 'Europe/Lisbon')->utc());
        $policyLate = app(CancellationPolicyService::class)->resolveForEvent($event->fresh());

        $this->assertFalse($policyLate->canCancelOnline());
        $this->assertTrue($policyLate->isPastOnlineCancellationCutoff());
    }

    public function test_policy_uses_store_business_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 11:30:00', 'Europe/Lisbon')->utc());

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');
        $policy = app(CancellationPolicyService::class)->resolveForEvent($event);

        $this->assertTrue($policy->isWithinNoticePeriod);
        $this->assertSame('Europe/Lisbon', $policy->businessTimezone);
        $this->assertSame('15/06/2026 às 12:00', $policy->deadlineFormatted());
    }

    public function test_cancel_notifies_client_team_and_reception_when_future_start(): void
    {
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00', 'Europe/Lisbon')->utc());

        $technician = User::query()->create([
            'name' => 'Técnica',
            'email' => 'tech-cancel@test.test',
            'password' => Hash::make('password'),
            'role' => User::ROLE_PRESTADOR,
        ]);
        $reception = User::query()->create([
            'name' => 'Receção',
            'email' => 'rececao-cancel@test.test',
            'password' => Hash::make('password'),
            'role' => User::ROLE_RECECAO,
            'organization_id' => $this->store->organization_id,
        ]);
        $reception->stores()->attach($this->store->id);

        $this->client->update([
            'email' => 'cliente-cancel@test.test',
            'notify_email_booking_updates' => true,
        ]);

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00', $technician->id);

        app(AppointmentCancellationService::class)->cancel($event, [
            'notify_client' => true,
            'notify_team' => true,
            'previous_status' => CalendarEvent::STATUS_AGENDADO,
            'from_public_booking' => true,
        ]);

        Notification::assertSentOnDemand(ClientAppointmentCancelledNotification::class);
        Notification::assertSentTo($technician, AppointmentNotification::class);
        Notification::assertSentTo($reception, AppointmentNotification::class);
    }

    public function test_cancel_skips_notifications_when_start_is_in_past_in_store_timezone(): void
    {
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-06-15 16:00:00', 'Europe/Lisbon')->utc());

        $this->client->update([
            'email' => 'cliente-past@test.test',
            'notify_email_booking_updates' => true,
        ]);

        $event = $this->createMarcacaoAtLocal('2026-06-15 15:00:00');

        app(AppointmentCancellationService::class)->cancel($event, [
            'notify_client' => true,
            'notify_team' => true,
        ]);

        Notification::assertNothingSent();
    }

    private function createMarcacaoAtLocal(string $localDateTime, ?int $technicianUserId = null): CalendarEvent
    {
        $tz = 'Europe/Lisbon';
        $startLocal = Carbon::parse($localDateTime, $tz);
        $startUtc = $startLocal->copy()->timezone(config('app.timezone'));

        return CalendarEvent::query()->create([
            'store_id' => $this->store->id,
            'client_id' => $this->client->id,
            'user_id' => $technicianUserId,
            'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_AGENDADO,
            'title' => 'Marcação teste',
            'start_at' => $startUtc,
            'end_at' => $startUtc->copy()->addHour(),
        ]);
    }

    private function createPaidBooking(CalendarEvent $event, float $paidAmount): Booking
    {
        return Booking::query()->create([
            'store_id' => $this->store->id,
            'public_id' => (string) \Illuminate\Support\Str::ulid(),
            'calendar_event_id' => $event->id,
            'client_id' => $this->client->id,
            'total_price' => 100,
            'paid_amount' => $paidAmount,
            'remaining_amount' => 100 - $paidAmount,
            'deposit_percent_used' => 20,
            'payment_status' => Booking::PAYMENT_PAID,
            'request_payload' => [],
        ]);
    }
}
