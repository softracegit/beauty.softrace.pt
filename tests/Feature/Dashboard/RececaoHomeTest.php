<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Category;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Página inicial da receção: números clicáveis (rec_*), layout sem "Serviços mais realizados". */
class RececaoHomeTest extends TestCase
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

    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org RH', 'slug' => 'org-rh', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja RH', 'slug' => 'loja-rh']);
        $category = Category::query()->create(['store_id' => $store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $service = Service::query()->create([
            'store_id' => $store->id, 'category_id' => $category->id, 'name' => 'Verniz Gel',
            'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $rececao = $this->user($org, $store, 'Rita Receção', 'rececao-rh@test.test', User::ROLE_RECECAO);
        $tecnica = $this->user($org, $store, 'Inês Técnica', 'ines-rh@test.test', User::ROLE_PRESTADOR);
        $fx = compact('org', 'store', 'service', 'rececao', 'tecnica');

        $a = $this->client($fx, 'Alice');
        $b = $this->client($fx, 'Beatriz');
        $this->marcacao($fx, $a, '2026-11-10 08:00', CalendarEvent::STATUS_COMPLETO);   // hoje, já decorrida
        $this->marcacao($fx, $b, '2026-11-10 10:00', CalendarEvent::STATUS_AGENDADO);   // hoje, por decorrer
        $this->marcacao($fx, $b, '2026-11-10 11:00', CalendarEvent::STATUS_FALTOU);     // hoje, falta
        $this->marcacao($fx, $a, '2026-11-12 10:00', CalendarEvent::STATUS_CONFIRMADO); // esta semana
        $this->marcacao($fx, $b, '2026-11-20 10:00', CalendarEvent::STATUS_COMPLETO);   // este mês
        $this->marcacao($fx, $a, '2026-11-03 10:00', CalendarEvent::STATUS_CANCELADO);  // não conta
        $this->marcacao($fx, $a, '2026-11-05 10:00', CalendarEvent::STATUS_ANULADO);    // não conta

        return $fx;
    }

    private function user(Organization $org, Store $store, string $name, string $email, string $role): User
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
            'phone' => '91400'.str_pad((string) (++$this->seq), 4, '0', STR_PAD_LEFT), 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    private function marcacao(array $fx, Client $client, string $when, string $status): void
    {
        $start = Carbon::parse($when, 'Europe/Lisbon')->utc();
        $event = CalendarEvent::query()->create([
            'store_id' => $fx['store']->id, 'client_id' => $client->id, 'user_id' => $fx['tecnica']->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => 'agenda',
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $fx['service']->id, 'duration' => 60, 'price' => 30, 'sort_order' => 0,
        ]);
    }

    private function as(array $fx, User $user)
    {
        return $this->actingAs($user)->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id]);
    }

    private function total(array $fx, string $metrica, string $desde, string $ate): int
    {
        return $this->as($fx, $fx['rececao'])
            ->get(route('dashboard.detalhe.marcacoes', ['metrica' => $metrica, 'desde' => $desde, 'ate' => $ate]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->viewData('total');
    }

    public function test_numeros_da_rececao_abrem_listas_com_o_mesmo_total(): void
    {
        $fx = $this->fixture();
        $page = $this->as($fx, $fx['rececao'])->get(route('dashboard'))->assertOk()
            ->assertSee('data-dd-metrica="rec_marcacoes"', false)
            ->assertSee('data-dd-metrica="posto_por_chegar"', false)
            ->assertSee('data-dd-metrica="posto_na_loja"', false)
            ->assertDontSee('Horas agendadas hoje')
            ->assertDontSee('Clientes atendidos (mês)')
            ->assertDontSee('Faltas este mês')
            ->assertSee('data-dd-metrica="posto_canceladas"', false)
            ->assertSee('Quadro do dia')
            ->assertSee('id="dashDrilldown"', false)
            ->assertDontSee('Resumo do dia')
            ->assertSee('Clientes a recuperar')
            ->assertDontSee('Serviços mais realizados');

        $v = fn (string $k) => $page->viewData($k);
        $hoje = $v('reportDateToday');
        $this->assertSame($v('marcacoesHoje'), $this->total($fx, 'rec_marcacoes', $hoje, $hoje));
        $this->assertSame($v('faltasHoje'), $this->total($fx, 'rec_faltas', $hoje, $hoje));
        $this->assertSame($v('marcacoesConcluidasHoje'), $this->total($fx, 'rec_decorridas', $hoje, $hoje));
        $this->assertSame($v('marcacoesEstaSemana'), $this->total($fx, 'rec_marcacoes', $v('reportDateWeekStart'), $v('reportDateWeekEnd')));
        $this->assertSame($v('marcacoesEsteMes'), $this->total($fx, 'rec_marcacoes', $v('reportDateMonthStart'), $v('reportDateMonthEnd')));
        $this->assertSame($v('faltasEsteMes'), $this->total($fx, 'rec_faltas', $v('reportDateMonthStart'), $v('reportDateMonthEnd')));
        $this->assertSame($v('rececaoHoje')['porChegar'], $this->total($fx, 'posto_por_chegar', $hoje, $hoje));
        $this->assertSame($v('rececaoHoje')['aDecorrer'], $this->total($fx, 'posto_na_loja', $hoje, $hoje));
        $this->assertSame($v('rececaoHoje')['canceladas'], $this->total($fx, 'posto_canceladas', $hoje, $hoje));
        $this->assertSame(3, $v('marcacoesHoje'));
        $this->assertSame(1, $v('marcacoesConcluidasHoje'));
    }

    public function test_rececao_so_abre_as_suas_listas_e_tecnica_mantem_a_pagina(): void
    {
        $fx = $this->fixture();
        foreach (['faltas', 'por_receber', 'clientes_atendidos', 'sem_telemovel', 'retorno_novos'] as $metrica) {
            $this->as($fx, $fx['rececao'])
                ->get(route('dashboard.detalhe.marcacoes', ['metrica' => $metrica, 'desde' => '2026-11-01', 'ate' => '2026-11-30']))
                ->assertForbidden();
        }

        // Técnica: a página dela (O meu dia); os números abrem só as listas dela (ver TecnicaHomeTest).
        $this->as($fx, $fx['tecnica'])->get(route('dashboard'))->assertOk()
            ->assertSee('O meu dia')
            ->assertSee('As minhas próximas vagas')
            ->assertSee('data-dd-metrica="posto_hoje"', false)
            ->assertDontSee('data-dd-metrica="rec_faltas"', false)
            ->assertDontSee('Clientes a recuperar');
        $this->as($fx, $fx['tecnica'])
            ->get(route('dashboard.detalhe.marcacoes', ['metrica' => 'rec_faltas', 'desde' => '2026-11-10', 'ate' => '2026-11-10']))
            ->assertForbidden();
    }
}
