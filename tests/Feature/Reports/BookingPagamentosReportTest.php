<?php

namespace Tests\Feature\Reports;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Relatórios → Pagamentos Booking (pré-pagamentos e pagamentos totais, como a lista do Stripe). */
class BookingPagamentosReportTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Store $store;

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->org = Organization::query()->create(['name' => 'Org BP', 'slug' => 'org-bp', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $this->org->id, 'name' => 'Loja BP', 'slug' => 'loja-bp', 'timezone' => 'Europe/Lisbon']);
        $this->admin = $this->staff('Admin BP', 'admin-bp@test.test', User::ROLE_ADMIN);
        $this->client = Client::query()->create([
            'organization_id' => $this->org->id, 'store_id' => $this->store->id, 'name' => 'Beatriz Booking',
            'phone' => '+351912000401', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $name, string $email, string $role): User
    {
        $user = User::query()->create([
            'name' => $name, 'email' => $email, 'password' => Hash::make('password'),
            'role' => $role, 'organization_id' => $this->org->id,
        ]);
        Agent::query()->create(['user_id' => $user->id, 'store_id' => $this->store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE]);
        $user->stores()->sync([$this->store->id]);

        return $user;
    }

    private function booking(string $status, float $paid, float $total = 30, ?string $eventStatus = CalendarEvent::STATUS_CONFIRMADO, array $eventExtra = [], int $walletCents = 0): Booking
    {
        $event = null;
        if ($eventStatus !== null) {
            $start = Carbon::parse('2026-12-20 10:00:00', 'UTC');
            $event = CalendarEvent::query()->create(array_merge([
                'store_id' => $this->store->id, 'client_id' => $this->client->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
                'status' => $eventStatus, 'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
            ], $eventExtra));
        }
        $pi = 'pi_'.Str::random(12);
        $booking = Booking::query()->create([
            'store_id' => $this->store->id, 'public_id' => (string) Str::ulid(), 'total_price' => $total, 'paid_amount' => $paid,
            'wallet_applied_cents' => $walletCents, 'remaining_amount' => $total - $paid,
            'deposit_percent_used' => (int) round($paid / $total * 100), 'payment_status' => $status,
            'stripe_payment_intent_id' => $pi, 'calendar_event_id' => $event?->id, 'client_id' => $this->client->id, 'request_payload' => [],
        ]);
        Payment::query()->create([
            'booking_id' => $booking->id, 'stripe_payment_intent_id' => $pi, 'amount' => $paid, 'currency' => 'eur',
            'status' => match ($status) {
                Booking::PAYMENT_PAID => Payment::STATUS_SUCCEEDED,
                Booking::PAYMENT_FAILED => Payment::STATUS_FAILED,
                default => Payment::STATUS_PENDING,
            },
            'failure_message' => $status === Booking::PAYMENT_FAILED ? 'O cartão foi recusado.' : null,
        ]);
        if ($event && $status === Booking::PAYMENT_PAID) {
            Sale::query()->create([
                'store_id' => $this->store->id, 'calendar_event_id' => $event->id, 'client_id' => $this->client->id,
                'numero_fatura' => 'FR PRE/'.$event->id, 'data_emissao' => now()->toDateString(),
                'total' => $paid, 'valor_pago' => $paid, 'payment_method' => Sale::PAYMENT_MBWAY,
                'scope' => Sale::SCOPE_BOOKING_RESERVA, 'status' => Sale::STATUS_PAGO, 'issue_without_fiscal_id' => true,
            ]);
        }

        return $booking;
    }

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id]);
    }

    public function test_lista_pagamentos_com_totais_e_estado_da_marcacao(): void
    {
        $pre = $this->booking(Booking::PAYMENT_PAID, 6);
        $this->booking(Booking::PAYMENT_PAID, 30, 30, CalendarEvent::STATUS_CANCELADO, ['wallet_credit_amount_cents' => 3000, 'avisou_dentro_prazo' => true], 500);
        $failed = $this->booking(Booking::PAYMENT_FAILED, 6, 30, null);
        $this->booking(Booking::PAYMENT_PENDING, 6, 30, null);

        $url = route('relatorios.booking-pagamentos', ['bp_desde' => '2026-12-01', 'bp_ate' => '2026-12-31']);
        $page = $this->as($this->admin)->get($url)->assertOk();
        $page->assertSee('Pagamentos Stripe')
            ->assertSee('Beatriz Booking')
            ->assertSee('20% do total')
            ->assertSee('Pagamento total')
            ->assertSee('MBWay')
            ->assertSee('FR PRE/')
            ->assertSee('30,00 € passaram a créditos')
            ->assertSee('dashboard.stripe.com/', false)
            ->assertSee('31,00 €') // recebido no Stripe: 6 + (30 − 5 em créditos)
            ->assertDontSee($failed->stripe_payment_intent_id); // por defeito só os pagos

        $this->as($this->admin)->get($url.'&bp_estado=falhado')
            ->assertOk()
            ->assertSee('O cartão foi recusado.')
            ->assertDontSee($pre->stripe_payment_intent_id);

        $this->as($this->admin)->get($url.'&bp_estado=todos&bp_pesquisa='.$pre->stripe_payment_intent_id)
            ->assertOk()
            ->assertSee($pre->stripe_payment_intent_id)
            ->assertDontSee($failed->stripe_payment_intent_id);

        $this->as($this->admin)->get($url.'&bp_tipo=total')
            ->assertOk()
            ->assertDontSee($pre->stripe_payment_intent_id);

        $this->as($this->admin)->get(route('relatorios.booking-pagamentos.export', ['bp_desde' => '2026-12-01', 'bp_ate' => '2026-12-31']))
            ->assertOk();
    }

    public function test_comissao_do_stripe_obtida_pelo_comando(): void
    {
        $paid = $this->booking(Booking::PAYMENT_PAID, 30);
        $other = $this->booking(Booking::PAYMENT_PAID, 6);
        $this->booking(Booking::PAYMENT_FAILED, 6, 30, null);
        \App\Support\StripeCredentials::setPublishableKey('pk_test_x', $this->store->id);
        \App\Support\StripeCredentials::setSecretKey('sk_test_x', $this->store->id);
        \App\Support\StripeCredentials::setEnabled(true, $this->store->id);
        \App\Support\StripeCredentials::setWebhookSecret('whsec_x', $this->store->id);

        $this->app->instance(\App\Services\StripePaymentIntentFetcher::class, new class($paid->stripe_payment_intent_id) extends \App\Services\StripePaymentIntentFetcher
        {
            public function __construct(private string $readyPi) {}

            public function feeFor(int $storeId, string $paymentIntentId): ?array
            {
                // O outro pagamento ainda não tem balance transaction no Stripe.
                return $paymentIntentId === $this->readyPi ? ['fee' => 0.70, 'net' => 29.30] : null;
            }
        });

        Carbon::setTestNow(now()->addMinutes(5));
        $this->artisan('booking:sync-stripe-fees')->assertSuccessful();

        $payment = Payment::query()->where('booking_id', $paid->id)->first();
        $this->assertSame('0.70', (string) $payment->stripe_fee);
        $this->assertSame('29.30', (string) $payment->stripe_net);
        $this->assertNull(Payment::query()->where('booking_id', $other->id)->value('stripe_fee'));

        $this->as($this->admin)->get(route('relatorios.booking-pagamentos', ['bp_desde' => '2026-12-01', 'bp_ate' => '2026-12-31']))
            ->assertOk()
            ->assertSee('− 0,70 €', false)
            ->assertSee('líquido 29,30 €')
            ->assertSee('por obter')
            ->assertSee('Comissões Stripe · líquido 35,30 €'); // 36 recebidos − 0,70
    }

    public function test_requer_atencao_e_comissao_que_nao_se_obteve(): void
    {
        $stuck = $this->booking(Booking::PAYMENT_PAID, 6, 30, null);
        $stuck->forceFill(['finalize_attempts' => 5, 'finalize_failed_at' => now(), 'finalize_error' => 'ValidationException: dados inválidos'])->save();
        \App\Support\StripeCredentials::setEnabled(true, $this->store->id);
        \App\Support\StripeCredentials::setPublishableKey('pk_test_x', $this->store->id);
        \App\Support\StripeCredentials::setSecretKey('sk_test_x', $this->store->id);
        \App\Support\StripeCredentials::setWebhookSecret('whsec_x', $this->store->id);
        $this->app->instance(\App\Services\StripePaymentIntentFetcher::class, new class extends \App\Services\StripePaymentIntentFetcher
        {
            public function feeFor(int $storeId, string $paymentIntentId): ?array
            {
                throw new \RuntimeException('Stripe em baixo');
            }
        });

        // A comissão: 10 tentativas (de 30 em 30 min) e desiste.
        for ($i = 1; $i <= 12; $i++) {
            Carbon::setTestNow(now()->addMinutes(31));
            $this->artisan('booking:sync-stripe-fees')->assertSuccessful();
        }
        $payment = Payment::query()->where('booking_id', $stuck->id)->first();
        $this->assertSame(10, $payment->stripe_fee_attempts);
        $this->assertNotNull($payment->stripe_fee_failed_at);

        $url = route('relatorios.booking-pagamentos', ['bp_desde' => '2026-12-01', 'bp_ate' => '2026-12-31', 'bp_estado' => 'todos']);
        $this->as($this->admin)->get($url)
            ->assertOk()
            ->assertSee('1 pagamento recebido não tem marcação criada')
            ->assertSee('Requer atenção')
            ->assertSee('ValidationException: dados inválidos')
            ->assertSee('não obtida')
            ->assertSee('Marcar como resolvido');

        $this->as($this->admin)->post(route('relatorios.booking-pagamentos.resolver', ['booking' => $stuck->id]))->assertRedirect();
        $this->assertNotNull($stuck->fresh()->finalize_resolved_at);
        $this->as($this->admin)->get($url)
            ->assertOk()
            ->assertDontSee('pagamento recebido não tem marcação criada')
            ->assertSee('resolvido à mão');
    }

    public function test_painel_lateral_e_cartoes_que_filtram(): void
    {
        $pre = $this->booking(Booking::PAYMENT_PAID, 6);
        $this->booking(Booking::PAYMENT_PAID, 30);

        $url = route('relatorios.booking-pagamentos', ['bp_desde' => '2026-12-01', 'bp_ate' => '2026-12-31']);
        $this->as($this->admin)->get($url)
            ->assertOk()
            ->assertSee('bp_tipo=pre', false)
            ->assertSee('bp_tipo=total', false)
            ->assertSee(route('relatorios.booking-pagamentos.detalhe', ['booking' => $pre->id]), false)
            ->assertSee('id="bpDetalhe"', false);

        $this->as($this->admin)->get(route('relatorios.booking-pagamentos.detalhe', ['booking' => $pre->id]))
            ->assertOk()
            ->assertSee('6,00 €')
            ->assertSee('Beatriz Booking')
            ->assertSee('Situação no booking')
            ->assertSee('Tentativas no Stripe')
            ->assertSee('Falta pagar na loja')
            ->assertSee('24,00 €')
            ->assertSee('FR PRE/')
            ->assertSee('Abrir na Agenda')
            ->assertSee('Abrir no Stripe')
            ->assertSee($pre->stripe_payment_intent_id);

        // Só o admin.
        $rececao = $this->staff('Rita Receção', 'rececao2-bp@test.test', User::ROLE_RECECAO);
        $status = $this->as($rececao)->get(route('relatorios.booking-pagamentos.detalhe', ['booking' => $pre->id]))->status();
        $this->assertContains($status, [302, 403]);
    }

    public function test_so_o_admin(): void
    {
        $rececao = $this->staff('Rui Receção', 'rececao-bp@test.test', User::ROLE_RECECAO);
        $status = $this->as($rececao)->get(route('relatorios.booking-pagamentos'))->status();
        $this->assertContains($status, [302, 403]);
    }
}
