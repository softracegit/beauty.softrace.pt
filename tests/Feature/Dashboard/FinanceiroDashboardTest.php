<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\AgentCommissionPeriod;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Category;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FinanceiroDashboardTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $name, string $role, Organization $org, Store $store, string $agentStatus = Agent::STATUS_ACTIVE): User
    {
        $user = User::query()->create([
            'name' => $name, 'email' => str()->slug($name).'@fin.test', 'password' => Hash::make('password'),
            'role' => $role, 'organization_id' => $org->id,
        ]);
        $user->stores()->sync([$store->id]);
        $agent = Agent::query()->create([
            'user_id' => $user->id, 'store_id' => $store->id, 'name' => $name, 'status' => $agentStatus,
            'commission_rate' => 40, 'commission_unit' => Agent::COMMISSION_UNIT_PERCENT, 'commission_effective_from' => '2026-01-01',
        ]);
        AgentCommissionPeriod::query()->create([
            'agent_id' => $agent->id, 'rate' => 40, 'unit' => Agent::COMMISSION_UNIT_PERCENT, 'effective_from' => '2026-01-01',
        ]);

        return $user;
    }

    private function marcacao(array $fx, User $tech, string $when, string $status, ?string $payment): void
    {
        $start = Carbon::parse($when, 'Europe/Lisbon')->utc();
        $event = CalendarEvent::query()->create([
            'store_id' => $fx['store']->id, 'client_id' => $fx['client']->id, 'user_id' => $tech->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => 'agenda',
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        $esi = CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $fx['service']->id, 'duration' => 60, 'price' => 30, 'sort_order' => 0,
        ]);
        if ($payment === null) {
            return;
        }
        $sale = Sale::query()->create([
            'store_id' => $fx['store']->id, 'calendar_event_id' => $event->id, 'client_id' => $fx['client']->id,
            'numero_fatura' => 'FR F/'.(++$this->seq), 'data_emissao' => $start->copy()->startOfDay(),
            'total' => 30, 'valor_pago' => 30, 'payment_method' => $payment,
            'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO, 'status' => Sale::STATUS_PAGO, 'invoice_status' => Sale::INVOICE_STATUS_FATURADO,
        ]);
        SaleItem::query()->create([
            'sale_id' => $sale->id, 'tipo' => SaleItem::TIPO_SERVICO, 'calendar_event_service_id' => $esi->id,
            'service_id' => $fx['service']->id, 'descricao' => 'Verniz Gel', 'quantidade' => 1,
            'preco_unitario' => 30, 'subtotal' => 30, 'sort_order' => 0,
        ]);
    }

    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org Fin', 'slug' => 'org-fin', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Fin', 'slug' => 'loja-fin']);
        $category = Category::query()->create(['store_id' => $store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $service = Service::query()->create([
            'store_id' => $store->id, 'category_id' => $category->id, 'name' => 'Verniz Gel',
            'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $admin = $this->user('Admin Fin', User::ROLE_ADMIN, $org, $store);
        $ana = $this->user('Ana Ativa', User::ROLE_PRESTADOR, $org, $store);
        $bia = $this->user('Bia Antiga', User::ROLE_PRESTADOR, $org, $store, Agent::STATUS_INACTIVE);
        $client = Client::query()->create(['store_id' => $store->id, 'name' => 'Cliente Fin', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);
        $fx = compact('org', 'store', 'service', 'admin', 'ana', 'bia', 'client');

        $this->marcacao($fx, $ana, '2026-11-05 10:00', CalendarEvent::STATUS_COMPLETO, Sale::PAYMENT_MBWAY);
        $this->marcacao($fx, $ana, '2026-11-06 10:00', CalendarEvent::STATUS_COMPLETO, Sale::PAYMENT_DINHEIRO);
        $this->marcacao($fx, $bia, '2026-11-07 10:00', CalendarEvent::STATUS_COMPLETO, Sale::PAYMENT_MBWAY);
        $this->marcacao($fx, $ana, '2026-11-08 10:00', CalendarEvent::STATUS_CONFIRMADO, null);  // feita, por pagar
        $this->marcacao($fx, $ana, '2026-11-09 10:00', CalendarEvent::STATUS_CANCELADO, null);   // não conta
        $this->marcacao($fx, $ana, '2026-11-12 10:00', CalendarEvent::STATUS_AGENDADO, null);    // futura
        $this->marcacao($fx, $ana, '2026-10-15 10:00', CalendarEvent::STATUS_COMPLETO, Sale::PAYMENT_CARTAO_TPA); // mês anterior

        return $fx;
    }

    private function dashboard(array $fx, string $route, array $query = [])
    {
        return $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route($route, $query))
            ->assertOk();
    }

    public function test_mes_mostra_faturado_previsto_metodos_e_pendentes(): void
    {
        $fx = $this->fixture();

        $response = $this->dashboard($fx, 'dashboard.financeiro')
            ->assertSee('Total previsto')
            ->assertSee('Métodos de pagamento')
            ->assertDontSee('Em breve');
        $fin = $response->viewData('fin');

        $this->assertSame(90.0, $fin['kpis']['faturado']);
        $this->assertSame(3, $fin['kpis']['num_faturas']);
        $this->assertSame(30.0, $fin['kpis']['ticket_medio']);
        $this->assertSame(150.0, $fin['kpis']['previsto']);      // 5 marcações ativas × 30 (sem a cancelada)
        $this->assertSame(60.0, $fin['kpis']['por_faturar']);    // a de 8/11 por pagar + a futura
        $this->assertNull($fin['variacao']);                      // até 10/10 não havia nada em outubro
        $this->assertSame('o mês anterior (até ao mesmo ponto)', $fin['comparacao']);

        // Sempre visível: hoje, esta semana e este mês.
        $this->assertSame(0.0, $fin['resumo']['hoje']['faturado']);
        $this->assertSame(30.0, $fin['resumo']['semana']['previsto']);  // só a de 12/11
        $this->assertSame(90.0, $fin['resumo']['mes']['faturado']);

        // Gráfico por dia: 30 dias; faturado de novembro e outubro como período anterior.
        $this->assertCount(30, $fin['series']['categories']);
        $this->assertSame(90.0, array_sum($fin['series']['faturado']));
        $this->assertSame(30.0, array_sum($fin['series']['anterior']));

        $this->assertSame(['mbway', 'dinheiro'], array_column($fin['metodos'], 'metodo'));
        $this->assertSame(60.0, $fin['metodos'][0]['valor']);
        $this->assertSame([['categoria' => 'Unhas', 'receita' => 90.0, 'pct' => 100.0]], $fin['categorias']);
        $this->assertSame(3, $fin['servicos'][0]['qtd']);
        $this->assertSame(90.0, $fin['clientes_top'][0]['valor']);

        $this->assertSame(['passadas_qtd' => 1, 'passadas_valor' => 30.0, 'sinais_qtd' => 0, 'sinais_valor' => 0.0], $fin['pendentes']);
    }

    public function test_equipa_carrega_a_parte_so_com_ativas(): void
    {
        $fx = $this->fixture();

        $team = $this->dashboard($fx, 'dashboard.financeiro.equipa')
            ->assertSee('Ana Ativa')
            ->assertSee('Mostrar membros inativos (1)')
            ->viewData('team');

        $this->assertSame(['Ana Ativa'], array_column($team['ativas'], 'nome'));
        $this->assertSame(60.0, $team['ativas'][0]['receita']);
        $this->assertGreaterThan(0, $team['ativas'][0]['comissao']);
        $this->assertSame(['Bia Antiga'], array_column($team['inativas'], 'nome'));
        $this->assertGreaterThan(0, $team['comissoes']);
    }

    public function test_ano_e_intervalo(): void
    {
        $fx = $this->fixture();

        $fin = $this->dashboard($fx, 'dashboard.financeiro', ['periodo' => 'ano'])->viewData('fin');
        $this->assertSame(120.0, $fin['kpis']['faturado']);
        $this->assertCount(12, $fin['series']['categories']);

        // Intervalo fechado (1–31 out) vs os 31 dias anteriores (sem vendas): sem %.
        $fin = $this->dashboard($fx, 'dashboard.financeiro', ['periodo' => 'intervalo', 'desde' => '2026-10-01', 'ate' => '2026-10-31'])->viewData('fin');
        $this->assertSame(30.0, $fin['kpis']['faturado']);
        $this->assertSame('o período anterior', $fin['comparacao']);

        // Intervalo que apanha outubro e novembro: as 4 vendas.
        $fin = $this->dashboard($fx, 'dashboard.financeiro', ['periodo' => 'intervalo', 'desde' => '2026-10-08', 'ate' => '2026-11-07'])->viewData('fin');
        $this->assertSame(120.0, $fin['kpis']['faturado']);
    }

    /** Pré-pagamento de 6 € no booking para a marcação futura de 12/11. */
    private function prePagamentoNaFutura(array $fx): CalendarEvent
    {
        $event = CalendarEvent::query()->where('status', CalendarEvent::STATUS_AGENDADO)->firstOrFail();
        \App\Models\Booking::query()->create([
            'store_id' => $fx['store']->id, 'public_id' => (string) \Illuminate\Support\Str::ulid(), 'total_price' => 30, 'paid_amount' => 6,
            'remaining_amount' => 24, 'deposit_percent_used' => 20, 'payment_status' => \App\Models\Booking::PAYMENT_PAID,
            'calendar_event_id' => $event->id, 'client_id' => $fx['client']->id, 'request_payload' => [],
        ]);
        $sale = Sale::query()->create([
            'store_id' => $fx['store']->id, 'calendar_event_id' => $event->id, 'client_id' => $fx['client']->id,
            'numero_fatura' => 'FR PRE/1', 'data_emissao' => '2026-11-09', 'total' => 6, 'valor_pago' => 6,
            'payment_method' => Sale::PAYMENT_MBWAY, 'scope' => Sale::SCOPE_BOOKING_RESERVA, 'status' => Sale::STATUS_PAGO,
            'invoice_status' => Sale::INVOICE_STATUS_FATURADO,
        ]);
        // Como no booking: uma linha de serviço com o valor do pré-pagamento.
        SaleItem::query()->create([
            'sale_id' => $sale->id, 'tipo' => SaleItem::TIPO_SERVICO,
            'calendar_event_service_id' => CalendarEventService::query()->where('calendar_event_id', $event->id)->value('id'),
            'service_id' => $fx['service']->id, 'descricao' => 'Pré-pagamento', 'quantidade' => 1,
            'preco_unitario' => 6, 'subtotal' => 6, 'sort_order' => 0,
        ]);

        return $event;
    }

    public function test_pre_pagamentos_contam_no_faturado_e_no_grafico(): void
    {
        $fx = $this->fixture();
        $this->prePagamentoNaFutura($fx);

        $response = $this->dashboard($fx, 'dashboard.financeiro')
            ->assertSee('inclui 6 € de pré-pagamentos')
            ->assertDontSee('Sinais já recebidos');
        $fin = $response->viewData('fin');

        $this->assertSame(96.0, $fin['kpis']['faturado']);        // 90 das concluídas + 6 de pré-pagamento
        $this->assertSame(6.0, $fin['kpis']['pre_pagamento']);
        $this->assertSame(54.0, $fin['kpis']['por_faturar']);     // 30 da de 8/11 + 24 da futura
        $this->assertSame(150.0, $fin['kpis']['previsto']);       // faturado + por faturar = previsto
        $this->assertSame(30.0, $fin['kpis']['ticket_medio']);    // só as concluídas
        $this->assertSame(96.0, $fin['resumo']['mes']['faturado']);
        $this->assertSame(6.0, $fin['resumo']['semana']['faturado']);

        // Barra de 12/11: verde 0, azul 6, amarelo 24.
        $i = array_search('12', array_map(fn ($c) => (string) (int) $c, $fin['series']['categories']), true);
        $this->assertSame(90.0, array_sum($fin['series']['faturado']));
        $this->assertSame(6.0, array_sum($fin['series']['pre_pagamento']));
        $this->assertSame(6.0, $fin['series']['pre_pagamento'][$i]);
        $this->assertSame(24.0, $fin['series']['por_faturar'][$i]);
    }

    public function test_resumo_recebido_inclui_pre_pagamentos(): void
    {
        $fx = $this->fixture();
        $this->prePagamentoNaFutura($fx);

        $kpi = $this->dashboard($fx, 'dashboard', ['periodo' => 'semana'])
            ->assertSee('Recebido')
            ->assertSee('Por receber')
            ->assertSee('Pré-pagamentos <strong>6 €</strong>', false)
            ->viewData('kpiPorPeriodo');

        $semana = $kpi['semana'];
        $this->assertSame(30.0, $semana['vendas_previsto']);      // só a de 12/11
        $this->assertSame(6.0, $semana['vendas_feitas']);         // recebido = pré-pagamento
        $this->assertSame(6.0, $semana['vendas_pre_pagamento']);
        $this->assertSame(24.0, $semana['vendas_por_fazer']);     // previsto = recebido + por receber
    }

    public function test_relatorio_de_vendas_mostra_pre_pagamentos_e_marcacoes_canceladas(): void
    {
        $fx = $this->fixture();
        $event = $this->prePagamentoNaFutura($fx);

        $url = route('relatorios.vendas', ['vendas_desde' => '2026-11-01', 'vendas_ate' => '2026-11-30']);
        $this->dashboard($fx, 'relatorios.vendas', ['vendas_desde' => '2026-11-01', 'vendas_ate' => '2026-11-30'])
            ->assertSee('FR PRE/1')
            ->assertSee('Pré-pagamento · marcação futura');

        // A cliente cancela com aviso e o valor passa a créditos: a fatura continua no relatório.
        $event->update(['status' => CalendarEvent::STATUS_CANCELADO, 'wallet_credit_amount_cents' => 600]);
        $this->dashboard($fx, 'relatorios.vendas', ['vendas_desde' => '2026-11-01', 'vendas_ate' => '2026-11-30'])
            ->assertSee('FR PRE/1')
            ->assertSee('Pré-pagamento · marcação cancelada, passou a créditos');
    }

    public function test_creditos_usados_no_booking_contam_como_recebido(): void
    {
        $fx = $this->fixture();
        // A de 8/11 (feita, por pagar): pré-pagamento de 6 € pago com 5 € em créditos + 1 € no Stripe, e o resto na caixa.
        $event = CalendarEvent::query()->where('status', CalendarEvent::STATUS_CONFIRMADO)->firstOrFail();
        \App\Models\Booking::query()->create([
            'store_id' => $fx['store']->id, 'public_id' => (string) \Illuminate\Support\Str::ulid(), 'total_price' => 30, 'paid_amount' => 6,
            'wallet_applied_cents' => 500, 'remaining_amount' => 24, 'deposit_percent_used' => 20,
            'payment_status' => \App\Models\Booking::PAYMENT_PAID, 'calendar_event_id' => $event->id,
            'client_id' => $fx['client']->id, 'request_payload' => [],
        ]);
        foreach ([[1, Sale::SCOPE_BOOKING_RESERVA, Sale::PAYMENT_MBWAY], [24, Sale::SCOPE_CAIXA_LIQUIDACAO, Sale::PAYMENT_DINHEIRO]] as $i => [$v, $scope, $method]) {
            Sale::query()->create([
                'store_id' => $fx['store']->id, 'calendar_event_id' => $event->id, 'client_id' => $fx['client']->id,
                'numero_fatura' => 'FR CR/'.$i, 'data_emissao' => '2026-11-08', 'total' => $v, 'valor_pago' => $v,
                'payment_method' => $method, 'scope' => $scope, 'status' => Sale::STATUS_PAGO,
                'invoice_status' => Sale::INVOICE_STATUS_FATURADO,
            ]);
        }
        $event->update(['status' => CalendarEvent::STATUS_COMPLETO]);

        $fin = $this->dashboard($fx, 'dashboard.financeiro')->viewData('fin');

        $this->assertSame(120.0, $fin['kpis']['faturado']);      // 90 + 1 + 24 + 5 em créditos
        $this->assertSame(30.0, $fin['kpis']['por_faturar']);    // só a futura
        $this->assertSame(150.0, $fin['kpis']['previsto']);      // faturado + por faturar = previsto
        $this->assertSame(5, $fin['kpis']['num_faturas']);       // os créditos não são uma fatura
        $this->assertContains('creditos_carteira', array_column($fin['metodos'], 'metodo'));
    }

    public function test_vendas_mostram_a_parte_paga_com_creditos(): void
    {
        $fx = $this->fixture();
        $this->marcacao($fx, $fx['ana'], '2026-11-03 10:00', CalendarEvent::STATUS_COMPLETO, Sale::PAYMENT_CREDITOS_CARTEIRA);

        $this->dashboard($fx, 'relatorios.vendas', ['vendas_desde' => '2026-11-01', 'vendas_ate' => '2026-11-30'])
            ->assertSee('inclui 30,00€ pagos com créditos');
    }
}
