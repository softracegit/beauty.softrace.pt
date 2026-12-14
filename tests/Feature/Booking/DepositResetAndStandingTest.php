<?php

namespace Tests\Feature\Booking;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Category;
use App\Models\Client;
use App\Models\LegalDocument;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Services\DepositRequirementService;
use App\Support\DepositPolicy;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Faltas anuladas por uma marcação paga a 100% e concluída; situação da cliente (painel/ficha);
 * aceitação dos Termos no histórico da marcação.
 */
class DepositResetAndStandingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Store $store;

    private Client $client;

    private Service $service;

    private User $admin;

    private DepositRequirementService $rules;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:00:00', 'UTC'));

        $this->org = Organization::query()->create(['name' => 'Org Reset', 'slug' => 'org-reset', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $this->org->id, 'name' => 'Loja Reset', 'slug' => 'loja-reset', 'timezone' => 'Europe/Lisbon']);
        $this->client = Client::query()->create([
            'organization_id' => $this->org->id, 'store_id' => $this->store->id, 'name' => 'Cliente Reset',
            'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        $category = Category::query()->create(['store_id' => $this->store->id, 'name' => 'Cat', 'sort_order' => 1]);
        $this->service = Service::query()->create([
            'store_id' => $this->store->id, 'category_id' => $category->id, 'name' => 'Serviço',
            'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $this->admin = User::query()->create([
            'name' => 'Admin Reset', 'email' => 'admin-reset@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $this->org->id,
        ]);
        $this->admin->stores()->sync([$this->store->id]);
        $this->rules = app(DepositRequirementService::class);

        DepositPolicy::setForStore([
            'agenda_enabled' => true,
            'booking_enabled' => true,
            'tiers' => [['up_to' => null, 'mode' => 'percent', 'value' => 20]],
            'who_pays' => DepositPolicy::WHO_RULES,
            'rules_count_from' => '2024-01-01',
        ], $this->store->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function marcacao(string $status, string $startUtc, array $extra = []): CalendarEvent
    {
        $start = Carbon::parse($startUtc, 'UTC');
        $event = CalendarEvent::query()->create(array_merge([
            'store_id' => $this->store->id,
            'client_id' => $this->client->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => $status,
            'title' => 'Marcação',
            'service_id' => $this->service->id,
            'start_at' => $start,
            'end_at' => $start->copy()->addHour(),
        ], $extra));
        CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $this->service->id, 'duration' => 60, 'price' => 30, 'sort_order' => 0,
        ]);

        return $event;
    }

    /** Pré-pagamento (booking) do valor indicado; com $caixa também a fatura final da caixa pelo resto. */
    private function pay(CalendarEvent $event, float $prepaid, float $caixa = 0.0): void
    {
        Booking::query()->create([
            'store_id' => $this->store->id, 'public_id' => (string) Str::ulid(), 'total_price' => 30, 'paid_amount' => $prepaid,
            'remaining_amount' => 30 - $prepaid, 'deposit_percent_used' => 100, 'payment_status' => Booking::PAYMENT_PAID,
            'calendar_event_id' => $event->id, 'client_id' => $this->client->id, 'request_payload' => [],
        ]);
        Sale::query()->create([
            'store_id' => $this->store->id, 'calendar_event_id' => $event->id, 'client_id' => $this->client->id,
            'numero_fatura' => 'FR PRE/'.$event->id, 'data_emissao' => now()->toDateString(),
            'total' => $prepaid, 'valor_pago' => $prepaid, 'payment_method' => Sale::PAYMENT_CARTAO,
            'scope' => Sale::SCOPE_BOOKING_RESERVA, 'status' => Sale::STATUS_PAGO, 'issue_without_fiscal_id' => true,
        ]);
        if ($caixa > 0) {
            Sale::query()->create([
                'store_id' => $this->store->id, 'calendar_event_id' => $event->id, 'client_id' => $this->client->id,
                'numero_fatura' => 'FR CX/'.$event->id, 'data_emissao' => now()->toDateString(),
                'total' => $caixa, 'valor_pago' => $caixa, 'payment_method' => Sale::PAYMENT_DINHEIRO,
                'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO, 'status' => Sale::STATUS_PAGO, 'issue_without_fiscal_id' => true,
            ]);
        }
    }

    private function requirement(): array
    {
        return $this->rules->forClient($this->client, $this->store->id, DepositPolicy::CHANNEL_BOOKING, 50.0);
    }

    public function test_marcacao_paga_a_100_e_concluida_anula_as_faltas_anteriores(): void
    {
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-10-01 10:00:00');
        $this->assertSame(DepositRequirementService::LEVEL_FULL, $this->requirement()['level']);

        $paid = $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-11-01 10:00:00');
        $this->pay($paid, 30.0);

        $r = $this->requirement();
        $this->assertSame(0, $r['incidents']);
        $this->assertSame(DepositRequirementService::LEVEL_NONE, $r['level']);

        // Uma falta depois volta a contar.
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-11-20 10:00:00');
        $this->assertSame(1, $this->requirement()['incidents']);
    }

    public function test_nao_anula_sem_comparecer_nem_com_pagamento_normal_na_caixa(): void
    {
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-10-01 10:00:00');

        // Pagou a 100% mas ainda não compareceu (não concluída).
        $future = $this->marcacao(CalendarEvent::STATUS_CONFIRMADO, '2026-12-20 10:00:00');
        $this->pay($future, 30.0);
        // Pré-pagamento parcial + resto na caixa: não foi pago antecipadamente na totalidade.
        $normal = $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-11-01 10:00:00');
        $this->pay($normal, 6.0, 24.0);

        $this->assertSame(2, $this->requirement()['incidents']);
        $this->assertSame(DepositRequirementService::LEVEL_FULL, $this->requirement()['level']);
    }

    public function test_concluida_antes_da_hora_so_anula_depois_de_comecar(): void
    {
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-10-01 10:00:00');
        // Paga a 100% e já «Pago», mas marcada para daqui a umas horas: a cliente ainda não compareceu.
        $later = $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-12-07 17:00:00');
        $this->pay($later, 30.0);

        $this->assertSame(2, $this->requirement()['incidents']);

        Carbon::setTestNow(Carbon::parse('2026-12-07 17:30:00', 'UTC'));
        $this->assertSame(0, $this->requirement()['incidents']);
    }

    public function test_definicao_desligada_mantem_as_faltas(): void
    {
        $policy = DepositPolicy::forStore($this->store->id);
        $policy['rules_reset_after_full_paid'] = false;
        DepositPolicy::setForStore($policy, $this->store->id);

        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-10-01 10:00:00');
        $paid = $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-11-01 10:00:00');
        $this->pay($paid, 30.0);

        $this->assertSame(2, $this->requirement()['incidents']);
        $this->assertFalse(DepositPolicy::forStore($this->store->id)['rules_reset_after_full_paid']);
    }

    public function test_situacao_da_cliente_para_painel_e_ficha(): void
    {
        $this->assertNull($this->rules->standingForClient($this->client, $this->store->id)['level']);

        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $one = $this->rules->standingForClient($this->client, $this->store->id);
        $this->assertSame('deposit', $one['level']);
        $this->assertSame('Pré-pagamento · 1 falta', $one['label']);
        $this->assertStringContainsString('01/09/2027', (string) $one['detail']);

        $this->marcacao(CalendarEvent::STATUS_CANCELADO, '2026-10-01 10:00:00', ['avisou_dentro_prazo' => false]);
        $two = $this->rules->standingForClient($this->client, $this->store->id);
        $this->assertSame('full', $two['level']);
        $this->assertSame('Paga tudo · 2 faltas', $two['label']);

        // Painel da cliente na Agenda (a ficha usa DAYOFWEEK do MySQL nas estatísticas: não abre em SQLite).
        $this->actingAs($this->admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->getJson(route('agenda.clients', ['client_id' => $this->client->id]))
            ->assertOk()
            ->assertJsonPath('0.deposit_standing.level', 'full');
    }

    public function test_aceitacao_dos_termos_aparece_no_historico_da_marcacao(): void
    {
        $terms = LegalDocument::query()->create([
            'organization_id' => $this->org->id, 'type' => LegalDocument::TYPE_TERMS, 'version' => 3,
            'content' => 'Termos', 'published_at' => Carbon::parse('2026-12-01 10:00:00', 'UTC'),
        ]);
        $privacy = LegalDocument::query()->create([
            'organization_id' => $this->org->id, 'type' => LegalDocument::TYPE_PRIVACY, 'version' => 2,
            'content' => 'Privacidade', 'published_at' => Carbon::parse('2026-11-01 10:00:00', 'UTC'),
        ]);
        Agent::query()->create([
            'user_id' => $this->admin->id, 'store_id' => $this->store->id, 'name' => 'Admin', 'status' => Agent::STATUS_ACTIVE,
        ]);
        $event = $this->marcacao(CalendarEvent::STATUS_CONFIRMADO, '2026-12-10 10:00:00', [
            'user_id' => $this->admin->id,
            'legal_accepted_at' => Carbon::parse('2026-12-05 18:40:00', 'UTC'),
            'legal_accepted_ip' => '203.0.113.7',
            'legal_terms_document_id' => $terms->id,
            'legal_privacy_document_id' => $privacy->id,
        ]);

        $html = $this->actingAs($this->admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->getJson(route('agenda.events.activity_log', $event))
            ->assertOk()
            ->json('html');

        $this->assertStringContainsString('Termos e Política de Privacidade aceites no booking', $html);
        $this->assertStringContainsString('Termos e Condições: versão 3', $html);
        $this->assertStringContainsString('Política de Privacidade: versão 2', $html);
        $this->assertStringContainsString('203.0.113.7', $html);
    }
}
