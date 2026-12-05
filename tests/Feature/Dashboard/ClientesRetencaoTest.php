<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\Dashboard\ClientesRetencaoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Dashboard Clientes → "Clientes a recuperar" (em risco / sem próxima marcação) e registo de contactos. */
class ClientesRetencaoTest extends TestCase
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

    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org RT', 'slug' => 'org-rt', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja RT', 'slug' => 'loja-rt']);
        $admin = $this->user($org, $store, 'Ana Admin', 'admin-rt@test.test', User::ROLE_ADMIN);

        return compact('org', 'store', 'admin');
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

    /** @param  list<string>  $days  datas (Y-m-d), marcações às 10:00 */
    private int $phoneSeq = 110;

    private function client(array $fx, string $name, array $days, string $status = CalendarEvent::STATUS_COMPLETO): Client
    {
        $phone = '912000'.(++$this->phoneSeq); // 1.º cliente: 912000111
        $client = Client::query()->create([
            'store_id' => $fx['store']->id, 'organization_id' => $fx['org']->id, 'name' => $name,
            'phone' => $phone, 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        foreach ($days as $day) {
            $this->marcacao($fx, $client, $day, $status);
        }

        return $client;
    }

    private function marcacao(array $fx, Client $client, string $day, string $status): CalendarEvent
    {
        $start = Carbon::parse($day.' 10:00', 'Europe/Lisbon')->utc();

        return CalendarEvent::query()->create([
            'store_id' => $fx['store']->id, 'client_id' => $client->id, 'user_id' => $fx['admin']->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => 'agenda',
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
    }

    /** @return array<string, Client> */
    private function seedClients(array $fx): array
    {
        $every21 = ['2026-07-01', '2026-07-22', '2026-08-12', '2026-09-02'];
        $c = [];
        $c['regular'] = $this->client($fx, 'Rita Regular', $every21);                       // 69 dias, costuma 21 → em risco
        $c['futura'] = $this->client($fx, 'Fátima Futura', $every21);
        $this->marcacao($fx, $c['futura'], '2026-11-20', CalendarEvent::STATUS_AGENDADO);   // tem marcação → fora
        $c['recente'] = $this->client($fx, 'Rosa Recente', ['2026-10-20']);                  // 21 dias → sem próxima
        $c['quase'] = $this->client($fx, 'Quitéria Quase', ['2026-09-01', '2026-09-22', '2026-10-13']); // 28 < 32 → só sem próxima
        $c['perdida'] = $this->client($fx, 'Paula Perdida', ['2025-01-10', '2025-02-10', '2025-03-10']); // > 12 meses → fora
        $c['contactada'] = $this->client($fx, 'Clara Contactada', $every21);
        ClientContact::query()->create([
            'organization_id' => $fx['org']->id, 'store_id' => $fx['store']->id, 'client_id' => $c['contactada']->id,
            'user_id' => $fx['admin']->id, 'channel' => ClientContact::CHANNEL_TELEFONE, 'contacted_at' => Carbon::parse('2026-11-05 12:00', 'UTC'),
        ]);
        $c['falta'] = $this->client($fx, 'Fernanda Falta', $every21);
        $this->marcacao($fx, $c['falta'], '2026-11-01', CalendarEvent::STATUS_FALTOU);     // falta não conta como visita
        $c['poucas'] = $this->client($fx, 'Pilar Poucas', ['2026-08-01', '2026-08-20']);     // < 3 visitas e > 60 dias → fora

        return $c;
    }

    private function as(array $fx, ?User $user = null)
    {
        return $this->actingAs($user ?? $fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id]);
    }

    public function test_regras_das_listas(): void
    {
        $fx = $this->fixture();
        $c = $this->seedClients($fx);

        $data = app(ClientesRetencaoService::class)->build([$fx['store']->id], $fx['org']->id, Carbon::now('Europe/Lisbon'));

        $this->assertEqualsCanonicalizing([$c['regular']->id, $c['falta']->id], $data['em_risco']->pluck('client_id')->all());
        $this->assertEqualsCanonicalizing([$c['recente']->id, $c['quase']->id], $data['sem_proxima']->pluck('client_id')->all());
        $this->assertSame(['em_risco' => 1, 'sem_proxima' => 0], $data['contactados']);

        $regular = $data['em_risco']->firstWhere('client_id', $c['regular']->id);
        $this->assertSame(21, $regular->median);
        $this->assertSame(32, $regular->threshold);
        $this->assertSame(69, $regular->days_since);
        $this->assertSame(4, $regular->visits);

        // Com "mostrar contactados", a cliente contactada volta à lista.
        $all = app(ClientesRetencaoService::class)->build([$fx['store']->id], $fx['org']->id, Carbon::now('Europe/Lisbon'), true);
        $this->assertContains($c['contactada']->id, $all['em_risco']->pluck('client_id')->all());
    }

    public function test_contacto_antigo_ou_anterior_a_ultima_visita_nao_esconde(): void
    {
        $fx = $this->fixture();
        $client = $this->client($fx, 'Rita Regular', ['2026-07-01', '2026-07-22', '2026-08-12', '2026-09-02']);
        ClientContact::query()->create([
            'organization_id' => $fx['org']->id, 'client_id' => $client->id, 'channel' => ClientContact::CHANNEL_WHATSAPP,
            'contacted_at' => Carbon::parse('2026-10-20 12:00', 'UTC'), // há mais de 14 dias
        ]);

        $data = app(ClientesRetencaoService::class)->build([$fx['store']->id], $fx['org']->id, Carbon::now('Europe/Lisbon'));
        $row = $data['em_risco']->firstWhere('client_id', $client->id);
        $this->assertNotNull($row);
        $this->assertSame(ClientContact::CHANNEL_WHATSAPP, $row->last_contact->channel);
    }

    public function test_dashboard_mostra_cartao_com_acoes(): void
    {
        $fx = $this->fixture();
        $this->seedClients($fx);

        $response = $this->as($fx)->get(route('dashboard.clientes', ['periodo' => 'mes']))
            ->assertOk()
            ->assertSee('Clientes a recuperar')
            ->assertSee('Rita Regular')
            ->assertSee('Costuma vir de 21 em 21 dias')
            ->assertSee('https://wa.me/351912000111?text=', false)
            ->assertSee('tel:+351912000111', false)
            ->assertSee('1 já contactado nos últimos 14 dias não aparece.');

        // Só o cartão (o top de marcações do mês pode ter outras clientes).
        $html = (string) $response->getContent();
        $card = substr($html, (int) strpos($html, 'id="clientesRecuperar"'));
        $card = substr($card, 0, (int) strpos($card, 'Evolução'));
        $this->assertStringNotContainsString('Fátima Futura', $card);
        $this->assertStringNotContainsString('Paula Perdida', $card);
        $this->assertStringNotContainsString('Clara Contactada', $card);

        $this->assertSame(['em_risco' => 2, 'sem_proxima' => 2], $response->viewData('retencao')['totais']);
    }

    public function test_offcanvas_e_csv(): void
    {
        $fx = $this->fixture();
        $this->seedClients($fx);

        $this->as($fx)->get(route('dashboard.clientes.recuperar', ['lista' => 'em_risco']), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('Rita Regular')
            ->assertDontSee('Clara Contactada')
            ->assertSee('contactados=1', false);

        $this->as($fx)->get(route('dashboard.clientes.recuperar', ['lista' => 'em_risco', 'contactados' => 1]))
            ->assertOk()
            ->assertSee('Clara Contactada')
            ->assertSee('Contactado a 05/11/2026 (Telefone)');

        $csv = $this->as($fx)->get(route('dashboard.clientes.recuperar', ['lista' => 'sem_proxima', 'formato' => 'csv']))
            ->assertOk()->streamedContent();
        $lines = array_values(array_filter(explode("\n", trim(substr($csv, 3)))));
        $this->assertStringStartsWith('Cliente;Telefone;"Última visita"', $lines[0]);
        $this->assertCount(3, $lines);
    }

    public function test_registar_contacto_tira_da_lista(): void
    {
        $fx = $this->fixture();
        $c = $this->seedClients($fx);

        $this->as($fx)->postJson(route('dashboard.clientes.contacto', $c['regular']), [
            'channel' => 'whatsapp', 'reason' => 'em_risco', 'note' => 'Vai ver a agenda',
        ])->assertOk()->assertJson(['ok' => true, 'label' => 'Contactado · WhatsApp']);

        $this->assertDatabaseHas('client_contacts', [
            'client_id' => $c['regular']->id, 'channel' => 'whatsapp', 'reason' => 'em_risco',
            'note' => 'Vai ver a agenda', 'user_id' => $fx['admin']->id, 'organization_id' => $fx['org']->id,
        ]);

        $data = app(ClientesRetencaoService::class)->build([$fx['store']->id], $fx['org']->id, Carbon::now('Europe/Lisbon'));
        $this->assertNotContains($c['regular']->id, $data['em_risco']->pluck('client_id')->all());
        $this->assertSame(2, $data['contactados']['em_risco']);
    }

    public function test_validacao_e_permissoes(): void
    {
        $fx = $this->fixture();
        $c = $this->seedClients($fx);

        $this->as($fx)->postJson(route('dashboard.clientes.contacto', $c['regular']), ['channel' => 'pombo'])
            ->assertStatus(422);
        $this->as($fx)->getJson(route('dashboard.clientes.recuperar', ['lista' => 'outra']))
            ->assertStatus(422);

        // Receção: pode ver a lista e registar contactos (página inicial), mas não exportar.
        $rececao = $this->user($fx['org'], $fx['store'], 'Rita Receção', 'rececao-rt@test.test', User::ROLE_RECECAO);
        $this->as($fx, $rececao)->get(route('dashboard.clientes.recuperar', ['lista' => 'em_risco', 'formato' => 'csv']))->assertForbidden();
        // Prestador: nada.
        $tecnica = $this->user($fx['org'], $fx['store'], 'Bia Técnica', 'bia-rt@test.test', User::ROLE_PRESTADOR);
        $this->assertContains($this->as($fx, $tecnica)->postJson(route('dashboard.clientes.contacto', $c['regular']), ['channel' => 'telefone'])->status(), [302, 403]);
        $this->assertContains($this->as($fx, $tecnica)->get(route('dashboard.clientes.recuperar', ['lista' => 'em_risco']))->status(), [302, 403]);

        // Cliente de outra organização: não encontrado.
        $outraOrg = Organization::query()->create(['name' => 'Outra', 'slug' => 'outra', 'status' => 'active']);
        $outraLoja = Store::query()->create(['organization_id' => $outraOrg->id, 'name' => 'Outra loja', 'slug' => 'outra-loja']);
        $alheio = Client::query()->create(['store_id' => $outraLoja->id, 'organization_id' => $outraOrg->id, 'name' => 'Alheia', 'phone' => '913000000', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);
        $this->as($fx)->postJson(route('dashboard.clientes.contacto', $alheio), ['channel' => 'telefone'])->assertNotFound();
        $this->assertDatabaseMissing('client_contacts', ['client_id' => $alheio->id]);
    }
}
