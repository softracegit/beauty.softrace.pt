<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarcacoesDashboardTest extends TestCase
{
    use RefreshDatabase;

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

    /** @return array{store: Store, admin: User, antiga: User, client: Client} */
    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org Dash', 'slug' => 'org-dash', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Dash', 'slug' => 'loja-dash']);
        $admin = User::query()->create([
            'name' => 'Ana Admin', 'email' => 'admin-dash@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $store->id, 'name' => 'Ana Admin', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$store->id]);

        $antiga = User::query()->create([
            'name' => 'Bia Antiga', 'email' => 'bia-dash@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_PRESTADOR, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $antiga->id, 'store_id' => $store->id, 'name' => 'Bia Antiga', 'status' => Agent::STATUS_INACTIVE]);

        $client = Client::query()->create([
            'store_id' => $store->id, 'name' => 'Cliente Dash', 'phone' => '+351912000111', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);

        return compact('store', 'admin', 'antiga', 'client');
    }

    private function marcacao(array $fx, string $when, ?string $source, string $status, ?User $user = null, array $extra = []): CalendarEvent
    {
        $start = Carbon::parse($when, 'Europe/Lisbon')->utc();

        return CalendarEvent::query()->create(array_merge([
            'store_id' => $fx['store']->id, 'client_id' => $fx['client']->id, 'user_id' => ($user ?? $fx['admin'])->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => $source,
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addMinutes(60),
        ], $extra));
    }

    private function seedData(array $fx): void
    {
        $this->marcacao($fx, '2026-11-05 10:00', 'agenda', CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, '2026-11-05 11:00', 'agenda', CalendarEvent::STATUS_CONFIRMADO);
        $comReserva = $this->marcacao($fx, '2026-11-05 12:00', null, CalendarEvent::STATUS_TERMINADO);
        Booking::query()->create([
            'store_id' => $fx['store']->id, 'public_id' => (string) Str::ulid(), 'calendar_event_id' => $comReserva->id,
            'client_id' => $fx['client']->id, 'total_price' => 20, 'paid_amount' => 0, 'remaining_amount' => 20,
            'deposit_percent_used' => 0, 'payment_status' => Booking::PAYMENT_PAID, 'request_payload' => [],
        ]);
        $this->marcacao($fx, '2026-11-06 10:00', 'online', CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, '2026-11-07 10:00', 'agenda', CalendarEvent::STATUS_FALTOU);
        $this->marcacao($fx, '2026-11-08 10:00', 'online', CalendarEvent::STATUS_CANCELADO, null, [
            'cancellation_evaluated_at' => Carbon::parse('2026-11-08 08:00', 'Europe/Lisbon')->utc(),
            'avisou_dentro_prazo' => false,
            'cancelled_by' => CalendarEvent::CANCELLED_BY_CLIENT,
        ]);
        $this->marcacao($fx, '2026-11-09 10:00', 'agenda', CalendarEvent::STATUS_ANULADO); // não conta
        $this->marcacao($fx, '2026-11-11 10:00', 'online', CalendarEvent::STATUS_AGENDADO); // futura, por confirmar
        $this->marcacao($fx, '2026-11-04 10:00', 'agenda', CalendarEvent::STATUS_COMPLETO, $fx['antiga']); // técnica inativa
        $this->marcacao($fx, '2026-10-15 10:00', 'agenda', CalendarEvent::STATUS_COMPLETO); // mês anterior
        $this->marcacao($fx, '2026-10-16 10:00', 'agenda', CalendarEvent::STATUS_COMPLETO);
    }

    private function dashboard(array $fx, array $query = [])
    {
        return $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.marcacoes', $query))
            ->assertOk();
    }

    public function test_mes_mostra_indicadores_sem_valores_em_euros(): void
    {
        $fx = $this->fixture();
        $this->seedData($fx);

        $response = $this->dashboard($fx)
            ->assertSee('Agenda vs Booking')
            ->assertSee('Quando há mais marcações');
        $dash = $response->viewData('dash');
        $this->assertSame('Novembro 2026', $response->viewData('period')['label']);

        // Sem valores em euros no conteúdo da página (o cabeçalho do CRM pode ter a caixa).
        $html = (string) $response->getContent();
        $main = substr($html, (int) strpos($html, '<main class="main">'));
        $this->assertStringNotContainsString('€', substr($main, 0, (int) strpos($main, '</main>')));

        $this->assertSame(7, $dash['kpis']['total']);
        $this->assertSame(5, $dash['kpis']['realizadas']);
        $this->assertSame(1, $dash['kpis']['futuras']);
        $this->assertSame(1, $dash['kpis']['faltas']);
        $this->assertSame(16.7, $dash['kpis']['pct_faltas']);   // 1 de 6 já passadas
        $this->assertSame(1, $dash['kpis']['canceladas']);
        $this->assertSame(12.5, $dash['kpis']['pct_canceladas']); // 1 de 8
        // Mês a decorrer: compara só até ao mesmo dia de outubro (lá ainda não havia nenhuma → sem %).
        $this->assertSame('o mês anterior (até ao mesmo ponto)', $dash['comparacao']);
        $this->assertNull($dash['variacao']['total']);

        // Booking: online gravado (2) + reserva sem origem (1) → 3 de 7.
        $this->assertSame(['agenda' => 4, 'booking' => 3, 'total' => 7, 'pct_agenda' => 57, 'pct_booking' => 43], $dash['canal']);
        // Confirmação: sem faltas nem canceladas → 5 de 6 confirmadas.
        $this->assertSame(5, $dash['confirmacao']['confirmadas']);
        $this->assertSame(1, $dash['confirmacao']['nao_confirmadas']);

        // Série por dia: 30 dias, com os totais certos.
        $this->assertSame('dia', $dash['series']['grouping']);
        $this->assertCount(30, $dash['series']['categories']);
        $this->assertSame(7, array_sum($dash['series']['data']['total']));
        $this->assertSame(1, array_sum($dash['series']['data']['canceladas']));
        $this->assertSame(2, array_sum($dash['series']['prev']['total']));

        // Equipa: a técnica inativa não aparece na lista principal.
        $this->assertSame(['Ana Admin'], array_column($dash['equipa']['ativas'], 'nome'));
        $this->assertSame(['Bia Antiga'], array_column($dash['equipa']['inativas'], 'nome'));
        $this->assertSame(6, $dash['equipa']['ativas'][0]['total']);

        // Cancelamentos e faltas.
        $this->assertSame(2.0, $dash['cancelamentos']['antecedencia_media_horas']);
        $this->assertSame(1, $dash['cancelamentos']['em_cima_da_hora']);
        $this->assertSame(0, $dash['cancelamentos']['pct_dentro_prazo']);
        $this->assertSame('Cliente Dash', $dash['faltas_clientes'][0]['nome']);

        // Por confirmar nas próximas 48 h.
        $this->assertCount(1, $dash['por_confirmar']);

        // Mapa de calor por dia da semana e hora.
        $this->assertSame(3, array_sum($dash['heatmap']['values'][3])); // quinta-feira (5/11): 10h, 11h e 12h
    }

    public function test_intervalo_e_agrupamento(): void
    {
        $fx = $this->fixture();
        $this->seedData($fx);

        $dash = $this->dashboard($fx, ['periodo' => 'intervalo', 'desde' => '2026-11-05', 'ate' => '2026-11-06'])->viewData('dash');
        $this->assertSame(4, $dash['kpis']['total']);

        // Período fechado (17/10–6/11) vs os 21 dias anteriores (26/9–16/10, com as 2 de outubro): 5 vs 2.
        $dash = $this->dashboard($fx, ['periodo' => 'intervalo', 'desde' => '2026-10-17', 'ate' => '2026-11-06'])->viewData('dash');
        $this->assertSame('o período anterior', $dash['comparacao']);
        $this->assertSame(5, $dash['kpis']['total']);
        $this->assertSame(150.0, $dash['variacao']['total']);

        // Amanhã ainda não começou: sem comparação.
        $this->assertNull($this->dashboard($fx, ['periodo' => 'amanha'])->viewData('dash')['comparacao']);

        // Datas trocadas são corrigidas.
        $dash = $this->dashboard($fx, ['periodo' => 'intervalo', 'desde' => '2026-11-06', 'ate' => '2026-11-05'])->viewData('dash');
        $this->assertSame(4, $dash['kpis']['total']);

        // Ano: agrupado por mês automaticamente; pode pedir por semana.
        $response = $this->dashboard($fx, ['periodo' => 'ano']);
        $this->assertSame('mes', $response->viewData('grouping'));
        $this->assertCount(12, $response->viewData('dash')['series']['categories']);
        $this->assertSame(9, $response->viewData('dash')['kpis']['total']);
        $this->assertSame('semana', $this->dashboard($fx, ['periodo' => 'ano', 'agrupar' => 'semana'])->viewData('grouping'));
        // Por dia num ano inteiro não fica legível: passa a semana.
        $this->assertSame('semana', $this->dashboard($fx, ['periodo' => 'ano', 'agrupar' => 'dia'])->viewData('grouping'));
    }

    public function test_ocupacao_usa_o_mesmo_filtro_de_periodo(): void
    {
        $fx = $this->fixture();

        $res = $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.ocupacao', ['periodo' => 'intervalo', 'desde' => '2026-10-01', 'ate' => '2026-10-31']));

        $res->assertOk();
        $res->assertViewHas('period', fn ($p) => $p['key'] === 'intervalo'
            && $p['start']->toDateString() === '2026-10-01'
            && $p['end']->toDateString() === '2026-10-31');
        $res->assertSee('dm-filterbar', false);
        $res->assertDontSee('name="month"', false);

        $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.ocupacao', ['periodo' => 'semana']))
            ->assertOk()
            ->assertViewHas('period', fn ($p) => $p['key'] === 'semana');
    }

    public function test_clientes_e_equipa_usam_o_mesmo_filtro_de_periodo(): void
    {
        $fx = $this->fixture();
        // Cliente com visita antiga (recorrente) e outra no período.
        $this->marcacao($fx, '2026-09-15 10:00:00', 'agenda', CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, '2026-11-05 10:00:00', 'agenda', CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, '2026-11-06 10:00:00', 'agenda', CalendarEvent::STATUS_CANCELADO);

        $res = $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.clientes', ['periodo' => 'mes']))
            ->assertOk()
            ->assertSee('dm-filterbar', false);
        $cli = $res->viewData('cli');
        $this->assertSame(1, $cli['kpis']['atendidos']);
        $this->assertSame(0, $cli['kpis']['novos']);
        $this->assertSame(100, $cli['kpis']['pct_recorrentes']);
        $this->assertEquals(51, $cli['kpis']['intervalo_medio']);

        // Setembro: o mesmo cliente é novo.
        $sep = $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.clientes', ['periodo' => 'intervalo', 'desde' => '2026-09-01', 'ate' => '2026-09-30']))
            ->assertOk()
            ->viewData('cli');
        $this->assertSame(1, $sep['kpis']['novos']);

        $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.equipa', ['periodo' => 'semana']))
            ->assertOk()
            ->assertSee('dm-filterbar', false)
            ->assertViewHas('period', fn ($p) => $p['key'] === 'semana')
            ->assertViewHas('totais');
    }

    public function test_periodo_por_omissao_e_mes_e_cada_dashboard_guarda_o_seu(): void
    {
        $fx = $this->fixture();
        $as = fn () => $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id]);

        $as()->get(route('dashboard.equipa'))->assertOk()
            ->assertViewHas('period', fn ($p) => $p['key'] === 'mes')
            ->assertDontSee('Ver equipa');

        // Cada dashboard guarda o seu período.
        $as()->get(route('dashboard.clientes', ['periodo' => 'semana']))->assertOk();
        $as()->get(route('dashboard.clientes'))->assertViewHas('period', fn ($p) => $p['key'] === 'semana');
        $as()->get(route('dashboard.equipa'))->assertViewHas('period', fn ($p) => $p['key'] === 'mes');

        $as()->get(route('dashboard.marcacoes', ['periodo' => 'intervalo', 'desde' => '2026-10-01', 'ate' => '2026-10-15']))->assertOk();
        $as()->get(route('dashboard.marcacoes'))->assertViewHas('period', fn ($p) => $p['key'] === 'intervalo'
            && $p['start']->toDateString() === '2026-10-01' && $p['end']->toDateString() === '2026-10-15');
        $as()->get(route('dashboard.financeiro'))->assertViewHas('period', fn ($p) => $p['key'] === 'mes');
    }

    public function test_resumo_tabs_com_ontem_e_intervalo_guardado(): void
    {
        $fx = $this->fixture();
        $this->marcacao($fx, '2026-10-05 10:00:00', 'agenda', CalendarEvent::STATUS_COMPLETO);
        $as = fn () => $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id]);

        $res = $as()->get(route('dashboard'))->assertOk()
            ->assertSee('Resumo')
            ->assertDontSee('Visão geral do seu negócio')
            ->assertSee('data-dm-tab="ontem"', false)
            ->assertViewHas('activePeriod', 'hoje');
        $this->assertArrayHasKey('ontem', $res->viewData('kpiPorPeriodo'));
        // O "Ano" só é calculado quando é escolhido.
        $this->assertArrayNotHasKey('ano', $res->viewData('kpiPorPeriodo'));
        $this->assertArrayHasKey('ano', $as()->get(route('dashboard', ['periodo' => 'ano']))->viewData('kpiPorPeriodo'));

        // O Resumo abre sempre em "Hoje": a tab escolhida antes não fica guardada (dez. 2026).
        $as()->postJson(route('dashboard.resumo.periodo'), ['periodo' => 'ontem'])->assertNoContent();
        $as()->get(route('dashboard'))->assertViewHas('activePeriod', 'hoje');

        // Intervalo personalizado: calculado no servidor.
        $res = $as()->get(route('dashboard', ['periodo' => 'intervalo', 'desde' => '2026-10-01', 'ate' => '2026-10-31']))
            ->assertOk()->assertViewHas('activePeriod', 'intervalo');
        $this->assertSame(1, $res->viewData('opsPorPeriodo')['intervalo']['total']);
    }
}
