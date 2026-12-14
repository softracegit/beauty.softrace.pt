<?php

namespace Tests\Feature\Booking;

use App\Models\Agent;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Category;
use App\Models\BookingSlotHold;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Services\StripePaymentIntentFetcher;
use App\Support\StripeCredentials;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Stripe\PaymentIntent;
use Tests\TestCase;

/**
 * Cliente pagou (Stripe confirmou) e fechou a página antes do passo final: a tarefa agendada
 * booking:finalize-paid-without-appointment cria a marcação passados 3 min, sem duplicar.
 */
class BookingFinalizePaidInBackgroundTest extends TestCase
{
    use RefreshDatabase;

    private string $tz = 'Europe/Lisbon';

    private Store $store;

    private Agent $agent;

    private Service $service;

    private User $rececao;

    /** @var array<string, string> id do PaymentIntent => estado no Stripe */
    private array $stripeStatus = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-21 08:00:00', $this->tz)->utc());
        Notification::fake();
        Mail::fake();
        Cache::flush();

        $org = Organization::query()->create(['name' => 'Org Bg', 'slug' => 'org-bg', 'status' => 'active']);
        $this->store = Store::query()->create([
            'organization_id' => $org->id, 'name' => 'Loja Bg', 'slug' => 'loja-bg',
            'timezone' => 'Europe/Lisbon', 'weekly_schedule' => Store::defaultWeeklySchedule(),
        ]);
        $category = Category::query()->create(['organization_id' => $org->id, 'store_id' => $this->store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $this->service = Service::query()->create([
            'organization_id' => $org->id, 'store_id' => $this->store->id, 'category_id' => $category->id,
            'name' => 'Manicure', 'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $staff = User::query()->create([
            'name' => 'Ana', 'email' => 'ana-bg@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_PRESTADOR, 'organization_id' => $org->id,
        ]);
        $this->agent = Agent::query()->create([
            'user_id' => $staff->id, 'store_id' => $this->store->id, 'name' => 'Ana',
            'status' => Agent::STATUS_ACTIVE, 'visible_in_booking' => true, 'visible_in_agenda' => true,
        ]);
        $this->agent->services()->sync([$this->service->id]);
        $this->rececao = User::query()->create([
            'name' => 'Receção', 'email' => 'rececao-bg@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_RECECAO, 'organization_id' => $org->id,
        ]);
        $this->rececao->stores()->attach($this->store->id);

        StripeCredentials::setEnabled(true, $this->store->id);
        StripeCredentials::setPublishableKey('pk_test_x', $this->store->id);
        StripeCredentials::setSecretKey('sk_test_x', $this->store->id);
        StripeCredentials::setWebhookSecret('whsec_x', $this->store->id);

        // Stripe a fingir: devolve o PaymentIntent com o estado/valor do booking.
        $this->app->instance(StripePaymentIntentFetcher::class, new class($this) extends StripePaymentIntentFetcher
        {
            public function __construct(private BookingFinalizePaidInBackgroundTest $test) {}

            public function retrieve(int $storeId, string $paymentIntentId): PaymentIntent
            {
                return $this->test->fakeIntent($paymentIntentId);
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function fakeIntent(string $id): PaymentIntent
    {
        $booking = Booking::query()->where('stripe_payment_intent_id', $id)->firstOrFail();

        return PaymentIntent::constructFrom([
            'id' => $id,
            'object' => 'payment_intent',
            'status' => $this->stripeStatus[$id] ?? 'succeeded',
            'amount' => (int) round(((float) $booking->paid_amount) * 100) - (int) ($booking->wallet_applied_cents ?? 0),
            'currency' => 'eur',
            'payment_method_types' => ['mb_way'],
        ]);
    }

    private function paidBooking(string $status = Booking::PAYMENT_PAID): Booking
    {
        $piId = 'pi_'.Str::random(12);
        $booking = Booking::query()->create([
            'store_id' => $this->store->id,
            'public_id' => (string) Str::ulid(),
            'total_price' => 30, 'paid_amount' => 6, 'wallet_applied_cents' => 0,
            'remaining_amount' => 24, 'deposit_percent_used' => 20,
            'payment_status' => $status,
            'stripe_payment_intent_id' => $piId,
            'request_payload' => [
                'name' => 'Cliente Fechou', 'email' => 'fechou@test.test', 'phone' => '+351912000111',
                'date' => '2026-10-21', 'time' => '10:00', 'agent_id' => (string) $this->agent->id,
                'services' => [['id' => $this->service->id]],
            ],
        ]);
        Payment::query()->create([
            'booking_id' => $booking->id, 'stripe_payment_intent_id' => $piId,
            'amount' => 6, 'currency' => 'eur', 'status' => Payment::STATUS_PENDING,
        ]);

        return $booking;
    }

    public function test_espera_3_minutos_pelo_browser_e_depois_cria_a_marcacao(): void
    {
        $booking = $this->paidBooking();

        // Logo a seguir ao pagamento: o browser ainda pode concluir com as escolhas finais.
        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();
        $this->assertNull($booking->fresh()->calendar_event_id);

        Carbon::setTestNow(now()->addMinutes(4));
        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();

        $booking->refresh();
        $this->assertNotNull($booking->calendar_event_id);
        $event = CalendarEvent::query()->findOrFail($booking->calendar_event_id);
        $this->assertSame((int) $this->agent->user_id, (int) $event->user_id);
        $this->assertTrue($event->start_at->equalTo(Carbon::parse('2026-10-21 10:00', $this->tz)));
        $this->assertSame(Booking::PAYMENT_PAID, $booking->payment_status);
        $this->assertSame(Payment::STATUS_SUCCEEDED, $booking->payments()->first()->status);
        $this->assertTrue(Sale::query()->where('calendar_event_id', $event->id)->where('scope', Sale::SCOPE_BOOKING_RESERVA)->exists());
        Notification::assertSentTo($this->rececao, AppointmentNotification::class);
    }

    public function test_nao_duplica_e_respeita_o_que_o_browser_ja_criou(): void
    {
        $booking = $this->paidBooking();
        Carbon::setTestNow(now()->addMinutes(4));

        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();
        Cache::flush();
        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();

        $this->assertSame(1, CalendarEvent::query()->count());
        $this->assertSame(1, Booking::query()->whereNotNull('calendar_event_id')->count());
    }

    public function test_browser_que_volta_depois_ve_a_confirmacao_sem_duplicar(): void
    {
        $booking = $this->paidBooking();
        Carbon::setTestNow(now()->addMinutes(4));
        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();

        $this->postJson(route('booking.payment.complete', ['store' => $this->store->slug]), [
            'booking_public_id' => $booking->public_id,
            'payment_intent_id' => $booking->stripe_payment_intent_id,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame(1, CalendarEvent::query()->count());
    }

    public function test_estado_do_pagamento_para_o_browser_que_volta(): void
    {
        $url = fn (Booking $b) => route('booking.payment.status', ['store' => $this->store->slug, 'booking_public_id' => $b->public_id]);

        // Por pagar: o booking continua como está.
        $pending = $this->paidBooking(Booking::PAYMENT_PENDING);
        $this->getJson($url($pending))->assertOk()->assertExactJson(['state' => 'pending']);

        // Pago (webhook) mas a marcação ainda não foi criada.
        $booking = $this->paidBooking();
        $this->getJson($url($booking))->assertOk()->assertExactJson(['state' => 'processing']);

        // Criada pela tarefa: confirmada, com a página de confirmação (sem iniciar sessão).
        Carbon::setTestNow(now()->addMinutes(4));
        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();
        $this->getJson($url($booking))->assertOk()
            ->assertJsonPath('state', 'confirmed')
            ->assertJsonPath('redirect', route('booking.confirm', ['store' => $this->store->slug]));
        $this->assertGuest();

        // Booking de uma conta de cliente: outra pessoa não fica a saber nada.
        $owner = User::query()->create([
            'name' => 'Dona', 'email' => 'dona-bg@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_CLIENTE,
        ]);
        $booking->update(['authenticated_booking_user_id' => $owner->id]);
        $this->getJson($url($booking))->assertOk()->assertExactJson(['state' => 'pending']);
    }

    public function test_email_com_conta_de_booking_fica_na_ficha_existente_sem_pedir_login(): void
    {
        $client = Client::query()->create([
            'organization_id' => $this->store->organization_id, 'store_id' => $this->store->id,
            'name' => 'Cliente Fechou', 'email' => 'fechou@test.test', 'phone' => '+351912000111',
        ]);
        User::query()->create([
            'name' => 'Cliente Fechou', 'email' => 'fechou@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_CLIENTE, 'client_id' => $client->id,
        ]);
        $booking = $this->paidBooking();
        Carbon::setTestNow(now()->addMinutes(4));

        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();

        $booking->refresh();
        $this->assertNotNull($booking->calendar_event_id);
        $this->assertSame($client->id, (int) $booking->client_id);
        $this->assertSame(1, Client::query()->count());
    }

    public function test_pagamento_falhado_tira_a_reserva_de_a_pagar(): void
    {
        $booking = $this->paidBooking(Booking::PAYMENT_PENDING);
        $hold = BookingSlotHold::query()->create([
            'public_id' => (string) Str::ulid(), 'store_id' => $this->store->id,
            'session_token' => 'tok-x', 'selected_user_id' => $this->agent->user_id,
            'slot_date' => '2026-10-21', 'duration_minutes' => 30, 'agent_id_raw' => (string) $this->agent->id,
            'services_signature' => 'x',
            'slot_start_at' => Carbon::parse('2026-10-21 10:00', $this->tz), 'slot_end_at' => Carbon::parse('2026-10-21 10:30', $this->tz),
            'expires_at' => now()->addMinutes(10), 'payment_started_at' => now(),
        ]);
        $booking->update(['request_payload' => array_merge($booking->request_payload, ['slot_hold_public_id' => $hold->public_id])]);

        $method = new \ReflectionMethod(\App\Http\Controllers\StripeWebhookController::class, 'handlePaymentIntentFailed');
        $method->invoke(app(\App\Http\Controllers\StripeWebhookController::class), (object) ['id' => $booking->stripe_payment_intent_id]);

        $this->assertNull($hold->fresh()->payment_started_at);
        $this->assertNull($hold->fresh()->released_at);
    }

    public function test_ao_fim_de_5_erros_desiste_e_fica_requer_atencao(): void
    {
        $booking = $this->paidBooking();
        // Dados do booking inválidos: a criação da marcação falha sempre.
        $booking->update(['request_payload' => ['name' => 'X']]);

        for ($i = 1; $i <= 7; $i++) {
            Carbon::setTestNow(now()->addMinutes(6));
            $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();
        }

        $booking->refresh();
        $this->assertSame(5, $booking->finalize_attempts);
        $this->assertNotNull($booking->finalize_failed_at);
        $this->assertNotNull($booking->finalize_error);
        $this->assertNull($booking->calendar_event_id);

        $url = route('booking.payment.status', ['store' => $this->store->slug, 'booking_public_id' => $booking->public_id]);
        $this->getJson($url)->assertOk()->assertExactJson(['state' => 'needs_attention']);

        $booking->update(['finalize_resolved_at' => now()]);
        $this->getJson($url)->assertOk()->assertExactJson(['state' => 'closed']);
    }

    public function test_historico_regista_o_pre_pagamento(): void
    {
        $booking = $this->paidBooking();
        Carbon::setTestNow(now()->addMinutes(4));
        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();

        $booking->refresh();
        $log = \App\Models\Activity::query()->where('event', 'pre_pagamento')->where('subject_id', $booking->calendar_event_id)->first();
        $this->assertNotNull($log);
        $lines = $log->properties['alteracoes'];
        $this->assertStringStartsWith('Pago: ', $lines[0]);
        $this->assertTrue(collect($lines)->contains(fn ($l) => str_starts_with($l, 'Falta pagar na loja: ')));
        $this->assertStringContainsString('(cliente · booking online)', (string) $log->properties['synthetic_causer_label']);
    }

    public function test_pagamento_nao_concluido_no_stripe_nao_cria_nada(): void
    {
        $booking = $this->paidBooking(Booking::PAYMENT_PENDING);
        $this->stripeStatus[$booking->stripe_payment_intent_id] = 'requires_action';
        Carbon::setTestNow(now()->addMinutes(4));

        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();

        $this->assertNull($booking->fresh()->calendar_event_id);
        $this->assertSame(0, CalendarEvent::query()->count());
    }

    public function test_sem_webhook_tambem_cria_se_o_stripe_confirmar(): void
    {
        // Webhook não chegou (booking ainda pendente), mas o Stripe diz que foi pago.
        $booking = $this->paidBooking(Booking::PAYMENT_PENDING);
        Carbon::setTestNow(now()->addMinutes(4));

        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();

        $this->assertNotNull($booking->fresh()->calendar_event_id);
    }

    public function test_horario_ocupado_entretanto_cria_na_mesma_e_avisa_a_rececao(): void
    {
        $booking = $this->paidBooking();
        CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'title' => 'Marcada na receção', 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_AGENDADO, 'user_id' => $this->agent->user_id,
            'start_at' => Carbon::parse('2026-10-21 10:30', $this->tz)->utc(),
            'end_at' => Carbon::parse('2026-10-21 11:30', $this->tz)->utc(),
        ]);
        Carbon::setTestNow(now()->addMinutes(4));

        $this->artisan('booking:finalize-paid-without-appointment')->assertSuccessful();

        $this->assertNotNull($booking->fresh()->calendar_event_id);
        Notification::assertSentTo(
            $this->rececao,
            AppointmentNotification::class,
            fn (AppointmentNotification $n) => $n->type === AppointmentNotification::TYPE_ONLINE_BOOKING_CONFLICT,
        );
    }
}
