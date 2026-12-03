<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Services\Dashboard\ClientesRetencaoService;
use App\Services\Dashboard\ParaFazerHojeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** "Para fazer hoje" (serviço guardado, sem uso nas páginas), "Clientes a recuperar" na receção e resultado dos contactos. */
class ParaFazerHojeTest extends TestCase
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
        $org = Organization::query()->create(['name' => 'Org PFH', 'slug' => 'org-pfh', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja PFH', 'slug' => 'loja-pfh']);
        $category = Category::query()->create(['store_id' => $store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $service = Service::query()->create([
            'store_id' => $store->id, 'category_id' => $category->id, 'name' => 'Verniz Gel',
            'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $admin = $this->user($org, $store, 'Ana Admin', 'admin-pfh@test.test', User::ROLE_ADMIN);
        $rececao = $this->user($org, $store, 'Rita Receção', 'rececao-pfh@test.test', User::ROLE_RECECAO);
        $tecnica = $this->user($org, $store, 'Inês Técnica', 'ines-pfh@test.test', User::ROLE_PRESTADOR);

        return compact('org', 'store', 'service', 'admin', 'rececao', 'tecnica');
    }

    private function user(Organization $org, Store $store, string $name, string $email, string $role): User
    {
        $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => Hash::make('password'), 'role' => $role, 'organization_id' => $org->id]);
        Agent::query()->create(['user_id' => $user->id, 'store_id' => $store->id, 'name' => $name, 'status' => Agent::STATUS_ACTIVE]);
        $user->stores()->sync([$store->id]);

        return $user;
    }

    private function client(array $fx, string $name, ?string $birth = null): Client
    {
        return Client::query()->create([
            'store_id' => $fx['store']->id, 'organization_id' => $fx['org']->id, 'name' => $name, 'birth_date' => $birth,
            'phone' => '91300'.str_pad((string) (++$this->seq), 4, '0', STR_PAD_LEFT), 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    private function marcacao(array $fx, Client $client, string $when, string $status, ?string $createdAt = null): CalendarEvent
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
        if ($createdAt !== null) {
            DB::table('calendar_events')->where('id', $event->id)->update(['created_at' => Carbon::parse($createdAt, 'Europe/Lisbon')->utc()]);
        }

        return $event;
    }

    private function seedLists(array $fx): array
    {
        $ana = $this->client($fx, 'Ana Amanhã');
        $this->marcacao($fx, $ana, '2026-11-11 10:00', CalendarEvent::STATUS_AGENDADO);   // confirmar
        $bia = $this->client($fx, 'Bia Confirmada');
        $this->marcacao($fx, $bia, '2026-11-11 11:00', CalendarEvent::STATUS_CONFIRMADO); // já confirmada
        $cat = $this->client($fx, 'Catarina Notificada');
        $this->marcacao($fx, $cat, '2026-11-11 15:00', CalendarEvent::STATUS_NOTIFICADO); // confirmar
        $this->marcacao($fx, $cat, '2026-11-10 15:00', CalendarEvent::STATUS_AGENDADO);   // hoje: não

        $dina = $this->client($fx, 'Dina Devedora', '1990-11-12');                         // anos daqui a 2 dias
        $this->marcacao($fx, $dina, '2026-11-09 10:00', CalendarEvent::STATUS_CONFIRMADO); // por pagar 30 €
        $paga = $this->marcacao($fx, $dina, '2026-11-08 10:00', CalendarEvent::STATUS_COMPLETO);
        Sale::query()->create([
            'store_id' => $fx['store']->id, 'calendar_event_id' => $paga->id, 'client_id' => $dina->id,
            'numero_fatura' => 'FR PFH/1', 'data_emissao' => Carbon::parse('2026-11-08'), 'total' => 30, 'valor_pago' => 30,
            'payment_method' => Sale::PAYMENT_MBWAY, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO, 'status' => Sale::STATUS_PAGO,
            'invoice_status' => Sale::INVOICE_STATUS_FATURADO,
        ]);
        $this->marcacao($fx, $dina, '2026-11-07 10:00', CalendarEvent::STATUS_FALTOU);    // falta: não
        $this->marcacao($fx, $dina, '2026-09-01 10:00', CalendarEvent::STATUS_CONFIRMADO); // > 30 dias: não

        $eva = $this->client($fx, 'Eva Longe', '1985-11-20');                              // 10 dias: não
        $this->marcacao($fx, $eva, '2026-10-01 10:00', CalendarEvent::STATUS_COMPLETO);
        $this->client($fx, 'Filipa Sem Visitas', '1992-11-10');                            // sem marcações: não

        return compact('ana', 'cat', 'dina');
    }

    public function test_listas_do_para_fazer_hoje(): void
    {
        $fx = $this->fixture();
        $c = $this->seedLists($fx);

        $data = app(ParaFazerHojeService::class)->build([$fx['store']->id], $fx['org']->id, Carbon::now('Europe/Lisbon'));

        $this->assertSame(2, $data['confirmar']['total']);
        $this->assertSame(['10:00', '15:00'], $data['confirmar']['rows']->pluck('hora')->all());
        $this->assertStringContainsString(rawurlencode('marcação de amanhã às 10:00'), $data['confirmar']['rows'][0]->whatsapp_url);

        $this->assertSame(1, $data['por_pagar']['total']);
        $this->assertSame(30.0, $data['por_pagar']['valor']);
        $this->assertSame($c['dina']->id, $data['por_pagar']['rows'][0]->client_id);

        $this->assertSame(['Dina Devedora'], $data['aniversarios']['rows']->pluck('cliente')->all());
        $this->assertSame(2, $data['aniversarios']['rows'][0]->dias);
        $this->assertStringStartsWith('Qui', $data['aniversarios']['rows'][0]->quando);
    }

    public function test_rececao_ve_clientes_a_recuperar_sem_csv(): void
    {
        $fx = $this->fixture();
        $this->seedLists($fx);
        // Cliente em risco: visitas de 21 em 21 dias, a última há 69.
        $rita = $this->client($fx, 'Rita Regular');
        foreach (['2026-07-01', '2026-07-22', '2026-08-12', '2026-09-02'] as $d) {
            $this->marcacao($fx, $rita, $d.' 10:00', CalendarEvent::STATUS_COMPLETO);
        }

        $as = fn () => $this->actingAs($fx['rececao'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id]);

        $html = (string) $as()->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Resumo da loja')
            ->assertDontSee('Para fazer hoje') // retirado (dez. 2026)
            ->assertSee('Clientes a recuperar')
            ->assertSee('Rita Regular')
            ->getContent();
        $this->assertStringNotContainsString('30,00 €', $html);
        $this->assertStringNotContainsString('formato=csv', $html);

        $as()->get(route('dashboard.clientes.recuperar', ['lista' => 'em_risco']))
            ->assertOk()->assertSee('Rita Regular')->assertDontSee('Exportar CSV');
        $as()->get(route('dashboard.clientes.recuperar', ['lista' => 'em_risco', 'formato' => 'csv']))->assertForbidden();
        $as()->postJson(route('dashboard.clientes.contacto', $rita), ['channel' => 'telefone', 'reason' => 'em_risco'])
            ->assertOk();
        $this->assertDatabaseHas('client_contacts', ['client_id' => $rita->id, 'user_id' => $fx['rececao']->id]);

        // O resto dos dashboards continua fechado à receção.
        $this->assertContains($as()->get(route('dashboard.clientes'))->status(), [302, 403]);
        $this->assertContains($as()->get(route('dashboard.detalhe.marcacoes', ['metrica' => 'faltas', 'desde' => '2026-11-01', 'ate' => '2026-11-30']))->status(), [302, 403]);
    }

    public function test_prestador_nao_ve_listas(): void
    {
        $fx = $this->fixture();
        $this->seedLists($fx);

        $this->actingAs($fx['tecnica'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Clientes a recuperar');

        $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Para fazer hoje'); // retirado (dez. 2026)
    }

    public function test_resultado_dos_contactos(): void
    {
        $fx = $this->fixture();
        $now = Carbon::now('Europe/Lisbon');
        $contact = fn (Client $c, string $channel, string $at) => ClientContact::query()->create([
            'organization_id' => $fx['org']->id, 'store_id' => $fx['store']->id, 'client_id' => $c->id,
            'user_id' => $fx['admin']->id, 'channel' => $channel, 'contacted_at' => Carbon::parse($at, 'Europe/Lisbon')->utc(),
        ]);

        $a = $this->client($fx, 'A');                                   // telefone → marcou 3 dias depois
        $contact($a, 'telefone', '2026-10-20 10:00');
        $this->marcacao($fx, $a, '2026-11-05 10:00', CalendarEvent::STATUS_COMPLETO, '2026-10-23 12:00');
        $b = $this->client($fx, 'B');                                   // whatsapp → marcou 20 dias depois: não conta
        $contact($b, 'whatsapp', '2026-10-15 10:00');
        $this->marcacao($fx, $b, '2026-11-20 10:00', CalendarEvent::STATUS_AGENDADO, '2026-11-04 12:00');
        $c = $this->client($fx, 'C');                                   // whatsapp há 3 dias, ainda sem marcação → a aguardar
        $contact($c, 'whatsapp', '2026-11-07 10:00');
        $d = $this->client($fx, 'D');                                   // telefone 2× (conta uma vez) → marcou
        $contact($d, 'telefone', '2026-10-25 10:00');
        $contact($d, 'telefone', '2026-10-26 10:00');
        $this->marcacao($fx, $d, '2026-11-12 10:00', CalendarEvent::STATUS_AGENDADO, '2026-10-27 09:00');
        $e = $this->client($fx, 'E');                                   // fora dos 30 dias
        $contact($e, 'telefone', '2026-09-01 10:00');

        $r = app(ClientesRetencaoService::class)->contactResults([$fx['store']->id], $fx['org']->id, $now);

        // Taxa = marcaram ÷ contactados (2 ÷ 4), igual à parte verde da barra.
        $this->assertSame(['contactados' => 4, 'marcaram' => 2, 'aguardar' => 1, 'taxa' => 50], collect($r)->except('canais')->all());
        $this->assertSame(100, $r['canais']['telefone']['taxa']);
        $this->assertSame(0, $r['canais']['whatsapp']['taxa']);
        $this->assertSame(1, $r['canais']['whatsapp']['aguardar']);
    }
}
