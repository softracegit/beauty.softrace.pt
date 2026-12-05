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
}
