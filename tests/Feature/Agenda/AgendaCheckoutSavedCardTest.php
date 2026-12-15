<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\AgendaStripePayment;
use App\Models\BookingSavedCard;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\CrmSetting;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Services\AgendaSavedCardCharger;
use App\Support\StripeCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use Tests\Support\OpensCashRegister;
use Tests\TestCase;

/** Caixa da Agenda → «Cartão guardado»: cobra no Stripe e só depois regista a venda. */
class AgendaCheckoutSavedCardTest extends TestCase
{
    use OpensCashRegister;
    use RefreshDatabase;

    private Store $store;

    private User $staff;

    private Client $client;

    private CalendarEvent $event;

    private BookingSavedCard $card;

    protected function setUp(): void
    {
        parent::setUp();
        // A marcação só pode ser paga no próprio dia: hora fixa para o teste não depender da hora a que corre.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-10 11:00:00', 'Europe/Lisbon'));
        $org = Organization::query()->create(['name' => 'Org SC', 'slug' => 'org-sc', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja SC', 'slug' => 'loja-sc']);
        StripeCredentials::setEnabled(true, $this->store->id);
        StripeCredentials::setPublishableKey('pk_test_x', $this->store->id);
        StripeCredentials::setSecretKey('sk_test_x', $this->store->id);
        StripeCredentials::setWebhookSecret('whsec_x', $this->store->id);
        CrmSetting::setPaymentMethodsConfig([
            ['code' => Sale::PAYMENT_DINHEIRO, 'agenda' => true, 'booking' => false, 'sort' => 0],
            ['code' => Sale::PAYMENT_CARTAO, 'agenda' => true, 'booking' => false, 'sort' => 10],
        ], $this->store->id);

        $this->client = Client::query()->create([
            'store_id' => $this->store->id, 'organization_id' => $org->id, 'name' => 'Cliente Cartão',
            'type' => Client::TYPE_POTENCIAL_CLIENTE, 'stripe_customer_id' => 'cus_sc1',
        ]);
        $this->card = BookingSavedCard::query()->create([
            'client_id' => $this->client->id, 'stripe_customer_id' => 'cus_sc1', 'stripe_payment_method_id' => 'pm_sc1',
            'brand' => 'visa', 'last4' => '4242', 'exp_month' => 1, 'exp_year' => 2031, 'is_default' => true,
        ]);
        $this->event = CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $this->client->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_AGENDADO, 'title' => 'Marcação', 'start_at' => now()->addHour(), 'end_at' => now()->addHours(2),
        ]);
        $this->staff = User::query()->create([
            'name' => 'Admin SC', 'email' => 'admin-sc@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $this->staff->id, 'store_id' => $this->store->id, 'name' => 'Admin SC', 'status' => Agent::STATUS_ACTIVE]);
        $this->staff->stores()->sync([$this->store->id]);
        $this->openCashRegisterForStore($this->staff, $this->store);
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function payload(array $extra = []): array
    {
        return $extra + [
            'event_id' => $this->event->id,
            'invoice_fiscal_mode' => 'consumer',
            'charge_token' => 'tok-12345678',
            'items' => [['tipo' => 'servico', 'descricao' => 'Manicure', 'quantidade' => 1, 'preco_unitario' => 30, 'subtotal' => 30]],
        ];
    }

    private function as()
    {
        return $this->actingAs($this->staff)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id]);
    }

    /** @param  \Closure(array): PaymentIntent  $onCharge */
    private function fakeCharger(\Closure $onCharge, ?\Closure $onRefund = null): object
    {
        $fake = new class($onCharge, $onRefund) extends AgendaSavedCardCharger
        {
            public array $charges = [];

            public array $refunds = [];

            public function __construct(private \Closure $onCharge, private ?\Closure $onRefund) {}

            public function charge(int $storeId, string $customerId, string $paymentMethodId, int $amountCents, string $description, array $metadata, string $idempotencyKey): PaymentIntent
            {
                $this->charges[] = compact('customerId', 'paymentMethodId', 'amountCents', 'idempotencyKey');

                return ($this->onCharge)(end($this->charges));
            }

            public function refund(int $storeId, string $paymentIntentId): void
            {
                $this->refunds[] = $paymentIntentId;
                if ($this->onRefund) {
                    ($this->onRefund)($paymentIntentId);
                }
            }
        };
        $this->app->instance(AgendaSavedCardCharger::class, $fake);

        return $fake;
    }

    private function intent(string $status, int $amount): PaymentIntent
    {
        return PaymentIntent::constructFrom([
            'id' => 'pi_sc_'.$status, 'object' => 'payment_intent', 'status' => $status, 'amount' => $amount,
            'created' => now()->timestamp, 'payment_method_types' => ['card'],
        ]);
    }

    public function test_cobra_no_stripe_e_regista_a_venda(): void
    {
        $fake = $this->fakeCharger(fn (array $c) => $this->intent('succeeded', $c['amountCents']));

        $this->as()->postJson(route('agenda.checkout.saved-card'), $this->payload())->assertOk()->assertJsonPath('success', true);

        $this->assertCount(1, $fake->charges);
        $this->assertSame(3000, $fake->charges[0]['amountCents']);
        $this->assertSame('cus_sc1', $fake->charges[0]['customerId']);
        $this->assertSame('pm_sc1', $fake->charges[0]['paymentMethodId']);
        $this->assertStringContainsString('tok-12345678', $fake->charges[0]['idempotencyKey']);
        $this->assertDatabaseHas('sales', ['calendar_event_id' => $this->event->id, 'payment_method' => Sale::PAYMENT_CARTAO, 'status' => Sale::STATUS_PAGO]);
        $this->assertSame(CalendarEvent::STATUS_COMPLETO, $this->event->fresh()->status);
        $row = AgendaStripePayment::query()->first();
        $this->assertSame(AgendaStripePayment::KIND_CAIXA, $row->kind);
        $this->assertSame('pi_sc_succeeded', $row->stripe_payment_intent_id);
    }

    public function test_banco_pede_confirmacao_nao_regista_nada(): void
    {
        $this->fakeCharger(function () {
            throw CardException::factory('Authentication required', 402, null, null, null, 'authentication_required');
        });

        $this->as()->postJson(route('agenda.checkout.saved-card'), $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('error', 'O banco pediu confirmação da cliente (3D Secure). Nada foi cobrado: use MB WAY, TPA ou dinheiro.');
        $this->assertDatabaseMissing('sales', ['calendar_event_id' => $this->event->id]);
        $this->assertSame(0, AgendaStripePayment::query()->count());
    }

    public function test_pagamento_nao_concluido_nao_regista_nada(): void
    {
        $this->fakeCharger(fn (array $c) => $this->intent('requires_action', $c['amountCents']));

        $this->as()->postJson(route('agenda.checkout.saved-card'), $this->payload())->assertStatus(422);
        $this->assertDatabaseMissing('sales', ['calendar_event_id' => $this->event->id]);
    }

    public function test_venda_falha_depois_de_cobrar_devolve_o_pagamento(): void
    {
        // A marcação deixa de poder ser paga entre a cobrança e o registo da venda.
        $fake = $this->fakeCharger(function (array $c) {
            $this->event->forceFill(['status' => CalendarEvent::STATUS_CANCELADO])->save();

            return $this->intent('succeeded', $c['amountCents']);
        });

        $this->as()->postJson(route('agenda.checkout.saved-card'), $this->payload())
            ->assertStatus(422)
            ->assertJsonFragment(['error' => 'Esta marcação não pode ser paga. A venda não foi registada, por isso o pagamento foi devolvido no Stripe.']);
        $this->assertSame(['pi_sc_succeeded'], $fake->refunds);
        $this->assertDatabaseMissing('sales', ['calendar_event_id' => $this->event->id]);
    }

    public function test_caixa_nao_regista_cartao_guardado_sem_cobrar(): void
    {
        $this->as()->postJson(route('agenda.checkout.store'), $this->payload(['payment_method' => Sale::PAYMENT_CARTAO]))
            ->assertStatus(422);
        $this->assertDatabaseMissing('sales', ['calendar_event_id' => $this->event->id]);
    }

    public function test_cartao_de_outra_cliente_nao_e_cobrado(): void
    {
        $outra = Client::query()->create(['store_id' => $this->store->id, 'name' => 'Outra', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);
        $alheio = BookingSavedCard::query()->create([
            'client_id' => $outra->id, 'stripe_customer_id' => 'cus_outra', 'stripe_payment_method_id' => 'pm_outra', 'brand' => 'visa', 'last4' => '1111',
        ]);
        $fake = $this->fakeCharger(fn (array $c) => $this->intent('succeeded', $c['amountCents']));

        $this->as()->postJson(route('agenda.checkout.saved-card'), $this->payload(['saved_card_id' => $alheio->id]))
            ->assertStatus(422)->assertJsonPath('error', 'Cartão guardado não encontrado.');
        $this->assertCount(0, $fake->charges);
    }
}
