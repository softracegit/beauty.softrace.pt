<?php

namespace Tests\Feature\Reports;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\AgendaMbwayPendingPayment;
use App\Models\AgendaStripePayment;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Services\AgendaStripePaymentImporter;
use App\Services\AgendaStripePaymentRecorder;
use App\Support\StripeCredentials;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Stripe\PaymentIntent;
use Tests\TestCase;

/** Relatórios → Pagamentos Stripe: os pagamentos Stripe feitos na Agenda junto com os do booking. */
class AgendaStripePagamentosReportTest extends TestCase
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
        $this->org = Organization::query()->create(['name' => 'Org AS', 'slug' => 'org-as', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $this->org->id, 'name' => 'Loja AS', 'slug' => 'loja-as', 'timezone' => 'Europe/Lisbon']);
        $this->admin = $this->staff('Ana Admin', 'admin-as@test.test', User::ROLE_ADMIN);
        $this->client = Client::query()->create([
            'organization_id' => $this->org->id, 'store_id' => $this->store->id, 'name' => 'Carla Agenda',
            'phone' => '+351912000501', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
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

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id]);
    }

    private function event(?Store $store = null): CalendarEvent
    {
        $start = Carbon::parse('2026-12-20 10:00:00', 'UTC');

        return CalendarEvent::query()->create([
            'store_id' => ($store ?? $this->store)->id, 'client_id' => $this->client->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_CONFIRMADO, 'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
    }

    private function sale(CalendarEvent $event, float $total, string $method, string $scope, string $numero): Sale
    {
        return Sale::query()->create([
            'store_id' => $this->store->id, 'calendar_event_id' => $event->id, 'client_id' => $this->client->id,
            'numero_fatura' => $numero, 'data_emissao' => now()->toDateString(),
            'total' => $total, 'valor_pago' => $total, 'payment_method' => $method,
            'scope' => $scope, 'status' => Sale::STATUS_PAGO, 'issue_without_fiscal_id' => true,
        ]);
    }

    private function intent(string $id, int $cents, string $type, array $metadata = [], ?array $balance = null): PaymentIntent
    {
        return PaymentIntent::constructFrom(array_filter([
            'id' => $id, 'object' => 'payment_intent', 'amount' => $cents, 'created' => now()->subMinutes(10)->timestamp,
            'status' => 'succeeded', 'payment_method_types' => [$type], 'metadata' => $metadata,
            'latest_charge' => $balance ? ['id' => 'ch_'.$id, 'object' => 'charge', 'balance_transaction' => ['object' => 'balance_transaction'] + $balance] : null,
        ], fn ($v) => $v !== null));
    }

    private function stripeReady(): void
    {
        StripeCredentials::setEnabled(true, $this->store->id);
        StripeCredentials::setPublishableKey('pk_test_x', $this->store->id);
        StripeCredentials::setSecretKey('sk_test_x', $this->store->id);
        StripeCredentials::setWebhookSecret('whsec_x', $this->store->id);
    }

    public function test_relatorio_junta_pagamentos_da_agenda_e_do_booking(): void
    {
        $recorder = app(AgendaStripePaymentRecorder::class);

        // Pré-pagamento na receção com cartão guardado: 8 € no Stripe + 2 € em créditos, de 30 €.
        $reserva = $this->event();
        $reservaSale = $this->sale($reserva, 10, Sale::PAYMENT_CARTAO, Sale::SCOPE_BOOKING_RESERVA, 'FR REC/1');
        $recorder->recordReserva($reserva, $this->intent('pi_rec_card1', 800, 'card'), $reservaSale, 800, 200, 30, $this->admin->id);
        // A receção cria um registo de booking por baixo: não pode aparecer como pagamento do booking.
        Booking::query()->create([
            'store_id' => $this->store->id, 'public_id' => (string) Str::ulid(), 'total_price' => 30, 'paid_amount' => 10,
            'wallet_applied_cents' => 200, 'remaining_amount' => 20, 'deposit_percent_used' => 33, 'payment_status' => Booking::PAYMENT_PAID,
            'calendar_event_id' => $reserva->id, 'client_id' => $this->client->id, 'request_payload' => ['source' => 'agenda_reception'],
        ]);

        // MB WAY na caixa: 20 €.
        $caixa = $this->event();
        $caixaSale = $this->sale($caixa, 20, Sale::PAYMENT_MBWAY, Sale::SCOPE_CAIXA_LIQUIDACAO, 'FR CX/1');
        $recorder->recordCaixa($caixa, $this->intent('pi_cx_mbway1', 2000, 'mb_way'), $caixaSale, $this->admin->id);
        // Repetido (browser + webhook): não duplica.
        $recorder->recordCaixa($caixa, $this->intent('pi_cx_mbway1', 2000, 'mb_way'), $caixaSale, $this->admin->id);
        $this->assertSame(2, AgendaStripePayment::query()->count());

        // Um pagamento do booking: 6 €.
        $bookingEvent = $this->event();
        $booking = Booking::query()->create([
            'store_id' => $this->store->id, 'public_id' => (string) Str::ulid(), 'total_price' => 30, 'paid_amount' => 6,
            'wallet_applied_cents' => 0, 'remaining_amount' => 24, 'deposit_percent_used' => 20, 'payment_status' => Booking::PAYMENT_PAID,
            'stripe_payment_intent_id' => 'pi_booking001', 'calendar_event_id' => $bookingEvent->id, 'client_id' => $this->client->id, 'request_payload' => [],
        ]);
        Payment::query()->create(['booking_id' => $booking->id, 'stripe_payment_intent_id' => 'pi_booking001', 'amount' => 6, 'currency' => 'eur', 'status' => Payment::STATUS_SUCCEEDED]);

        $range = ['bp_desde' => '2026-12-01', 'bp_ate' => '2026-12-31'];
        $this->as($this->admin)->get(route('relatorios.booking-pagamentos', $range))
            ->assertOk()
            ->assertSee('Pagamentos Stripe')
            ->assertSee('Cartão guardado')
            ->assertSee('Pagamento na caixa')
            ->assertSee('Na caixa da Agenda · 1')
            ->assertSee('34,00 €') // recebido no Stripe: 8 + 20 + 6
            ->assertSee('Recebido no Stripe · 3 pagamentos')
            ->assertSee('FR REC/1')
            ->assertSee('FR CX/1')
            ->assertSee('33% do total')
            ->assertSee(route('relatorios.booking-pagamentos.detalhe-agenda', ['payment' => AgendaStripePayment::query()->where('kind', 'caixa')->value('id')]), false);

        $this->as($this->admin)->get(route('relatorios.booking-pagamentos', $range + ['bp_origem' => 'agenda']))
            ->assertOk()->assertSee('pi_rec_card1')->assertSee('pi_cx_mbway1')->assertDontSee('pi_booking001');
        $this->as($this->admin)->get(route('relatorios.booking-pagamentos', $range + ['bp_origem' => 'booking']))
            ->assertOk()->assertDontSee('pi_rec_card1')->assertSee('pi_booking001');
        $this->as($this->admin)->get(route('relatorios.booking-pagamentos', $range + ['bp_tipo' => 'caixa']))
            ->assertOk()->assertSee('pi_cx_mbway1')->assertDontSee('pi_rec_card1')->assertDontSee('pi_booking001');
        $this->as($this->admin)->get(route('relatorios.booking-pagamentos', $range + ['bp_estado' => 'falhado']))
            ->assertOk()->assertDontSee('pi_rec_card1');

        $id = AgendaStripePayment::query()->where('kind', 'reserva')->value('id');
        $this->as($this->admin)->get(route('relatorios.booking-pagamentos.detalhe-agenda', ['payment' => $id]))
            ->assertOk()
            ->assertSee('Pago na receção')
            ->assertSee('10,00 €')
            ->assertSee('Cobrado por')
            ->assertSee('Ana Admin')
            ->assertSee('Falta pagar na loja')
            ->assertSee('20,00 €')
            ->assertSee('pi_rec_card1');

        $rececao = $this->staff('Rita Receção', 'rececao-as@test.test', User::ROLE_RECECAO);
        $this->assertContains($this->as($rececao)->get(route('relatorios.booking-pagamentos.detalhe-agenda', ['payment' => $id]))->status(), [302, 403]);
    }

    public function test_comissao_dos_pagamentos_da_agenda(): void
    {
        $this->stripeReady();
        $event = $this->event();
        app(AgendaStripePaymentRecorder::class)->recordCaixa($event, $this->intent('pi_cx_fee1', 2000, 'mb_way'), null, null);
        $this->app->instance(\App\Services\StripePaymentIntentFetcher::class, new class extends \App\Services\StripePaymentIntentFetcher
        {
            public function feeFor(int $storeId, string $paymentIntentId): ?array
            {
                return ['fee' => 0.45, 'net' => 19.55];
            }
        });

        Carbon::setTestNow(now()->addMinutes(5));
        $this->artisan('booking:sync-stripe-fees')->assertSuccessful();

        $payment = AgendaStripePayment::query()->first();
        $this->assertSame('0.45', (string) $payment->stripe_fee);
        $this->assertSame('19.55', (string) $payment->stripe_net);
    }

    public function test_importa_pagamentos_antigos_da_agenda_sem_duplicar(): void
    {
        $this->stripeReady();
        $reserva = $this->event();
        $reservaSale = $this->sale($reserva, 9, Sale::PAYMENT_MBWAY, Sale::SCOPE_BOOKING_RESERVA, 'FR REC/9');
        $caixa = $this->event();
        $caixaSale = $this->sale($caixa, 25, Sale::PAYMENT_MBWAY, Sale::SCOPE_CAIXA_LIQUIDACAO, 'FR CX/9');
        AgendaMbwayPendingPayment::query()->create([
            'stripe_payment_intent_id' => 'pi_old_cx', 'flow' => AgendaMbwayPendingPayment::FLOW_CHECKOUT, 'store_id' => $this->store->id,
            'calendar_event_id' => $caixa->id, 'staff_user_id' => $this->admin->id, 'status' => AgendaMbwayPendingPayment::STATUS_COMPLETED,
            'payload' => [], 'sale_id' => $caixaSale->id, 'completed_at' => now(),
        ]);
        $outraLoja = Store::query()->create(['organization_id' => $this->org->id, 'name' => 'Outra', 'slug' => 'outra-as', 'timezone' => 'Europe/Lisbon']);
        $alheio = $this->event($outraLoja);

        $intents = [
            'reserva' => [
                $this->intent('pi_old_res', 900, 'mb_way', ['agenda_deposit' => '1', 'event_id' => (string) $reserva->id, 'wallet_apply_cents' => '0'], ['fee' => 30, 'net' => 870]),
                $this->intent('pi_old_alheio', 500, 'card', ['agenda_deposit' => '1', 'event_id' => (string) $alheio->id]),
            ],
            'caixa' => [
                $this->intent('pi_old_cx', 2500, 'mb_way', ['agenda_flow' => 'checkout', 'agenda_anchor_event_id' => (string) $caixa->id]),
            ],
        ];
        $this->app->instance(AgendaStripePaymentImporter::class, new class($intents) extends AgendaStripePaymentImporter
        {
            public function __construct(private array $intents) {}

            protected function search(int $storeId, string $query): iterable
            {
                return str_contains($query, 'agenda_deposit') ? $this->intents['reserva'] : $this->intents['caixa'];
            }
        });

        $this->artisan('stripe:import-agenda-payments', ['--loja' => $this->store->id])
            ->expectsOutputToContain('Importados: 2 · já existiam: 0 · sem correspondência: 1')
            ->assertSuccessful();
        $this->artisan('stripe:import-agenda-payments', ['--loja' => $this->store->id])
            ->expectsOutputToContain('Importados: 0 · já existiam: 2')
            ->assertSuccessful();

        $res = AgendaStripePayment::query()->where('stripe_payment_intent_id', 'pi_old_res')->first();
        $this->assertSame(AgendaStripePayment::KIND_RESERVA, $res->kind);
        $this->assertSame($reservaSale->id, (int) $res->sale_id);
        $this->assertSame('0.30', (string) $res->stripe_fee);
        $cx = AgendaStripePayment::query()->where('stripe_payment_intent_id', 'pi_old_cx')->first();
        $this->assertSame(AgendaStripePayment::KIND_CAIXA, $cx->kind);
        $this->assertSame($caixaSale->id, (int) $cx->sale_id);
        $this->assertSame($this->admin->id, (int) $cx->staff_user_id);
        $this->assertSame('25.00', (string) $cx->amount);
        $this->assertNull($cx->stripe_fee);
    }
}
