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
use App\Services\Dashboard\DashboardDrilldownService;
use App\Support\MarcacoesReportEstadoFilter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Números clicáveis dos dashboards → offcanvas com a lista (DashboardController::detalheMarcacoes). */
class DashboardDrilldownTest extends TestCase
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

    /** @return array{org: Organization, store: Store, admin: User, client: Client, outro: Client} */
    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org DD', 'slug' => 'org-dd', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja DD', 'slug' => 'loja-dd']);
        $admin = $this->user($org, $store, 'Ana Admin', 'admin-dd@test.test', User::ROLE_ADMIN);
        $client = Client::query()->create([
            'store_id' => $store->id, 'organization_id' => $org->id, 'name' => 'Cliente Um', 'phone' => '+351912000111', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        $outro = Client::query()->create([
            'store_id' => $store->id, 'organization_id' => $org->id, 'name' => 'Cliente Dois', 'phone' => '+351912000222', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);

        return compact('org', 'store', 'admin', 'client', 'outro');
    }

    private function user(Organization $org, Store $store, string $name, string $email, string $role): User
    {
        $user = User::query()->create([
            'name' => $name, 'email' => $email, 'password' => Hash::make('password'),
            'role' => $role, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $user->id, 'store_id' => $store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE]);
        $user->stores()->sync([$store->id]);

        return $user;
    }

    private function marcacao(array $fx, string $when, ?string $source, string $status, ?Client $client = null, array $extra = []): CalendarEvent
    {
        $start = Carbon::parse($when, 'Europe/Lisbon')->utc();

        return CalendarEvent::query()->create(array_merge([
            'store_id' => $fx['store']->id, 'client_id' => ($client ?? $fx['client'])->id, 'user_id' => $fx['admin']->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => $source,
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addMinutes(60),
        ], $extra));
    }

    /** Mesmos dados do MarcacoesDashboardTest (Novembro 2026, "agora" = 10/11 09:00). */
    private function seedData(array $fx): void
    {
        $this->marcacao($fx, '2026-11-05 10:00', 'agenda', CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, '2026-11-05 11:00', 'agenda', CalendarEvent::STATUS_CONFIRMADO, $fx['outro']);
        $comReserva = $this->marcacao($fx, '2026-11-05 12:00', null, CalendarEvent::STATUS_TERMINADO);
        Booking::query()->create([
            'store_id' => $fx['store']->id, 'public_id' => (string) Str::ulid(), 'calendar_event_id' => $comReserva->id,
            'client_id' => $fx['client']->id, 'total_price' => 20, 'paid_amount' => 0, 'remaining_amount' => 20,
            'deposit_percent_used' => 0, 'payment_status' => Booking::PAYMENT_PAID, 'request_payload' => [],
        ]);
        $this->marcacao($fx, '2026-11-06 10:00', 'online', CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, '2026-11-07 10:00', 'agenda', CalendarEvent::STATUS_FALTOU);
        $this->marcacao($fx, '2026-11-08 10:00', 'online', CalendarEvent::STATUS_CANCELADO);
        $this->marcacao($fx, '2026-11-09 10:00', 'agenda', CalendarEvent::STATUS_ANULADO); // nunca conta
        $this->marcacao($fx, '2026-11-11 10:00', 'online', CalendarEvent::STATUS_AGENDADO); // futura
        $this->marcacao($fx, '2026-11-04 10:00', 'agenda', CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, '2026-10-15 10:00', 'agenda', CalendarEvent::STATUS_COMPLETO); // fora do período
    }

    private function detalhe(array $fx, string $metrica, array $extra = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.detalhe.marcacoes', array_merge([
                'metrica' => $metrica, 'desde' => '2026-11-01', 'ate' => '2026-11-30',
            ], $extra)), ['X-Requested-With' => 'XMLHttpRequest']);
    }

    public function test_contagens_batem_com_os_numeros_do_dashboard_marcacoes(): void
    {
        $fx = $this->fixture();
        $this->seedData($fx);

        $kpis = $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.marcacoes', ['periodo' => 'mes']))
            ->assertOk()
            ->assertSee('data-dd-metrica="marcacoes"', false)
            ->assertSee('data-dd-metrica="realizadas"', false)
            ->assertSee('id="dashDrilldown"', false)
            ->viewData('dash')['kpis'];

        foreach (['marcacoes' => 'total', 'realizadas' => 'realizadas', 'futuras' => 'futuras', 'faltas' => 'faltas', 'canceladas' => 'canceladas', 'clientes' => 'clientes'] as $metrica => $kpi) {
            $this->assertSame($kpis[$kpi], $this->detalhe($fx, $metrica)->assertOk()->viewData('total'), $metrica);
        }
    }

    public function test_contagens_batem_com_os_numeros_do_resumo(): void
    {
        $fx = $this->fixture();
        $this->seedData($fx);

        $ops = $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard', ['periodo' => 'mes']))
            ->assertOk()
            ->assertSee('data-dd-metrica="marcacoes_todas"', false)
            ->viewData('opsPorPeriodo')['mes'];

        $this->assertSame($ops['total'], $this->detalhe($fx, 'marcacoes_todas')->viewData('total'));
        $this->assertSame($ops['concluidas'], $this->detalhe($fx, 'concluidas')->viewData('total'));
        $this->assertSame($ops['ativas'], $this->detalhe($fx, 'ativas')->viewData('total'));
        $this->assertSame($ops['faltas'], $this->detalhe($fx, 'faltas')->viewData('total'));
        $this->assertSame($ops['canceladas'], $this->detalhe($fx, 'canceladas')->viewData('total'));
    }

    public function test_lista_mostra_linhas_e_links(): void
    {
        $fx = $this->fixture();
        $this->seedData($fx);

        $this->detalhe($fx, 'faltas')
            ->assertOk()
            ->assertSee('Cliente Um')
            ->assertSee('07/11/2026')
            ->assertSee('Faltou')
            ->assertSee('Abrir no relatório')
            ->assertSee('formato=csv', false)
            ->assertDontSee('A mostrar');

        $clientes = $this->detalhe($fx, 'clientes')->assertOk();
        $this->assertSame(2, $clientes->viewData('total'));
        $this->assertSame('Cliente Um', $clientes->viewData('rows')->first()['name']); // mais marcações primeiro
        $clientes->assertSee('Cliente Dois');
    }

    public function test_limita_a_50_linhas_com_ver_tudo(): void
    {
        $fx = $this->fixture();
        for ($i = 0; $i < 55; $i++) {
            $this->marcacao($fx, '2026-11-02 08:00', 'agenda', CalendarEvent::STATUS_COMPLETO, null, [
                'start_at' => Carbon::parse('2026-11-02 08:00', 'Europe/Lisbon')->utc()->addMinutes($i * 10),
            ]);
        }

        $response = $this->detalhe($fx, 'marcacoes')->assertOk()
            ->assertSee('A mostrar 50 de 55')
            ->assertSee('Ver tudo no relatório');
        $this->assertCount(DashboardDrilldownService::LIMIT, $response->viewData('rows'));
        $this->assertSame(
            route('relatorios.marcacoes', ['marcacoes_desde' => '2026-11-01', 'marcacoes_ate' => '2026-11-30', 'marcacoes_estado' => MarcacoesReportEstadoFilter::VALIDAS]),
            $response->viewData('reportUrl'),
        );
    }

    public function test_exporta_csv_com_todas_as_linhas(): void
    {
        $fx = $this->fixture();
        $this->seedData($fx);

        $response = $this->detalhe($fx, 'marcacoes', ['formato' => 'csv'])->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $lines = array_values(array_filter(explode("\n", trim(substr($csv, 3)))));
        $this->assertSame('ID;Data;Hora;Cliente;Técnica;Serviços;Estado;Origem', $lines[0]);
        $this->assertCount(1 + 7, $lines);
        $ids = array_map(fn ($l) => (int) explode(';', $l)[0], array_slice($lines, 1));
        $this->assertSame(7, \App\Models\CalendarEvent::query()->whereIn('id', $ids)->count()); // cada linha traz o ID da marcação
        $this->assertStringContainsString('Booking', $csv); // origem resolvida pela reserva
    }

    public function test_relatorio_aceita_os_filtros_novos(): void
    {
        $fx = $this->fixture();
        $this->seedData($fx);

        foreach ([MarcacoesReportEstadoFilter::VALIDAS => 7, MarcacoesReportEstadoFilter::SEM_ANULADAS => 8] as $estado => $expected) {
            $page = $this->actingAs($fx['admin'])
                ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
                ->get(route('relatorios.marcacoes', ['marcacoes_desde' => '2026-11-01', 'marcacoes_ate' => '2026-11-30', 'marcacoes_estado' => $estado]))
                ->assertOk();
            $this->assertSame($expected, $page->viewData('marcacoes')->total(), $estado);
            $this->assertSame($expected, $page->viewData('marcacoesTotais')['marcacoes_count'], $estado);
            $page->assertSee($expected.' marcações')->assertDontSee('serviço(s)');
            $this->assertSame($estado, $page->viewData('marcacoesEstado'));
        }
    }

    public function test_valida_parametros_e_bloqueia_rececao_e_prestador(): void
    {
        $fx = $this->fixture();

        $this->actingAs($fx['admin'])
            ->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->getJson(route('dashboard.detalhe.marcacoes', ['metrica' => 'inventada', 'desde' => '2026-11-01', 'ate' => '2026-11-30']))
            ->assertStatus(422);

        $rececao = $this->user($fx['org'], $fx['store'], 'Rita Receção', 'rececao-dd@test.test', User::ROLE_RECECAO);
        $this->assertContains($this->detalhe($fx, 'faltas', [], $rececao)->status(), [302, 403]);

        $prestador = $this->user($fx['org'], $fx['store'], 'Bia Técnica', 'bia-dd@test.test', User::ROLE_PRESTADOR);
        $this->assertContains($this->detalhe($fx, 'faltas', [], $prestador)->status(), [302, 403]);
    }
}
