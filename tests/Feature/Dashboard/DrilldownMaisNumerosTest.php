<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Category;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Mais números clicáveis (dez. 2026): cada lista do offcanvas tem de ter o mesmo total que o número que a abre.
 * Financeiro (por receber), Equipa (retorno, rebooking), Clientes (atendidos/novos/recorrentes),
 * Resumo (clientes atendidos, dados em falta), Marcações (tabela Equipa, serviços, confirmação, canal).
 */
class DrilldownMaisNumerosTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 09:00:00', 'UTC'));
        config(['year-recap.canais_desde' => '2026-08-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org MN', 'slug' => 'org-mn', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja MN', 'slug' => 'loja-mn']);
        $category = Category::query()->create(['store_id' => $store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $service = Service::query()->create([
            'store_id' => $store->id, 'category_id' => $category->id, 'name' => 'Verniz Gel',
            'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $admin = $this->user($org, $store, 'Ana Admin', 'admin-mn@test.test', User::ROLE_ADMIN);
        $t1 = $this->user($org, $store, 'Inês Técnica', 'ines-mn@test.test', User::ROLE_PRESTADOR);
        $t2 = $this->user($org, $store, 'Joana Técnica', 'joana-mn@test.test', User::ROLE_PRESTADOR);

        $fx = compact('org', 'store', 'service', 'admin', 't1', 't2');
        $a = $this->client($fx, 'Alice', '912000001', 'alice@x.pt', '1990-03-01');
        $b = $this->client($fx, 'Beatriz', '912000002', null, null);
        $c = $this->client($fx, 'Carla', null, 'carla@x.pt', null);
        $d = $this->client($fx, 'Diana', '912000004', null, null);

        $e1 = $this->marcacao($fx, $a, $t1, '2026-11-02 10:00', CalendarEvent::STATUS_COMPLETO);
        $this->sale($fx, $e1);
        $this->marcacao($fx, $a, $t1, '2026-11-05 10:00', CalendarEvent::STATUS_CONFIRMADO);                 // por receber
        $this->marcacao($fx, $b, $t2, '2026-11-03 10:00', CalendarEvent::STATUS_AGENDADO);                   // por receber, não confirmada
        $e4 = $this->marcacao($fx, $b, $t2, '2026-11-06 10:00', CalendarEvent::STATUS_COMPLETO, 'online');
        $this->sale($fx, $e4);
        $this->marcacao($fx, $c, $t1, '2026-11-07 10:00', CalendarEvent::STATUS_FALTOU);
        $this->marcacao($fx, $c, $t2, '2026-11-08 10:00', CalendarEvent::STATUS_CANCELADO);
        $e7 = $this->marcacao($fx, $a, $t2, '2026-11-12 10:00', CalendarEvent::STATUS_AGENDADO, null, '2026-11-05 11:00'); // marcada ao sair → rebooking
        Booking::query()->create([
            'store_id' => $store->id, 'public_id' => (string) Str::ulid(), 'calendar_event_id' => $e7->id, 'client_id' => $a->id,
            'total_price' => 30, 'paid_amount' => 0, 'remaining_amount' => 30, 'deposit_percent_used' => 0,
            'payment_status' => Booking::PAYMENT_PAID, 'request_payload' => [],
        ]);
        $e8 = $this->marcacao($fx, $b, $t1, '2026-10-20 10:00', CalendarEvent::STATUS_COMPLETO);             // B já vinha antes
        $this->sale($fx, $e8);
        $this->marcacao($fx, $c, $t2, '2026-11-09 10:00', CalendarEvent::STATUS_ANULADO);
        $e10 = $this->marcacao($fx, $d, $t2, '2026-11-04 10:00', CalendarEvent::STATUS_COMPLETO);            // nova, a aguardar
        $this->sale($fx, $e10);

        return $fx;
    }

    private function user(Organization $org, Store $store, string $name, string $email, string $role): User
    {
        $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => Hash::make('password'), 'role' => $role, 'organization_id' => $org->id]);
        Agent::query()->create(['user_id' => $user->id, 'store_id' => $store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE]);
        $user->stores()->sync([$store->id]);

        return $user;
    }

    private function client(array $fx, string $name, ?string $phone, ?string $email, ?string $birth): Client
    {
        return Client::query()->create([
            'store_id' => $fx['store']->id, 'organization_id' => $fx['org']->id, 'name' => $name,
            'phone' => $phone, 'email' => $email, 'birth_date' => $birth, 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    private function marcacao(array $fx, Client $client, User $user, string $when, string $status, ?string $source = 'agenda', ?string $createdAt = null): CalendarEvent
    {
        $start = Carbon::parse($when, 'Europe/Lisbon')->utc();
        $event = CalendarEvent::query()->create([
            'store_id' => $fx['store']->id, 'client_id' => $client->id, 'user_id' => $user->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => $source,
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $fx['service']->id, 'duration' => 60, 'price' => 30, 'sort_order' => 0,
        ]);
        DB::table('calendar_events')->where('id', $event->id)->update([
            'created_at' => Carbon::parse($createdAt ?? $when, 'Europe/Lisbon')->subDays($createdAt ? 0 : 7)->utc(),
        ]);

        return $event;
    }

    private function sale(array $fx, CalendarEvent $event): void
    {
        Sale::query()->create([
            'store_id' => $fx['store']->id, 'calendar_event_id' => $event->id, 'client_id' => $event->client_id,
            'numero_fatura' => 'FR MN/'.(++$this->seq), 'data_emissao' => $event->start_at->copy()->startOfDay(),
            'total' => 30, 'valor_pago' => 30, 'payment_method' => Sale::PAYMENT_MBWAY,
            'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO, 'status' => Sale::STATUS_PAGO, 'invoice_status' => Sale::INVOICE_STATUS_FATURADO,
        ]);
    }

    private function as(array $fx)
    {
        return $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id]);
    }

    private function lista(array $fx, string $metrica, array $extra = [])
    {
        return $this->as($fx)->get(route('dashboard.detalhe.marcacoes', array_merge([
            'metrica' => $metrica, 'desde' => '2026-11-01', 'ate' => '2026-11-30',
        ], $extra)), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
    }

    private function total(array $fx, string $metrica, array $extra = []): int
    {
        return $this->lista($fx, $metrica, $extra)->viewData('total');
    }

    /** Gráficos clicáveis: cada barra / fatia / ponto = a lista que abre. */
    public function test_graficos_clicaveis_batem_com_as_listas(): void
    {
        $fx = $this->fixture();
        $range = fn (array $r) => ['desde' => $r[0], 'ate' => $r[1]];

        // Marcações → evolução (por dia) e donut dos estados.
        $dash = $this->as($fx)->get(route('dashboard.marcacoes', ['periodo' => 'mes']))->assertOk()->viewData('dash');
        $series = $dash['series'];
        $this->assertCount(count($series['categories']), $series['ranges']);
        $map = ['total' => 'marcacoes', 'realizadas' => 'ativas', 'faltas' => 'faltas', 'canceladas' => 'canceladas', 'online' => 'canal_booking'];
        $vistos = 0;
        foreach ($series['ranges'] as $i => $r) {
            if ($series['data']['total'][$i] === 0 && $series['data']['canceladas'][$i] === 0 && $i > 0) {
                continue;
            }
            foreach ($map as $serie => $metrica) {
                $this->assertSame($series['data'][$serie][$i], $this->total($fx, $metrica, $range($r)), "$serie em {$r[0]}");
            }
            $vistos++;
        }
        $this->assertGreaterThan(5, $vistos);
        foreach ($dash['estados'] as $e) {
            $this->assertSame($e['total'], $this->total($fx, 'marcacoes_estado', ['estado' => $e['status']]), 'estado '.$e['status']);
        }

        // Ocupação → pico por hora e dias da semana.
        $oc = $this->as($fx)->get(route('dashboard.ocupacao', ['periodo' => 'mes']))->assertOk();
        foreach ($oc->viewData('porHora') as $h => $n) {
            if ($n > 0 || $h === 9) {
                $this->assertSame($n, $this->total($fx, 'ocupacao_hora', ['hora' => $h]), "hora $h");
            }
        }
        foreach ($oc->viewData('porDiaSemana') as $d => $dia) {
            $this->assertSame($dia['total'], $this->total($fx, 'ocupacao_dia', ['dia' => $d]), 'dia '.$dia['nome']);
        }

        // Clientes → evolução (atendidos / novos / registados) e o cartão Registados.
        $cli = $this->as($fx)->get(route('dashboard.clientes', ['periodo' => 'mes']))->assertOk()->viewData('cli');
        foreach ($cli['series']['ranges'] as $i => $r) {
            foreach (['atendidos' => 'clientes_atendidos', 'novos' => 'clientes_novos', 'registados' => 'clientes_registados'] as $serie => $metrica) {
                if ($cli['series'][$serie][$i] > 0 || $i === 0) {
                    $this->assertSame($cli['series'][$serie][$i], $this->total($fx, $metrica, $range($r)), "$serie em {$r[0]}");
                }
            }
        }
        $this->assertSame((int) $cli['kpis']['registados'], $this->total($fx, 'clientes_registados'));

        // Resumo → clientes atendidos por mês (outubro e novembro).
        $res = $this->as($fx)->get(route('dashboard'))->assertOk();
        $this->assertSame($res->viewData('atendidosAnoAtual')[10], $this->total($fx, 'resumo_atendidos'));
        $this->assertSame($res->viewData('atendidosAnoAtual')[9], $this->total($fx, 'resumo_atendidos', ['desde' => '2026-10-01', 'ate' => '2026-10-31']));
    }

    /** Gráficos de vendas: "Por faturar" = lista; "Faturado", métodos e vendas do Resumo = relatório de vendas com esse filtro. */
    public function test_graficos_de_vendas_batem_com_lista_e_relatorio(): void
    {
        $fx = $this->fixture();
        $vendas = fn (array $f) => round((float) app(\App\Services\VendasReportService::class)
            ->reportQuery($f + ['store_ids' => [$fx['store']->id]])->sum('total'), 2);

        $fin = $this->as($fx)->get(route('dashboard.financeiro', ['periodo' => 'mes']))->assertOk()->viewData('fin');
        $series = $fin['series'];
        $this->assertCount(count($series['categories']), $series['ranges']);
        $vistos = 0;
        foreach ($series['ranges'] as $i => $r) {
            if ($series['faturado'][$i] > 0) {
                $this->assertSame((float) $series['faturado'][$i], $vendas(['desde' => $r[0], 'ate' => $r[1]]), "faturado em {$r[0]}");
                $vistos++;
            }
            if ($series['por_faturar'][$i] > 0) {
                $rows = $this->lista($fx, 'por_faturar', ['desde' => $r[0], 'ate' => $r[1]])->viewData('rows');
                $this->assertSame((float) $series['por_faturar'][$i], round((float) collect($rows)->sum('amount_raw'), 2), "por faturar em {$r[0]}");
                $vistos++;
            }
        }
        $this->assertGreaterThan(3, $vistos);
        $this->assertGreaterThan(0, count($fin['metodos']));
        foreach ($fin['metodos'] as $m) {
            $this->assertSame((float) $m['valor'], $vendas(['desde' => '2026-11-01', 'ate' => '2026-11-30', 'metodo' => $m['metodo'] !== '' ? $m['metodo'] : \App\Services\VendasReportService::METODO_SEM]), 'método '.$m['metodo']);
        }
        $this->assertSame(0.0, $vendas(['desde' => '2026-11-01', 'ate' => '2026-11-30', 'metodo' => 'numerario_inexistente']));

        // Resumo → vendas por mês (outubro e novembro) e por dia.
        $res = $this->as($fx)->get(route('dashboard'))->assertOk();
        $this->assertSame((float) $res->viewData('vendasAnoAtual')[10], $vendas(['desde' => '2026-11-01', 'ate' => '2026-11-30']));
        $this->assertSame((float) $res->viewData('vendasAnoAtual')[9], $vendas(['desde' => '2026-10-01', 'ate' => '2026-10-31']));
        $mes = $res->viewData('vendasMesCorrente');
        $this->assertSame('2026-11', $mes['ym']);
        $this->assertSame((float) $mes['data'][1], $vendas(['desde' => '2026-11-02', 'ate' => '2026-11-02']));

        // O relatório aceita o filtro de método e mostra a opção escolhida.
        $this->as($fx)->get(route('relatorios.vendas', ['vendas_desde' => '2026-11-01', 'vendas_ate' => '2026-11-30', 'vendas_metodo' => Sale::PAYMENT_MBWAY]))
            ->assertOk()->assertSee('name="vendas_metodo"', false);
    }

    public function test_financeiro_por_receber(): void
    {
        $fx = $this->fixture();
        $pend = $this->as($fx)->get(route('dashboard.financeiro', ['periodo' => 'mes']))
            ->assertOk()->assertSee('metrica=por_receber', false)->viewData('fin')['pendentes'];

        $this->assertSame(2, $pend['passadas_qtd']);
        $lista = $this->lista($fx, 'por_receber')->assertSee('30,00 €')->assertSee('Beatriz');
        $this->assertSame($pend['passadas_qtd'], $lista->viewData('total'));
        $this->assertNull($lista->viewData('reportUrl'));
    }

    public function test_marcacoes_tabela_equipa_servicos_confirmacao_e_canal(): void
    {
        $fx = $this->fixture();
        $dash = $this->as($fx)->get(route('dashboard.marcacoes', ['periodo' => 'mes']))
            ->assertOk()->assertSee('metrica=servico', false)->assertSee('metrica=canal_booking', false)->viewData('dash');

        foreach ($dash['equipa']['ativas'] as $t) {
            $f = ['tecnica' => $t['user_id']];
            $this->assertSame($t['total'], $this->total($fx, 'marcacoes', $f), 'marcacoes '.$t['nome']);
            $this->assertSame($t['faltas'], $this->total($fx, 'faltas', $f), 'faltas '.$t['nome']);
            $this->assertSame($t['canceladas'], $this->total($fx, 'canceladas', $f), 'canceladas '.$t['nome']);
            $this->assertSame($t['clientes'], $this->total($fx, 'clientes', $f), 'clientes '.$t['nome']);
        }

        $s = $dash['servicos'][0];
        $this->assertSame($s['total'], $this->total($fx, 'servico', ['servico' => $s['servico'], 'categoria' => $s['categoria']]));

        $this->assertSame($dash['confirmacao']['confirmadas'], $this->total($fx, 'confirmadas'));
        $this->assertSame($dash['confirmacao']['nao_confirmadas'], $this->total($fx, 'nao_confirmadas'));
        $this->assertSame($dash['canal']['agenda'], $this->total($fx, 'canal_agenda'));
        $this->assertSame($dash['canal']['booking'], $this->total($fx, 'canal_booking'));
        $this->assertSame(2, $dash['canal']['booking']); // online + sem origem com reserva
    }

    public function test_clientes_atendidos_novos_recorrentes(): void
    {
        $fx = $this->fixture();
        $k = $this->as($fx)->get(route('dashboard.clientes', ['periodo' => 'mes']))
            ->assertOk()->assertSee('metrica=clientes_novos', false)->viewData('cli')['kpis'];

        $this->assertSame($k['atendidos'], $this->total($fx, 'clientes_atendidos'));
        $this->assertSame($k['novos'], $this->total($fx, 'clientes_novos'));
        $this->assertSame($k['recorrentes'], $this->total($fx, 'clientes_recorrentes'));
        $this->lista($fx, 'clientes_recorrentes')->assertSee('Beatriz')->assertSee('Recorrente')->assertDontSee('Diana');
    }

    public function test_resumo_atendidos_e_dados_em_falta(): void
    {
        $fx = $this->fixture();
        $page = $this->as($fx)->get(route('dashboard', ['periodo' => 'mes']))->assertOk()
            ->assertSee('metrica=resumo_atendidos', false)->assertSee('metrica=sem_email', false);

        $this->assertSame($page->viewData('kpiPorPeriodo')['mes']['clientes_atendidos'], $this->total($fx, 'resumo_atendidos'));
        $cc = $page->viewData('clientesContacto');
        $this->assertSame($cc['total'] - $cc['com_telemovel'], $this->total($fx, 'sem_telemovel'));
        $this->assertSame($cc['total'] - $cc['com_email'], $this->total($fx, 'sem_email'));
        $this->assertSame($cc['total'] - $cc['com_aniversario'], $this->total($fx, 'sem_aniversario'));
        $this->lista($fx, 'sem_telemovel')->assertSee('Carla')->assertSee('carla@x.pt')->assertDontSee('Alice');
    }

    public function test_equipa_retorno_e_rebooking(): void
    {
        $fx = $this->fixture();
        $page = $this->as($fx)->get(route('dashboard.equipa', ['periodo' => 'mes']))->assertOk()
            ->assertSee('metrica=retorno_novos', false)->assertSee('metrica=rebooking_visitas', false);

        foreach ($page->viewData('retorno')['rows'] as $r) {
            $f = ['tecnica' => $r['user_id'] ?? 0];
            $this->assertSame($r['novas'], $this->total($fx, 'retorno_novos', $f), 'novas '.$r['nome']);
            $this->assertSame($r['voltaram'], $this->total($fx, 'retorno_voltaram', $f), 'voltaram '.$r['nome']);
            $this->assertSame($r['aguardar'], $this->total($fx, 'retorno_aguardar', $f), 'aguardar '.$r['nome']);
        }
        $this->lista($fx, 'retorno_novos', ['tecnica' => $fx['t1']->id])->assertSee('Alice')->assertSee('Voltou a 05/11');
        $this->lista($fx, 'retorno_aguardar', ['tecnica' => $fx['t2']->id])->assertSee('Diana')->assertSee('A aguardar até');

        foreach ($page->viewData('produtividade')['rows'] as $r) {
            $this->assertSame($r['visitas'], $this->total($fx, 'rebooking_visitas', ['tecnica' => $r['user_id'] ?? 0]), 'visitas '.$r['nome']);
        }
        $this->lista($fx, 'rebooking_visitas', ['tecnica' => $fx['t1']->id])->assertSee('Saiu com marcação')->assertDontSee('Sem próxima marcação');
        $this->lista($fx, 'rebooking_visitas', ['tecnica' => $fx['t2']->id])->assertSee('Saiu com marcação')->assertSee('Sem próxima marcação');

        // Cartões do Equipa (total e por técnica): cada número = a sua lista.
        $page->assertSee('metrica=equipa_marcacoes', false);
        $this->assertSame((int) $page->viewData('totais')['marcacoes'], $this->total($fx, 'equipa_marcacoes'));
        foreach ($page->viewData('cards') as $c) {
            $f = ['tecnica' => $c['user_id']];
            $this->assertSame((int) $c['marcacoes'], $this->total($fx, 'equipa_marcacoes', $f), 'marcações '.$c['name']);
            $this->assertSame((int) $c['concluidas'], $this->total($fx, 'equipa_concluidas', $f), 'concluídas '.$c['name']);
            $this->assertSame((int) $c['por_concluir'], $this->total($fx, 'equipa_por_concluir', $f), 'por concluir '.$c['name']);
        }

        // CSV com o filtro da técnica.
        $csv = $this->as($fx)->get(route('dashboard.detalhe.marcacoes', ['metrica' => 'retorno_novos', 'desde' => '2026-11-01', 'ate' => '2026-11-30', 'tecnica' => $fx['t1']->id, 'formato' => 'csv']))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('Alice', $csv);
        $this->assertStringNotContainsString('Diana', $csv);
    }
}
