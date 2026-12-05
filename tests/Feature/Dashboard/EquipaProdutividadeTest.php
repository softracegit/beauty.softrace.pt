<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Services\Dashboard\EquipaProdutividadeService;
use App\Services\Dashboard\MarcacoesDashboardService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Passo 4: receita por hora e taxa de rebooking por técnica (dashboard Equipa). */
class EquipaProdutividadeTest extends TestCase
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
        $org = Organization::query()->create(['name' => 'Org P4', 'slug' => 'org-p4', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja P4', 'slug' => 'loja-p4']);
        $admin = $this->user($org, $store, 'Ana Admin', 'admin-p4@test.test', User::ROLE_ADMIN);
        $t1 = $this->user($org, $store, 'Inês Técnica', 'ines-p4@test.test', User::ROLE_PRESTADOR);
        $t2 = $this->user($org, $store, 'Joana Técnica', 'joana-p4@test.test', User::ROLE_PRESTADOR);

        return compact('org', 'store', 'admin', 't1', 't2');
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
            'phone' => '91200'.str_pad((string) (++$this->seq), 4, '0', STR_PAD_LEFT), 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    private function marcacao(array $fx, Client $client, User $user, string $when, int $minutes, string $status, ?string $createdAt = null): CalendarEvent
    {
        $start = Carbon::parse($when, 'Europe/Lisbon')->utc();
        $event = CalendarEvent::query()->create([
            'store_id' => $fx['store']->id, 'client_id' => $client->id, 'user_id' => $user->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => 'agenda',
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addMinutes($minutes),
        ]);
        DB::table('calendar_events')->where('id', $event->id)->update([
            'created_at' => Carbon::parse($createdAt ?? $when, 'Europe/Lisbon')->subDays($createdAt ? 0 : 7)->utc(),
        ]);

        return $event;
    }

    private function sale(array $fx, CalendarEvent $event, float $total, string $status = Sale::STATUS_PAGO): void
    {
        Sale::query()->create([
            'store_id' => $fx['store']->id, 'calendar_event_id' => $event->id, 'client_id' => $event->client_id,
            'numero_fatura' => 'FR P4/'.(++$this->seq), 'data_emissao' => $event->start_at->copy()->startOfDay(),
            'total' => $total, 'valor_pago' => $total, 'payment_method' => Sale::PAYMENT_MBWAY,
            'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO, 'status' => $status, 'invoice_status' => Sale::INVOICE_STATUS_FATURADO,
        ]);
    }

    private function period(string $periodo, ?string $desde = null, ?string $ate = null): array
    {
        return app(MarcacoesDashboardService::class)->resolvePeriod($periodo, $desde, $ate, Carbon::now('Europe/Lisbon')->startOfDay());
    }

    public function test_receita_por_hora_e_rebooking_por_tecnica(): void
    {
        $fx = $this->fixture();
        [$t1, $t2] = [$fx['t1'], $fx['t2']];
        $ok = CalendarEvent::STATUS_COMPLETO;

        $a = $this->client($fx, 'A');
        $e1 = $this->marcacao($fx, $a, $t1, '2026-11-02 10:00', 60, $ok);
        $this->sale($fx, $e1, 40);
        $this->marcacao($fx, $a, $t1, '2026-11-20 10:00', 60, CalendarEvent::STATUS_AGENDADO, '2026-11-02 15:00'); // marcou ao sair → rebooking

        $b = $this->client($fx, 'B');
        $e2 = $this->marcacao($fx, $b, $t1, '2026-11-03 10:00', 30, $ok);
        $this->sale($fx, $e2, 20);
        $this->marcacao($fx, $b, $t1, '2026-11-25 10:00', 60, CalendarEvent::STATUS_AGENDADO, '2026-11-05 12:00'); // marcou dias depois → não

        $c = $this->client($fx, 'C');
        $e3 = $this->marcacao($fx, $c, $t2, '2026-11-04 10:00', 60, $ok);
        $this->sale($fx, $e3, 30);
        $this->sale($fx, $e3, 100, Sale::STATUS_ANULADO);                     // venda anulada não conta

        $d = $this->client($fx, 'D');
        $this->marcacao($fx, $d, $t2, '2026-11-05 10:00', 60, CalendarEvent::STATUS_CONFIRMADO); // visita sem venda
        $this->marcacao($fx, $d, $t2, '2026-11-05 15:00', 60, CalendarEvent::STATUS_CONFIRMADO, '2026-11-05 11:00'); // mesmo dia: não é rebooking
        $this->marcacao($fx, $d, $t2, '2026-11-06 10:00', 60, CalendarEvent::STATUS_FALTOU, '2026-11-06 08:00'); // falta não é visita (marcada no próprio dia)

        $data = app(EquipaProdutividadeService::class)->build([$fx['store']->id], $this->period('mes'), Carbon::now('Europe/Lisbon'));
        $rows = collect($data['rows'])->keyBy('nome');

        $this->assertSame(['receita' => 60.0, 'minutos' => 90, 'receita_hora' => 40.0, 'visitas' => 2, 'rebooked' => 1, 'taxa_rebooking' => 50],
            collect($rows['Inês Técnica'])->only(['receita', 'minutos', 'receita_hora', 'visitas', 'rebooked', 'taxa_rebooking'])->all());
        $this->assertSame(['receita' => 30.0, 'minutos' => 60, 'receita_hora' => 30.0, 'visitas' => 3, 'rebooked' => 0, 'taxa_rebooking' => 0],
            collect($rows['Joana Técnica'])->only(['receita', 'minutos', 'receita_hora', 'visitas', 'rebooked', 'taxa_rebooking'])->all());
        $this->assertSame(90.0, $data['total']['receita']);
        $this->assertSame('Inês Técnica', $data['rows'][0]['nome']); // ordenado por faturado
        $this->assertNull($data['rebooking_desde']);

        $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.equipa', ['periodo' => 'mes']))
            ->assertOk()
            ->assertSee('Receita por hora e rebooking')
            ->assertSee('40 €')
            ->assertSee('50%');
    }

    public function test_rebooking_so_conta_desde_os_dados_nativos(): void
    {
        $fx = $this->fixture();
        $a = $this->client($fx, 'A');
        $this->marcacao($fx, $a, $fx['t1'], '2026-07-20 10:00', 60, CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, $a, $fx['t1'], '2026-08-10 10:00', 60, CalendarEvent::STATUS_COMPLETO, '2026-07-20 10:30');

        $jul = app(EquipaProdutividadeService::class)->build([$fx['store']->id], $this->period('intervalo', '2026-07-01', '2026-07-31'), Carbon::now('Europe/Lisbon'));
        $this->assertTrue($jul['rebooking_sem_dados']);
        $this->assertNull($jul['rows'][0]['taxa_rebooking']);

        $julAgo = app(EquipaProdutividadeService::class)->build([$fx['store']->id], $this->period('intervalo', '2026-07-01', '2026-08-31'), Carbon::now('Europe/Lisbon'));
        $this->assertSame('2026-08-01', $julAgo['rebooking_desde']->toDateString());
        $this->assertSame(1, $julAgo['total']['visitas']); // só a de agosto
    }
}
