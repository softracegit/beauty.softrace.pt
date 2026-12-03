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

/** Página inicial da técnica: O meu dia, números que abrem as listas dela (só dela, sem contactos nem CSV). */
class TecnicaHomeTest extends TestCase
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
        $org = Organization::query()->create(['name' => 'Org TH', 'slug' => 'org-th', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja TH', 'slug' => 'loja-th']);
        $category = Category::query()->create(['store_id' => $store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $service = Service::query()->create([
            'store_id' => $store->id, 'category_id' => $category->id, 'name' => 'Verniz Gel',
            'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $t1 = $this->user($org, $store, 'Inês Técnica', 'ines-th@test.test');
        $t2 = $this->user($org, $store, 'Joana Técnica', 'joana-th@test.test');
        $fx = compact('org', 'store', 'service', 't1', 't2');

        $antiga = $this->client($fx, 'Ana Antiga');
        $nova = $this->client($fx, 'Nora Nova');
        $outra = $this->client($fx, 'Olga Outra');
        $this->marcacao($fx, $antiga, $t1, '2026-10-05 10:00', CalendarEvent::STATUS_COMPLETO);   // histórico da Ana
        $this->marcacao($fx, $antiga, $t1, '2026-11-03 10:00', CalendarEvent::STATUS_COMPLETO);   // visita deste mês
        $this->marcacao($fx, $antiga, $t1, '2026-11-10 10:00', CalendarEvent::STATUS_CHEGOU);     // agora
        $this->marcacao($fx, $nova, $t1, '2026-11-10 12:00', CalendarEvent::STATUS_AGENDADO);     // 1.ª visita
        $this->marcacao($fx, $antiga, $t1, '2026-11-10 08:00', CalendarEvent::STATUS_COMPLETO);   // já feita
        $this->marcacao($fx, $nova, $t1, '2026-11-10 15:00', CalendarEvent::STATUS_CANCELADO);    // não conta
        $this->marcacao($fx, $outra, $t2, '2026-11-10 11:00', CalendarEvent::STATUS_AGENDADO);    // de outra técnica

        return $fx;
    }

    private function user(Organization $org, Store $store, string $name, string $email): User
    {
        $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => Hash::make('password'), 'role' => User::ROLE_PRESTADOR, 'organization_id' => $org->id]);
        Agent::query()->create(['user_id' => $user->id, 'store_id' => $store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE]);
        $user->stores()->sync([$store->id]);

        return $user;
    }

    private function client(array $fx, string $name): Client
    {
        return Client::query()->create([
            'store_id' => $fx['store']->id, 'organization_id' => $fx['org']->id, 'name' => $name,
            'phone' => '91700'.str_pad((string) (++$this->seq), 4, '0', STR_PAD_LEFT), 'type' => Client::TYPE_POTENCIAL_CLIENTE,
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

    private function as(array $fx, User $user)
    {
        return $this->actingAs($user)->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id]);
    }

    private function lista(array $fx, User $user, string $metrica, string $desde, string $ate, array $extra = [])
    {
        return $this->as($fx, $user)->get(route('dashboard.detalhe.marcacoes', array_merge([
            'metrica' => $metrica, 'desde' => $desde, 'ate' => $ate,
        ], $extra)), ['X-Requested-With' => 'XMLHttpRequest']);
    }

    public function test_o_meu_dia_e_numeros_de_hoje(): void
    {
        $fx = $this->fixture();
        $page = $this->as($fx, $fx['t1'])->get(route('dashboard'))->assertOk()
            ->assertSee('O meu dia')
            ->assertSee('1.ª visita')
            ->assertSee('Saíram com a próxima marcação')
            ->assertDontSee('Resumo do dia')
            ->assertDontSee('Olga Outra')
            ->assertDontSee('91700');
        $home = $page->viewData('tecnicaHome');

        $this->assertSame(3, $home['hoje']);       // 08:00, 10:00, 12:00 (a cancelada não conta)
        $this->assertSame(1, $home['porChegar']);  // 12:00
        $this->assertSame(1, $home['concluidas']); // 08:00
        $this->assertSame('Ana Antiga', $home['dia']['agora']['cliente']);
        $this->assertFalse($home['dia']['agora']['primeira']);
        $this->assertSame(['12:00'], array_column($home['dia']['proximas'], 'hora'));
        $this->assertTrue($home['dia']['proximas'][0]['primeira']);
    }

    public function test_cada_numero_bate_com_a_lista_dela(): void
    {
        $fx = $this->fixture();
        $page = $this->as($fx, $fx['t1'])->get(route('dashboard'))->assertOk();
        $home = $page->viewData('tecnicaHome');
        $hoje = '2026-11-10';

        $this->assertSame($home['hoje'], $this->lista($fx, $fx['t1'], 'posto_hoje', $hoje, $hoje)->assertOk()->viewData('total'));
        $this->assertSame($home['porChegar'], $this->lista($fx, $fx['t1'], 'posto_por_chegar', $hoje, $hoje)->viewData('total'));
        $this->assertSame($home['concluidas'], $this->lista($fx, $fx['t1'], 'posto_concluidas', $hoje, $hoje)->viewData('total'));
        $this->assertSame($page->viewData('marcacoesEsteMes'), $this->lista($fx, $fx['t1'], 'rec_marcacoes', $page->viewData('reportDateMonthStart'), $page->viewData('reportDateMonthEnd'))->viewData('total'));
        $this->assertSame($home['rebooking']['visitas'], $this->lista($fx, $fx['t1'], 'rebooking_visitas', $home['rebooking']['desde'], $home['rebooking']['ate'])->viewData('total'));
        $this->assertSame($home['retorno']['novas'], $this->lista($fx, $fx['t1'], 'retorno_novos', $home['retorno']['desde'], $home['retorno']['ate'])->viewData('total'));
    }

    public function test_listas_so_dela_sem_contactos_nem_csv(): void
    {
        $fx = $this->fixture();
        $hoje = '2026-11-10';

        // Mesmo pedindo outra técnica, a lista é a dela.
        $this->lista($fx, $fx['t1'], 'posto_hoje', $hoje, $hoje, ['tecnica' => $fx['t2']->id])->assertOk()
            ->assertSee('Ana Antiga')
            ->assertDontSee('Olga Outra')
            ->assertDontSee('/clientes/', false)
            ->assertDontSee('Exportar CSV');
        $this->lista($fx, $fx['t1'], 'retorno_novos', '2026-08-11', $hoje)->assertOk()->assertSee('Ana Antiga')->assertDontSee('91700');

        $this->lista($fx, $fx['t1'], 'posto_hoje', $hoje, $hoje, ['formato' => 'csv'])->assertForbidden();
        foreach (['faltas', 'rec_faltas', 'posto_na_loja', 'clientes_atendidos', 'sem_telemovel', 'por_receber'] as $metrica) {
            $this->lista($fx, $fx['t1'], $metrica, $hoje, $hoje)->assertForbidden();
        }
    }

    public function test_proximas_vagas_no_horario_dela(): void
    {
        $fx = $this->fixture();
        $page = $this->as($fx, $fx['t1'])->get(route('dashboard'))->assertOk()
            ->assertSee('As minhas próximas vagas')
            ->assertDontSee('Serviços mais realizados');
        $vagas = $page->viewData('tecnicaHome')['vagas'];

        // Hoje (10:30): ocupada até 11:00 e das 12:00 às 13:00; a cancelada das 15:00 não ocupa.
        $this->assertSame('Hoje', $vagas[0]['label']);
        $this->assertSame(['11:00', '13:00'], array_column($vagas[0]['blocos'], 'inicio'));
        $this->assertSame('12:00', $vagas[0]['blocos'][0]['fim']);
        $this->assertStringContainsString('date=2026-11-10', $vagas[0]['blocos'][0]['agenda_url']);
        $this->assertSame('Amanhã', $vagas[1]['label']);
        $this->assertCount(1, $vagas[1]['blocos']); // dia livre: um bloco só
    }

    public function test_faz_anos_e_a_minha_semana(): void
    {
        $fx = $this->fixture();
        Client::query()->where('name', 'Nora Nova')->update(['birth_date' => '1990-11-10']);
        Client::query()->where('name', 'Ana Antiga')->update(['birth_date' => '1985-11-11']); // amanhã, não hoje

        $page = $this->as($fx, $fx['t1'])->get(route('dashboard'))->assertOk()
            ->assertSee('Faz 36 anos')
            ->assertSee('A minha semana');
        $home = $page->viewData('tecnicaHome');
        $this->assertTrue($home['dia']['proximas'][0]['aniversario']);  // Nora, 12:00
        $this->assertSame('Faz 36 anos', $home['dia']['proximas'][0]['aniversario_label']);
        $this->assertFalse($home['dia']['agora']['aniversario']);       // Ana

        // Semana de segunda 09/11 a domingo 15/11; hoje é terça.
        $semana = $home['semana'];
        $this->assertCount(7, $semana);
        $this->assertSame('2026-11-09', $semana[0]['data']);
        $this->assertTrue($semana[1]['hoje']);
        $this->assertTrue($semana[0]['passado']);
        $this->assertSame(3, $semana[1]['marcacoes']); // 08:00, 10:00 e 12:00 (a cancelada não conta)
        $this->assertStringContainsString('date=2026-11-10', $semana[1]['agenda_url']);
    }

    public function test_listas_marcam_primeira_visita_e_aniversario_so_hoje(): void
    {
        $fx = $this->fixture();
        Client::query()->where('name', 'Nora Nova')->update(['birth_date' => '1990-11-10']);
        Client::query()->where('name', 'Ana Antiga')->update(['birth_date' => '1985-11-03']); // fez anos noutro dia

        $rows = collect($this->lista($fx, $fx['t1'], 'posto_hoje', '2026-11-10', '2026-11-10')->assertOk()
            ->assertSee('dd-flag--first', false)
            ->assertSee('Faz 36 anos')
            ->viewData('rows'))->keyBy('name');
        $this->assertTrue($rows['Nora Nova']['primeira']);
        $this->assertSame('Faz 36 anos', $rows['Nora Nova']['aniversario_label']);
        $this->assertFalse($rows['Ana Antiga']['primeira']);
        $this->assertNull($rows['Ana Antiga']['aniversario_label']);

        // Marcações de outros dias (a de 03/11 da Ana, que fazia anos nesse dia): sem ícones.
        $mes = collect($this->lista($fx, $fx['t1'], 'rec_marcacoes', '2026-11-01', '2026-11-09')->assertOk()->viewData('rows'));
        $this->assertTrue($mes->isNotEmpty());
        $this->assertTrue($mes->every(fn ($r) => ! $r['primeira'] && $r['aniversario_label'] === null));
    }

    public function test_listas_de_clientes_marcam_so_o_que_e_hoje(): void
    {
        $fx = $this->fixture();
        $rosa = $this->client($fx, 'Rosa Rápida');
        $rosa->update(['birth_date' => '1990-11-10']);
        $this->marcacao($fx, $rosa, $fx['t1'], '2026-11-10 07:00', CalendarEvent::STATUS_COMPLETO); // 1.ª visita hoje, já feita

        // Retorno das clientes novas: a Rosa veio hoje pela 1.ª vez e faz anos; a Ana veio em outubro.
        $rows = collect($this->lista($fx, $fx['t1'], 'retorno_novos', '2026-08-11', '2026-11-10')->assertOk()->viewData('rows'))->keyBy('name');
        $this->assertTrue($rows['Rosa Rápida']['primeira']);
        $this->assertSame('Faz 36 anos', $rows['Rosa Rápida']['aniversario_label']);
        $this->assertFalse($rows['Ana Antiga']['primeira']);
        $this->assertNull($rows['Ana Antiga']['aniversario_label']);
    }

    public function test_cores_dos_estados(): void
    {
        $this->assertSame('danger', CalendarEvent::statusTone(CalendarEvent::STATUS_FALTOU));
        $this->assertSame('warning', CalendarEvent::statusTone(CalendarEvent::STATUS_CANCELADO));
        $this->assertSame('success', CalendarEvent::statusTone(CalendarEvent::STATUS_COMPLETO));
        $this->assertSame('info', CalendarEvent::statusTone(CalendarEvent::STATUS_CONFIRMADO));
        $this->assertSame('muted', CalendarEvent::statusTone(null));
    }

    public function test_quadro_da_rececao_mostra_primeira_visita(): void
    {
        $fx = $this->fixture();
        $rececao = User::query()->create(['name' => 'Rita', 'email' => 'rita-th@test.test', 'password' => Hash::make('password'), 'role' => User::ROLE_RECECAO, 'organization_id' => $fx['org']->id]);
        $rececao->stores()->sync([$fx['store']->id]);

        $quadro = collect($this->as($fx, $rececao)->get(route('dashboard'))->assertOk()->viewData('rececaoHoje')['quadro'])->keyBy('nome');
        $this->assertTrue($quadro['Inês Técnica']['proximas'][0]['primeira']);  // Nora, 12:00
        $this->assertTrue($quadro['Joana Técnica']['proximas'][0]['primeira']);  // Olga, sem histórico
        $this->assertFalse($quadro['Inês Técnica']['agora']['primeira']);         // Ana já cá veio
    }
}
