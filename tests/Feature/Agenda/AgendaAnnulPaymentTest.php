<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\AgendaStripePayment;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\ClientWalletTransaction;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Services\AgendaSavedCardCharger;
use App\Services\AgendaStripePaymentImporter;
use App\Services\ClientWalletService;
use App\Support\ApplicableFees;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Agenda → «Pago» → «Anular pagamento» (só admin). */
class AgendaAnnulPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Client $client;

    private CalendarEvent $event;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Europe/Lisbon'));
        $org = Organization::query()->create(['name' => 'Org AP', 'slug' => 'org-ap', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja AP', 'slug' => 'loja-ap', 'timezone' => 'Europe/Lisbon']);
        $this->client = Client::query()->create(['store_id' => $this->store->id, 'organization_id' => $org->id, 'name' => 'Cliente AP', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);
        $this->event = CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $this->client->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_COMPLETO, 'title' => 'Marcação', 'start_at' => now()->subHour(), 'end_at' => now(),
        ]);
        $this->admin = $this->user(User::ROLE_ADMIN, 'admin-ap@test.test');
        config(['crm_access.annul_payment_user_ids' => [(int) $this->admin->id]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role, string $email): User
    {
        $u = User::query()->create(['name' => 'U '.$role, 'email' => $email, 'password' => Hash::make('password'), 'role' => $role, 'organization_id' => $this->store->organization_id]);
        Agent::query()->create(['user_id' => $u->id, 'store_id' => $this->store->id, 'name' => $u->name, 'status' => Agent::STATUS_ACTIVE]);
        $u->stores()->sync([$this->store->id]);

        return $u;
    }

    private function sale(array $a): Sale
    {
        return Sale::query()->create($a + [
            'store_id' => $this->store->id, 'calendar_event_id' => $this->event->id, 'client_id' => $this->client->id,
            'data_emissao' => now()->toDateString(), 'issue_without_fiscal_id' => true, 'status' => Sale::STATUS_PAGO,
        ]);
    }

    private function as(User $u)
    {
        return $this->actingAs($u)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id]);
    }

    private function fakeRefunds(): object
    {
        $fake = new class extends AgendaSavedCardCharger
        {
            public array $refunds = [];

            public function __construct() {}

            public function refund(int $storeId, string $paymentIntentId): void
            {
                $this->refunds[] = $paymentIntentId;
            }
        };
        $this->app->instance(AgendaSavedCardCharger::class, $fake);

        return $fake;
    }

    public function test_anula_pagamento_stripe_mantem_pre_pagamento(): void
    {
        $pre = $this->sale(['numero_fatura' => 'FR AP/1', 'total' => 6, 'valor_pago' => 6, 'payment_method' => Sale::PAYMENT_MBWAY, 'scope' => Sale::SCOPE_BOOKING_RESERVA]);
        $caixa = $this->sale(['numero_fatura' => 'FR AP/2', 'total' => 24, 'valor_pago' => 24, 'payment_method' => Sale::PAYMENT_MBWAY, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO]);
        AgendaStripePayment::query()->create([
            'store_id' => $this->store->id, 'calendar_event_id' => $this->event->id, 'client_id' => $this->client->id, 'sale_id' => $caixa->id,
            'stripe_payment_intent_id' => 'pi_ap_caixa', 'kind' => AgendaStripePayment::KIND_CAIXA, 'method' => AgendaStripePayment::METHOD_MBWAY,
            'amount' => 24, 'paid_at' => now(),
        ]);
        $fake = $this->fakeRefunds();

        $this->as($this->admin)->getJson(route('agenda.events.annul_payment.preview', $this->event))
            ->assertOk()
            ->assertJsonPath('stripe_total', 24)
            ->assertJsonPath('pre_pagamento', 6)
            ->assertJsonCount(1, 'items');

        $this->as($this->admin)->postJson(route('agenda.events.annul_payment', $this->event), ['reason' => 'Marcação errada', 'refund_stripe' => true])
            ->assertOk()->assertJsonPath('success', true);

        $caixa->refresh();
        $this->assertSame(Sale::STATUS_ANULADO, $caixa->status);
        $this->assertNotNull($caixa->payment_reversed_at);
        $this->assertSame(Sale::STATUS_PAGO, $pre->fresh()->status);
        $this->assertSame(['pi_ap_caixa'], $fake->refunds);
        $this->assertNotNull(AgendaStripePayment::query()->first()->refunded_at);
        $this->assertSame(CalendarEvent::STATUS_TERMINADO, $this->event->fresh()->status);
        // Só o pré-pagamento conta como pago.
        $this->assertSame(6.0, ApplicableFees::marcacaoMoneyTowardSubtotal((int) $this->event->id));
        $log = Activity::query()->where('event', 'pagamento_anulado')->first();
        $this->assertNotNull($log);
        $this->assertContains('Motivo: Marcação errada', $log->properties['alteracoes']);
        $this->assertContains('Reembolsado no Stripe: 24,00 €', $log->properties['alteracoes']);
        $this->assertContains('Pré-pagamento mantém-se: 6,00 €', $log->properties['alteracoes']);
    }

    public function test_devolve_creditos_e_avisa_dinheiro(): void
    {
        $wallet = app(ClientWalletService::class);
        $wallet->credit($this->client, 1000, ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY, 'ap-cr');
        $cred = $this->sale(['numero_fatura' => 'FR AP/3', 'total' => 10, 'valor_pago' => 10, 'payment_method' => Sale::PAYMENT_CREDITOS_CARTEIRA, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO]);
        $wallet->debit($this->client, 1000, ClientWalletTransaction::TYPE_DEBIT_POS_CHECKOUT, 'ap-db', ['sale_id' => $cred->id]);
        $this->sale(['numero_fatura' => 'FR AP/4', 'total' => 5, 'valor_pago' => 5, 'payment_method' => Sale::PAYMENT_DINHEIRO, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO]);
        $this->fakeRefunds();

        $res = $this->as($this->admin)->postJson(route('agenda.events.annul_payment', $this->event), ['reason' => 'Teste'])->assertOk();

        $this->assertSame(1000, (int) $this->client->fresh()->wallet_balance_cents);
        $this->assertDatabaseHas('client_wallet_transactions', ['sale_id' => $cred->id, 'type' => ClientWalletTransaction::TYPE_CREDIT_PAYMENT_REVERSED, 'amount_cents' => 1000]);
        $this->assertContains('Devolva 5,00 € à cliente (dinheiro, TPA ou transferência).', $res->json('warnings'));
        $this->assertSame(0.0, ApplicableFees::marcacaoMoneyTowardSubtotal((int) $this->event->id));
    }

    public function test_so_admin_anula(): void
    {
        $this->sale(['numero_fatura' => 'FR AP/5', 'total' => 5, 'valor_pago' => 5, 'payment_method' => Sale::PAYMENT_DINHEIRO, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO]);
        $rec = $this->user(User::ROLE_RECECAO, 'rec-ap@test.test');
        $this->as($rec)->getJson(route('agenda.events.annul_payment.preview', $this->event))->assertForbidden();
        $this->as($rec)->postJson(route('agenda.events.annul_payment', $this->event), ['reason' => 'x'])->assertForbidden();
        $this->assertDatabaseMissing('sales', ['status' => Sale::STATUS_ANULADO]);
    }

    public function test_admin_fora_da_lista_nao_anula(): void
    {
        $this->sale(['numero_fatura' => 'FR AP/11', 'total' => 5, 'valor_pago' => 5, 'payment_method' => Sale::PAYMENT_DINHEIRO, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO]);
        $other = $this->user(User::ROLE_ADMIN, 'admin2-ap@test.test');
        $this->as($other)->getJson(route('agenda.events.annul_payment.preview', $this->event))->assertForbidden();
        $this->as($other)->postJson(route('agenda.events.annul_payment', $this->event), ['reason' => 'x'])->assertForbidden();
        $this->assertFalse($other->canAnnulPayments());
        $this->assertTrue($this->admin->canAnnulPayments());
    }

    public function test_assistente_ai_segue_a_lista_do_env(): void
    {
        $other = $this->user(User::ROLE_ADMIN, 'admin3-ap@test.test');
        config(['ai_assistant.user_ids' => [(int) $other->id]]);
        $this->assertTrue($other->canAccessAi());
        $this->assertFalse($this->admin->canAccessAi());
    }

    public function test_sem_pagamento_na_loja_nao_anula(): void
    {
        $this->sale(['numero_fatura' => 'FR AP/6', 'total' => 6, 'valor_pago' => 6, 'payment_method' => Sale::PAYMENT_MBWAY, 'scope' => Sale::SCOPE_BOOKING_RESERVA]);
        $this->as($this->admin)->getJson(route('agenda.events.annul_payment.preview', $this->event))->assertStatus(422);
    }

    private function fakeImporter(?\Closure $onSearch = null): object
    {
        $fake = new class extends AgendaStripePaymentImporter
        {
            public int $calls = 0;

            public ?\Closure $onSearch = null;

            public function importCaixaForEvent(CalendarEvent $event): int
            {
                $this->calls++;

                return $this->onSearch ? (int) ($this->onSearch)($event) : 0;
            }
        };
        $fake->onSearch = $onSearch;
        $this->app->instance(AgendaStripePaymentImporter::class, $fake);

        return $fake;
    }

    private function cardRow(?int $saleId, string $pi, float $amount = 24): AgendaStripePayment
    {
        return AgendaStripePayment::query()->create([
            'store_id' => $this->store->id, 'calendar_event_id' => $this->event->id, 'client_id' => $this->client->id, 'sale_id' => $saleId,
            'stripe_payment_intent_id' => $pi, 'kind' => AgendaStripePayment::KIND_CAIXA, 'method' => AgendaStripePayment::METHOD_CARD,
            'amount' => $amount, 'paid_at' => now(),
        ]);
    }

    public function test_cartao_guardado_de_fatura_reemitida_e_reembolsavel(): void
    {
        $old = $this->sale(['numero_fatura' => 'FR AP/7', 'total' => 24, 'valor_pago' => 24, 'payment_method' => Sale::PAYMENT_CARTAO, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO, 'status' => Sale::STATUS_ANULADO]);
        $this->sale(['numero_fatura' => 'FR AP/8', 'total' => 24, 'valor_pago' => 24, 'payment_method' => Sale::PAYMENT_CARTAO, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO]);
        $this->cardRow($old->id, 'pi_ap_reemitida');
        $importer = $this->fakeImporter();
        $fake = $this->fakeRefunds();

        $this->as($this->admin)->getJson(route('agenda.events.annul_payment.preview', $this->event))
            ->assertOk()->assertJsonPath('stripe_total', 24)->assertJsonPath('items.0.kind', 'stripe');
        $this->assertSame(0, $importer->calls);

        $this->as($this->admin)->postJson(route('agenda.events.annul_payment', $this->event), ['reason' => 'Teste', 'refund_stripe' => true])->assertOk();
        $this->assertSame(['pi_ap_reemitida'], $fake->refunds);
    }

    public function test_cartao_guardado_sem_registo_procura_no_stripe(): void
    {
        $sale = $this->sale(['numero_fatura' => 'FR AP/9', 'total' => 24, 'valor_pago' => 24, 'payment_method' => Sale::PAYMENT_CARTAO, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO]);
        $importer = $this->fakeImporter(function () use ($sale) {
            $this->cardRow($sale->id, 'pi_ap_importado');

            return 1;
        });

        $this->as($this->admin)->getJson(route('agenda.events.annul_payment.preview', $this->event))
            ->assertOk()->assertJsonPath('stripe_total', 24)->assertJsonPath('items.0.stripe_pi', 'pi_ap_importado');
        $this->assertSame(1, $importer->calls);
    }

    public function test_cartao_guardado_nao_encontrado_avisa_sem_mandar_devolver_a_mao(): void
    {
        $this->sale(['numero_fatura' => 'FR AP/10', 'total' => 24, 'valor_pago' => 24, 'payment_method' => Sale::PAYMENT_CARTAO, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO]);
        $this->fakeImporter();
        $this->fakeRefunds();

        $this->as($this->admin)->getJson(route('agenda.events.annul_payment.preview', $this->event))
            ->assertOk()
            ->assertJsonPath('stripe_total', 0)
            ->assertJsonPath('manual_total', 0)
            ->assertJsonPath('stripe_missing_total', 24)
            ->assertJsonPath('items.0.kind', 'stripe_missing');

        $res = $this->as($this->admin)->postJson(route('agenda.events.annul_payment', $this->event), ['reason' => 'Teste'])->assertOk();
        $this->assertStringContainsString('Não encontrei no Stripe', implode(' ', $res->json('warnings')));
    }
}
