<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Category;
use App\Models\Client;
use App\Models\CrmSetting;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Support\CrmPrivacyLock;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Posto bloqueado: página do posto, listas posto_* e dashboards fechados (também para admin). */
class PostoDashboardTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:30:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org PO', 'slug' => 'org-po', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja PO', 'slug' => 'loja-po']);
        $category = Category::query()->create(['store_id' => $store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $service = Service::query()->create([
            'store_id' => $store->id, 'category_id' => $category->id, 'name' => 'Verniz Gel',
            'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $admin = $this->user($org, $store, 'Ana Admin', 'admin-po@test.test', User::ROLE_ADMIN, false);
        $rececao = $this->user($org, $store, 'Rita Receção', 'rececao-po@test.test', User::ROLE_RECECAO, false);
        $t1 = $this->user($org, $store, 'Inês Técnica', 'ines-po@test.test', User::ROLE_PRESTADOR);
        $t2 = $this->user($org, $store, 'Joana Técnica', 'joana-po@test.test', User::ROLE_PRESTADOR);
        $fx = compact('org', 'store', 'service', 'admin', 'rececao', 't1', 't2');

        $a = $this->client($fx, 'Alice Agora');
        $b = $this->client($fx, 'Beatriz Depois');
        $c = $this->client($fx, 'Carla Confirmada');
        $d = $this->client($fx, 'Diana Despachada');
        $this->marcacao($fx, $a, $t1, '2026-11-10 10:00', CalendarEvent::STATUS_CHEGOU);      // agora (t1)
        $this->marcacao($fx, $b, $t1, '2026-11-10 12:00', CalendarEvent::STATUS_AGENDADO);
        $this->marcacao($fx, $c, $t2, '2026-11-10 11:00', CalendarEvent::STATUS_CONFIRMADO);  // t2 livre até 11:00
        $this->marcacao($fx, $d, $t2, '2026-11-10 09:00', CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, $d, $t2, '2026-11-10 08:00', CalendarEvent::STATUS_FALTOU);
        $this->marcacao($fx, $c, $t2, '2026-11-10 13:00', CalendarEvent::STATUS_CANCELADO);   // não conta
        $this->marcacao($fx, $a, $t1, '2026-11-11 10:00', CalendarEvent::STATUS_AGENDADO);    // amanhã por confirmar
        $this->marcacao($fx, $b, $t2, '2026-11-11 11:00', CalendarEvent::STATUS_CONFIRMADO);  // amanhã já confirmada

        CrmSetting::setPrivacyLockPinHash(Hash::make('1234'), (int) $store->id);
        CrmSetting::setPrivacyLockIdleMinutes(5, (int) $store->id);

        return $fx;
    }

    private function user(Organization $org, Store $store, string $name, string $email, string $role, bool $agent = true): User
    {
        $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => Hash::make('password'), 'role' => $role, 'organization_id' => $org->id]);
        Agent::query()->create(['user_id' => $user->id, 'store_id' => $store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE]);
        $user->stores()->sync([$store->id]);

        return $user;
    }

    private function client(array $fx, string $name): Client
    {
        return Client::query()->create([
            'store_id' => $fx['store']->id, 'organization_id' => $fx['org']->id, 'name' => $name,
            'phone' => '91500'.str_pad((string) (++$this->seq), 4, '0', STR_PAD_LEFT), 'email' => 'c'.$this->seq.'@x.pt',
            'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    private function marcacao(array $fx, Client $client, User $user, string $when, string $status): void
    {
        $start = Carbon::parse($when, 'Europe/Lisbon')->utc();
        $event = CalendarEvent::query()->create([
            'store_id' => $fx['store']->id, 'client_id' => $client->id, 'user_id' => $user->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => 'agenda',
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $fx['service']->id, 'duration' => 60, 'price' => 30, 'sort_order' => 0,
        ]);
    }

    private function locked(array $fx, User $user)
    {
        return $this->actingAs($user)->withSession([
            SetCurrentStore::SESSION_KEY => $fx['store']->id,
            CrmPrivacyLock::SESSION_LOCKED_KEY => true,
        ]);
    }

    private function lista(array $fx, User $user, string $metrica, string $dia = '2026-11-10', array $extra = [])
    {
        return $this->locked($fx, $user)->get(route('dashboard.detalhe.marcacoes', array_merge([
            'metrica' => $metrica, 'desde' => $dia, 'ate' => $dia,
        ], $extra)), ['X-Requested-With' => 'XMLHttpRequest']);
    }

    public function test_admin_com_posto_bloqueado_ve_a_pagina_do_posto_e_nao_os_dashboards(): void
    {
        $fx = $this->fixture();

        $this->locked($fx, $fx['admin'])->get(route('dashboard'))->assertOk()
            ->assertViewIs('dashboard.posto')
            ->assertSee('Olá, Receção Loja PO')
            ->assertSee('Quadro do dia')
            ->assertDontSee('91500');

        foreach (['dashboard.marcacoes', 'dashboard.financeiro', 'dashboard.clientes', 'dashboard.equipa', 'dashboard.ocupacao'] as $route) {
            $this->locked($fx, $fx['admin'])->get(route($route))->assertRedirect(route('agenda.index'));
        }
        $this->locked($fx, $fx['admin'])->getJson(route('dashboard.financeiro.equipa'))->assertForbidden();
        $this->locked($fx, $fx['admin'])->getJson(route('dashboard.clientes.recuperar', ['lista' => 'em_risco']))->assertForbidden();

        // Sem bloqueio, o admin volta ao Resumo normal.
        $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id, CrmPrivacyLock::SESSION_LOCKED_KEY => false])
            ->get(route('dashboard'))->assertOk()->assertViewIs('dashboard.resumo');
    }

    public function test_posto_bloqueado_nao_sai_trocando_de_loja_pelo_link(): void
    {
        $fx = $this->fixture();
        // Loja B da mesma organização, sem bloqueio configurado, a que o admin tem acesso.
        $b = Store::query()->create(['organization_id' => $fx['org']->id, 'name' => 'Loja PO B', 'slug' => 'loja-po-b']);
        $fx['admin']->stores()->syncWithoutDetaching([$b->id]);
        $this->assertFalse(CrmSetting::privacyLockEnabled((int) $b->id));

        $this->locked($fx, $fx['admin'])->get(route('dashboard', ['loja' => $b->id]))->assertOk()
            ->assertViewIs('dashboard.posto')
            ->assertSessionHas(SetCurrentStore::SESSION_KEY, $fx['store']->id);
        $this->locked($fx, $fx['admin'])->withCookie(\App\Support\StoreContextPreference::COOKIE_NAME, (string) $b->id)
            ->get(route('dashboard'))->assertOk()->assertViewIs('dashboard.posto');

        // Sem bloqueio, o ?loja= continua a trocar de loja.
        $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id, CrmPrivacyLock::SESSION_LOCKED_KEY => false])
            ->get(route('dashboard', ['loja' => $b->id]))->assertOk()
            ->assertSessionHas(SetCurrentStore::SESSION_KEY, $b->id);
    }

    public function test_numeros_do_posto_batem_com_as_listas(): void
    {
        $fx = $this->fixture();
        $page = $this->locked($fx, $fx['rececao'])->get(route('dashboard'))->assertOk()->assertViewIs('dashboard.posto');
        $kpis = $page->viewData('kpis');

        $this->assertSame(['posto_hoje' => 5, 'posto_por_chegar' => 2, 'posto_na_loja' => 1, 'posto_concluidas' => 1, 'posto_faltas' => 1, 'posto_amanha' => 1], $kpis);
        foreach ($kpis as $metrica => $n) {
            $dia = $metrica === 'posto_amanha' ? '2026-11-11' : '2026-11-10';
            $this->assertSame($n, $this->lista($fx, $fx['rececao'], $metrica, $dia)->assertOk()->viewData('total'), $metrica);
        }
    }

    public function test_listas_do_posto_sem_fichas_contactos_nem_exportacao(): void
    {
        $fx = $this->fixture();
        $lista = $this->lista($fx, $fx['admin'], 'posto_hoje')->assertOk()
            ->assertSee('Alice Agora')
            ->assertSee('Abrir na agenda')
            ->assertDontSee('/clientes/', false)
            ->assertDontSee('91500')
            ->assertDontSee('Exportar CSV');
        $this->assertNull($lista->viewData('exportUrl'));
        $this->assertNull($lista->viewData('reportUrl'));

        $this->lista($fx, $fx['admin'], 'posto_hoje', '2026-11-10', ['formato' => 'csv'])->assertForbidden();
        foreach (['faltas', 'rec_marcacoes', 'clientes_atendidos', 'sem_telemovel', 'por_receber'] as $metrica) {
            $this->lista($fx, $fx['admin'], $metrica)->assertForbidden();
        }
    }

    public function test_quadro_por_tecnica(): void
    {
        $fx = $this->fixture();
        $quadro = collect($this->locked($fx, $fx['admin'])->get(route('dashboard'))->viewData('quadro'))->keyBy('nome');

        $ines = $quadro['Inês Técnica'];
        $this->assertSame('Ocupada até 11:00', $ines['estado']['label']);
        $this->assertSame('Alice Agora', $ines['agora']['cliente']);
        $this->assertSame(['12:00'], array_column($ines['proximas'], 'hora'));
        $this->assertStringContainsString('template/img/avatars/avatar-', $ines['foto']); // sem foto: avatar padrão, como no Equipa

        $joana = $quadro['Joana Técnica'];
        $this->assertSame('Livre até 11:00 · 30 min', $joana['estado']['label']);
        $this->assertNull($joana['agora']);
        $this->assertSame(['11:00'], array_column($joana['proximas'], 'hora')); // a cancelada das 13:00 não aparece
    }

    public function test_numeros_do_dia_seguem_o_horario(): void
    {
        $fx = $this->fixture();
        $e = $this->client($fx, 'Eva Em Curso');
        $f = $this->client($fx, 'Fábia Passada');
        $this->marcacao($fx, $e, $fx['t2'], '2026-11-10 10:00', CalendarEvent::STATUS_AGENDADO);  // a decorrer, sem check-in
        $this->marcacao($fx, $f, $fx['t2'], '2026-11-10 07:00', CalendarEvent::STATUS_AGENDADO);  // já passou, sem estado fechado

        $page = $this->locked($fx, $fx['admin'])->get(route('dashboard'))->assertOk();
        $kpis = $page->viewData('kpis');
        $this->assertSame(2, $kpis['posto_na_loja']);    // Alice (10:00) + Eva (10:00, sem check-in)
        $this->assertSame(2, $kpis['posto_por_chegar']); // 11:00 e 12:00
        $this->assertSame(2, $kpis['posto_concluidas']); // Diana (completo) + Fábia (07:00, já passou)
        $this->assertSame(7, $kpis['posto_hoje']);
        $this->assertSame($kpis['posto_hoje'], $kpis['posto_por_chegar'] + $kpis['posto_na_loja'] + $kpis['posto_concluidas'] + $kpis['posto_faltas']);
        $this->assertSame(2, $this->lista($fx, $fx['admin'], 'posto_na_loja')->assertOk()->assertSee('Eva Em Curso')->viewData('total'));

        $quadro = collect($page->viewData('quadro'))->keyBy('nome');
        $this->assertSame('Ocupada até 11:00', $quadro['Joana Técnica']['estado']['label']);
        $this->assertSame('Eva Em Curso', $quadro['Joana Técnica']['agora']['cliente']);
    }

    public function test_concluida_mais_cedo_deixa_a_tecnica_livre(): void
    {
        $fx = $this->fixture();
        $g = $this->client($fx, 'Gina Despachada');
        $this->marcacao($fx, $g, $fx['t2'], '2026-11-10 10:00', CalendarEvent::STATUS_COMPLETO);

        $page = $this->locked($fx, $fx['admin'])->get(route('dashboard'))->assertOk();
        $joana = collect($page->viewData('quadro'))->keyBy('nome')['Joana Técnica'];
        $this->assertNull($joana['agora']);
        $this->assertSame('Livre até 11:00 · 30 min', $joana['estado']['label']);
        $this->assertSame(1, $page->viewData('kpis')['posto_na_loja']);
        $this->assertSame(2, $page->viewData('kpis')['posto_concluidas']);
    }

    public function test_rececao_canceladas_hoje_bate_com_a_lista(): void
    {
        $fx = $this->fixture();
        $page = $this->actingAs($fx['rececao'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard'))->assertOk()->assertSee('Canceladas hoje');
        $this->assertSame(1, $page->viewData('rececaoHoje')['canceladas']); // a das 13:00
        $lista = $this->actingAs($fx['rececao'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.detalhe.marcacoes', ['metrica' => 'posto_canceladas', 'desde' => '2026-11-10', 'ate' => '2026-11-10']), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk();
        $this->assertSame(1, $lista->viewData('total'));
    }

    public function test_tecnica_com_posto_bloqueado_tambem_ve_o_posto(): void
    {
        $fx = $this->fixture();
        $this->locked($fx, $fx['t1'])->get(route('dashboard'))->assertOk()->assertViewIs('dashboard.posto');
        $this->assertSame(5, $this->lista($fx, $fx['t1'], 'posto_hoje')->assertOk()->viewData('total'));
        $this->lista($fx, $fx['t1'], 'faltas')->assertForbidden();
    }
}
