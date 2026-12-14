<?php

namespace Tests\Feature\Booking;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\CrmSetting;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\DepositRequirementService;
use App\Support\DepositPolicy;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Quem paga ao marcar (Termos, cláusulas 4 e 5): novas e com faltas recentes pagam pré-pagamento,
 * com 2 faltas paga-se tudo, clientes habituais sem faltas não pagam; «não conta» tira a falta da conta.
 */
class DepositRequirementRulesTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Store $otherStore;

    private Client $client;

    private DepositRequirementService $rules;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:00:00', 'UTC'));

        $org = Organization::query()->create(['name' => 'Org Regras', 'slug' => 'org-regras', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja A', 'slug' => 'loja-a-regras']);
        $this->otherStore = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja B', 'slug' => 'loja-b-regras']);
        $this->client = Client::query()->create([
            'store_id' => $this->store->id,
            'name' => 'Cliente Regras',
            'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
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

    private function marcacao(string $status, string $startUtc, ?Store $store = null, array $extra = []): CalendarEvent
    {
        $start = Carbon::parse($startUtc, 'UTC');

        return CalendarEvent::query()->create(array_merge([
            'store_id' => ($store ?? $this->store)->id,
            'client_id' => $this->client->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => $status,
            'title' => 'Marcação',
            'start_at' => $start,
            'end_at' => $start->copy()->addHour(),
        ], $extra));
    }

    private function booking(?Client $client = null): array
    {
        return $this->rules->forClient($client, $this->store->id, DepositPolicy::CHANNEL_BOOKING, 50.0);
    }

    public function test_cliente_nova_paga_pre_pagamento(): void
    {
        $semFicha = $this->booking(null);
        $this->assertSame(DepositRequirementService::LEVEL_DEPOSIT, $semFicha['level']);
        $this->assertSame(10.0, $semFicha['amount']);
        $this->assertSame('new_client', $semFicha['reason']);

        // Anuladas e canceladas dentro do prazo não tiram o estatuto de nova.
        $this->marcacao(CalendarEvent::STATUS_ANULADO, '2026-11-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_CANCELADO, '2026-11-02 10:00:00', null, ['avisou_dentro_prazo' => true]);

        $r = $this->booking($this->client);
        $this->assertTrue($r['is_new']);
        $this->assertSame(DepositRequirementService::LEVEL_DEPOSIT, $r['level']);
    }

    public function test_cliente_habitual_sem_faltas_nao_paga(): void
    {
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-10-01 10:00:00');

        $r = $this->booking($this->client);
        $this->assertSame(DepositRequirementService::LEVEL_NONE, $r['level']);
        $this->assertSame(0.0, $r['amount']);
        $this->assertSame('regular_client', $r['reason']);
    }

    public function test_marcacoes_futuras_por_pagar_continuam_a_pedir_pre_pagamento(): void
    {
        // Já tem marcações feitas, mas nenhuma visita concluída: cada marcação nova paga o pré-pagamento.
        $this->marcacao(CalendarEvent::STATUS_CONFIRMADO, '2026-12-20 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_AGENDADO, '2026-12-27 10:00:00');

        $this->assertTrue($this->rules->isNewClient($this->client));
        $r = $this->booking($this->client);
        $this->assertSame(DepositRequirementService::LEVEL_DEPOSIT, $r['level']);
        $this->assertSame('new_client', $r['reason']);

        // Depois da primeira visita concluída passa a habitual.
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-10-01 10:00:00');
        $this->assertFalse($this->rules->isNewClient($this->client));
        $this->assertSame(DepositRequirementService::LEVEL_NONE, $this->booking($this->client)['level']);
    }

    public function test_uma_falta_noutra_loja_da_organizacao_pede_pre_pagamento(): void
    {
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-11-15 10:00:00', $this->otherStore);

        $r = $this->booking($this->client);
        $this->assertSame(DepositRequirementService::LEVEL_DEPOSIT, $r['level']);
        $this->assertSame('incidents', $r['reason']);
        $this->assertSame(1, $r['incidents']);
    }

    public function test_duas_faltas_pedem_pagamento_integral(): void
    {
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-10-15 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_CANCELADO, '2026-11-15 10:00:00', null, ['avisou_dentro_prazo' => false]);

        $r = $this->booking($this->client);
        $this->assertSame(DepositRequirementService::LEVEL_FULL, $r['level']);
        $this->assertSame(50.0, $r['amount']);
        $this->assertSame('incidents_full', $r['reason']);
    }

    public function test_faltas_com_mais_de_12_meses_e_cancelamentos_no_prazo_nao_contam(): void
    {
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2025-11-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_CANCELADO, '2026-11-15 10:00:00', null, ['avisou_dentro_prazo' => true]);

        $this->assertSame(0, $this->rules->countIncidents($this->client));
        $this->assertSame(DepositRequirementService::LEVEL_NONE, $this->booking($this->client)['level']);
    }

    public function test_todas_pagam_e_nenhuma_paga(): void
    {
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-09-01 10:00:00');
        $policy = DepositPolicy::forStore($this->store->id);

        DepositPolicy::setForStore(array_merge($policy, ['who_pays' => DepositPolicy::WHO_ALL]), $this->store->id);
        $this->assertSame(DepositRequirementService::LEVEL_DEPOSIT, $this->booking($this->client)['level']);

        DepositPolicy::setForStore(array_merge($policy, ['who_pays' => DepositPolicy::WHO_NONE]), $this->store->id);
        $this->assertSame(DepositRequirementService::LEVEL_NONE, $this->booking(null)['level']);
        $this->assertFalse(DepositPolicy::isBookingEnabled($this->store->id));
        $this->assertFalse(CrmSetting::onlineBookingPaymentRequired($this->store->id));
    }

    public function test_limites_configuraveis(): void
    {
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-10-15 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-11-15 10:00:00');
        $policy = DepositPolicy::forStore($this->store->id);

        // Pagamento integral desligado (0) e pré-pagamento só a partir de 3 faltas.
        DepositPolicy::setForStore(array_merge($policy, ['rules_full_after' => 0, 'rules_deposit_after' => 3]), $this->store->id);
        $this->assertSame(DepositRequirementService::LEVEL_NONE, $this->booking($this->client)['level']);

        DepositPolicy::setForStore(array_merge($policy, ['rules_full_after' => 0, 'rules_deposit_after' => 2]), $this->store->id);
        $this->assertSame(DepositRequirementService::LEVEL_DEPOSIT, $this->booking($this->client)['level']);
    }

    public function test_nao_conta_tira_a_falta_das_regras_e_pode_voltar_a_contar(): void
    {
        $org = $this->store->organization;
        $mk = function (string $email, string $role) use ($org): User {
            $u = User::query()->create([
                'name' => $email, 'email' => $email, 'password' => Hash::make('password'),
                'role' => $role, 'organization_id' => $org->id,
            ]);
            Agent::query()->create(['user_id' => $u->id, 'store_id' => $this->store->id, 'name' => $email, 'status' => Agent::STATUS_ACTIVE]);
            $u->stores()->sync([$this->store->id]);

            return $u;
        };
        $admin = $mk('admin-regras@test.test', User::ROLE_ADMIN);
        $rececao = $mk('rececao-regras@test.test', User::ROLE_RECECAO);

        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-09-01 10:00:00');
        $falta = $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-11-15 10:00:00');
        $this->assertSame(1, $this->rules->countIncidents($this->client));

        $this->actingAs($rececao)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->postJson(route('relatorios.marcacoes.incident-waiver', $falta), ['incident_waived_reason' => 'Urgência']);
        // Só administradores: a receção não consegue (sem acesso aos relatórios ou 403).
        $this->assertNull($falta->fresh()->incident_waived_at);

        $this->actingAs($admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->postJson(route('relatorios.marcacoes.incident-waiver', $falta), [])
            ->assertStatus(422);

        $this->actingAs($admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->post(route('relatorios.marcacoes.incident-waiver', $falta), ['incident_waived_reason' => 'Urgência médica justificada'])
            ->assertRedirect();

        $falta->refresh();
        $this->assertNotNull($falta->incident_waived_at);
        $this->assertSame('Urgência médica justificada', $falta->incident_waived_reason);
        $this->assertSame($admin->id, (int) $falta->incident_waived_by_user_id);
        $this->assertSame(0, $this->rules->countIncidents($this->client));
        $this->assertSame(DepositRequirementService::LEVEL_NONE, $this->booking($this->client)['level']);

        $this->actingAs($admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->delete(route('relatorios.marcacoes.incident-waiver.destroy', $falta))
            ->assertRedirect();
        $this->assertNull($falta->fresh()->incident_waived_at);
        $this->assertSame(1, $this->rules->countIncidents($this->client));
    }

    public function test_definicoes_guardam_quem_paga(): void
    {
        $policy = DepositPolicy::normalize([
            'agenda_enabled' => true,
            'booking_enabled' => true,
            'tiers' => [['up_to' => null, 'mode' => 'percent', 'value' => 20]],
            'who_pays' => 'rules',
            'rules_deposit_after' => '2',
            'rules_full_after' => '4',
            'rules_window_months' => '6',
        ]);
        $this->assertSame('rules', $policy['who_pays']);
        $this->assertSame(2, $policy['rules_deposit_after']);
        $this->assertSame(4, $policy['rules_full_after']);
        $this->assertSame(6, $policy['rules_window_months']);

        // Políticas antigas (sem campo) continuam a cobrar a todas.
        $legacy = DepositPolicy::normalize(['agenda_enabled' => true, 'booking_enabled' => true, 'tiers' => []]);
        $this->assertSame(DepositPolicy::WHO_ALL, $legacy['who_pays']);
        $this->assertSame(1, $legacy['rules_deposit_after']);
        $this->assertSame(2, $legacy['rules_full_after']);
        $this->assertSame(12, $legacy['rules_window_months']);
        $this->assertNull($legacy['rules_count_from']);
        $this->assertNull(DepositPolicy::normalize(['rules_count_from' => '2026-02-30'])['rules_count_from']);
    }

    public function test_faltas_antes_da_data_de_inicio_nao_contam(): void
    {
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-10-15 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_CANCELADO, '2026-11-15 10:00:00', null, ['avisou_dentro_prazo' => false]);
        $policy = DepositPolicy::forStore($this->store->id);

        DepositPolicy::setForStore(array_merge($policy, ['rules_count_from' => '2026-12-01']), $this->store->id);
        $r = $this->booking($this->client);
        $this->assertSame(0, $r['incidents']);
        $this->assertSame(DepositRequirementService::LEVEL_NONE, $r['level']);

        // Só a falta depois da data conta → pré-pagamento, não pagamento total.
        DepositPolicy::setForStore(array_merge($policy, ['rules_count_from' => '2026-11-01']), $this->store->id);
        $r = $this->booking($this->client);
        $this->assertSame(1, $r['incidents']);
        $this->assertSame(DepositRequirementService::LEVEL_DEPOSIT, $r['level']);

        // A data é a meia-noite da loja (Lisboa no inverno = UTC).
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2026-12-01 00:30:00');
        DepositPolicy::setForStore(array_merge($policy, ['rules_count_from' => '2026-12-01']), $this->store->id);
        $this->assertSame(1, $this->booking($this->client)['incidents']);
    }

    public function test_data_antiga_nao_alarga_o_periodo(): void
    {
        $this->marcacao(CalendarEvent::STATUS_COMPLETO, '2026-09-01 10:00:00');
        $this->marcacao(CalendarEvent::STATUS_FALTOU, '2025-06-01 10:00:00');

        $this->assertSame(0, $this->booking($this->client)['incidents']);
    }

    public function test_ligar_por_regras_preenche_a_data_com_hoje(): void
    {
        $policy = DepositPolicy::forStore($this->otherStore->id);
        DepositPolicy::setForStore(array_merge($policy, ['who_pays' => DepositPolicy::WHO_ALL]), $this->otherStore->id);
        $this->assertNull(DepositPolicy::forStore($this->otherStore->id)['rules_count_from']);

        DepositPolicy::setForStore(array_merge($policy, ['who_pays' => DepositPolicy::WHO_RULES, 'rules_count_from' => null]), $this->otherStore->id);
        $this->assertSame('2026-12-07', DepositPolicy::forStore($this->otherStore->id)['rules_count_from']);

        // Já em «por regras»: apagar a data é respeitado (conta todo o período).
        DepositPolicy::setForStore(array_merge($policy, ['who_pays' => DepositPolicy::WHO_RULES, 'rules_count_from' => '']), $this->otherStore->id);
        $this->assertNull(DepositPolicy::forStore($this->otherStore->id)['rules_count_from']);
    }

    public function test_politica_antiga_por_regras_sem_data_recebe_hoje_ao_gravar(): void
    {
        CrmSetting::setString(CrmSetting::KEY_BOOKING_DEPOSIT_POLICY, json_encode([
            'agenda_enabled' => true,
            'booking_enabled' => true,
            'tiers' => [['up_to' => null, 'mode' => 'percent', 'value' => 20]],
            'who_pays' => 'rules',
        ]), $this->otherStore->id);
        $this->assertNull(DepositPolicy::forStore($this->otherStore->id)['rules_count_from']);

        DepositPolicy::setForStore(DepositPolicy::forStore($this->otherStore->id), $this->otherStore->id);
        $this->assertSame('2026-12-07', DepositPolicy::forStore($this->otherStore->id)['rules_count_from']);
    }
}
