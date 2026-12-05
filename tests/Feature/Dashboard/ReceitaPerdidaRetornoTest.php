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
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use App\Services\Dashboard\EquipaRetornoService;
use App\Services\Dashboard\MarcacoesDashboardService;
use App\Services\Dashboard\ReceitaPerdidaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Passo 3: receita perdida (Financeiro) e retorno dos clientes novos por técnica (Equipa). */
class ReceitaPerdidaRetornoTest extends TestCase
{
    use RefreshDatabase;

    private int $phoneSeq = 100;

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
        $org = Organization::query()->create(['name' => 'Org P3', 'slug' => 'org-p3', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja P3', 'slug' => 'loja-p3']);
        $category = Category::query()->create(['store_id' => $store->id, 'name' => 'Unhas', 'sort_order' => 1]);
        $service = Service::query()->create([
            'store_id' => $store->id, 'category_id' => $category->id, 'name' => 'Verniz Gel',
            'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $admin = $this->user($org, $store, 'Ana Admin', 'admin-p3@test.test', User::ROLE_ADMIN);
        $t1 = $this->user($org, $store, 'Inês Técnica', 'ines-p3@test.test', User::ROLE_PRESTADOR);
        $t2 = $this->user($org, $store, 'Joana Técnica', 'joana-p3@test.test', User::ROLE_PRESTADOR);

        return compact('org', 'store', 'service', 'admin', 't1', 't2');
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
            'phone' => '912000'.(++$this->phoneSeq), 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    private function marcacao(array $fx, Client $client, string $when, string $status, ?User $user = null, array $extra = [], ?float $deposit = null): CalendarEvent
    {
        $start = Carbon::parse($when, 'Europe/Lisbon')->utc();
        $event = CalendarEvent::query()->create(array_merge([
            'store_id' => $fx['store']->id, 'client_id' => $client->id, 'user_id' => ($user ?? $fx['admin'])->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => 'agenda',
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ], $extra));
        CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $fx['service']->id, 'duration' => 60, 'price' => 30, 'sort_order' => 0,
        ]);
        if ($deposit !== null) {
            Booking::query()->create([
                'store_id' => $fx['store']->id, 'public_id' => (string) Str::ulid(), 'calendar_event_id' => $event->id,
                'client_id' => $client->id, 'total_price' => 30, 'paid_amount' => $deposit, 'remaining_amount' => 30 - $deposit,
                'deposit_percent_used' => 0, 'payment_status' => Booking::PAYMENT_PAID, 'request_payload' => [],
            ]);
        }

        return $event;
    }

    private function period(string $periodo, ?string $desde = null, ?string $ate = null): array
    {
        return app(MarcacoesDashboardService::class)->resolvePeriod($periodo, $desde, $ate, Carbon::now('Europe/Lisbon')->startOfDay());
    }

    public function test_receita_perdida_por_grupo_com_sinais_retidos(): void
    {
        $fx = $this->fixture();
        $c = $this->client($fx, 'Cliente Um');
        $this->marcacao($fx, $c, '2026-11-02 10:00', CalendarEvent::STATUS_COMPLETO);                       // não conta
        $this->marcacao($fx, $c, '2026-11-03 10:00', CalendarEvent::STATUS_FALTOU);                         // 30
        $this->marcacao($fx, $c, '2026-11-04 10:00', CalendarEvent::STATUS_FALTOU, null, [], 10);           // 30 − 10 retido
        $this->marcacao($fx, $c, '2026-11-05 10:00', CalendarEvent::STATUS_CANCELADO, null, ['avisou_dentro_prazo' => false]); // 30
        $this->marcacao($fx, $c, '2026-11-06 10:00', CalendarEvent::STATUS_CANCELADO, null, ['avisou_dentro_prazo' => true], 10); // 30, sinal vira crédito
        $this->marcacao($fx, $c, '2026-11-07 10:00', CalendarEvent::STATUS_CANCELADO);                      // 30, sem registo do prazo
        $this->marcacao($fx, $c, '2026-11-09 10:00', CalendarEvent::STATUS_ANULADO);                        // não conta
        $this->marcacao($fx, $c, '2026-10-03 10:00', CalendarEvent::STATUS_FALTOU);                         // mês anterior: 30

        $rp = app(ReceitaPerdidaService::class)->build([$fx['store']->id], $this->period('mes'), Carbon::now('Europe/Lisbon'), 30.0);

        $this->assertSame(140.0, $rp['total']);
        $this->assertSame(10.0, $rp['retido']);
        $this->assertSame(5, $rp['qtd']);
        $this->assertSame(['qtd' => 2, 'valor' => 60.0, 'retido' => 10.0, 'perdido' => 50.0], $rp['grupos']['faltas']);
        $this->assertSame(30.0, $rp['grupos']['fora_prazo']['perdido']);
        $this->assertSame(['qtd' => 1, 'valor' => 30.0, 'retido' => 0.0, 'perdido' => 30.0], $rp['grupos']['com_aviso']);
        $this->assertSame(1, $rp['grupos']['sem_info']['qtd']);
        $this->assertSame(366.7, $rp['variacao']); // 140 vs 30 até ao mesmo ponto de outubro
        $this->assertSame(round(140 / (30 + 150) * 100, 1), $rp['pct_marcado']);

        $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.financeiro', ['periodo' => 'mes']))
            ->assertOk()
            ->assertSee('Receita perdida')
            ->assertSee('Canceladas fora do prazo')
            ->assertSee('data-dd-metrica="faltas"', false)
            ->assertSee('10,00 € de sinais ficaram na loja', false)
            ->assertSee('data-dd-metrica="canceladas_fora_prazo"', false);

        // Cada linha abre exatamente o seu grupo.
        foreach (['faltas' => 'faltas', 'canceladas_fora_prazo' => 'fora_prazo', 'canceladas_com_aviso' => 'com_aviso', 'canceladas_sem_info' => 'sem_info'] as $metrica => $grupo) {
            $total = $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
                ->get(route('dashboard.detalhe.marcacoes', ['metrica' => $metrica, 'desde' => '2026-11-01', 'ate' => '2026-11-30']))
                ->assertOk()->viewData('total');
            $this->assertSame($rp['grupos'][$grupo]['qtd'], $total, $metrica);
        }
    }

    public function test_retorno_dos_novos_por_tecnica(): void
    {
        $fx = $this->fixture();
        [$t1, $t2] = [$fx['t1'], $fx['t2']];
        $ok = CalendarEvent::STATUS_COMPLETO;

        $c1 = $this->client($fx, 'C1');
        $this->marcacao($fx, $c1, '2026-08-05 10:00', $ok, $t1);
        $this->marcacao($fx, $c1, '2026-08-26 10:00', $ok, $t1);              // voltou, mesma técnica
        $c2 = $this->client($fx, 'C2');
        $this->marcacao($fx, $c2, '2026-08-10 10:00', $ok, $t1);
        $this->marcacao($fx, $c2, '2026-08-10 11:00', $ok, $t2);              // mesmo dia: não é regresso
        $this->marcacao($fx, $c2, '2026-08-20 10:00', $ok, $t2);              // voltou, outra técnica
        $c3 = $this->client($fx, 'C3');
        $this->marcacao($fx, $c3, '2026-08-12 10:00', $ok, $t1);
        $this->marcacao($fx, $c3, '2026-11-01 10:00', $ok, $t1);              // > 60 dias: não conta
        $c4 = $this->client($fx, 'C4');
        $this->marcacao($fx, $c4, '2026-08-15 10:00', $ok, $t2);              // não voltou
        $c5 = $this->client($fx, 'C5');
        $this->marcacao($fx, $c5, '2026-07-10 10:00', $ok, $t1);              // não é nova em agosto
        $this->marcacao($fx, $c5, '2026-08-08 10:00', $ok, $t1);
        $c6 = $this->client($fx, 'C6');
        $this->marcacao($fx, $c6, '2026-08-20 10:00', CalendarEvent::STATUS_FALTOU, $t1); // falta não é visita
        $this->marcacao($fx, $c6, '2026-08-22 10:00', $ok, $t2);
        $this->marcacao($fx, $c6, '2026-09-10 10:00', $ok, $t1);              // voltou

        $ago = app(EquipaRetornoService::class)->build([$fx['store']->id], $this->period('intervalo', '2026-08-01', '2026-08-31'), Carbon::now('Europe/Lisbon'));
        $rows = collect($ago['rows'])->keyBy('nome');

        $this->assertSame(['novas' => 3, 'voltaram' => 2, 'mesma' => 1, 'aguardar' => 0, 'taxa' => 67, 'pct_mesma' => 50], collect($rows['Inês Técnica'])->only(['novas', 'voltaram', 'mesma', 'aguardar', 'taxa', 'pct_mesma'])->all());
        $this->assertSame(['novas' => 2, 'voltaram' => 1, 'taxa' => 50], collect($rows['Joana Técnica'])->only(['novas', 'voltaram', 'taxa'])->all());
        $this->assertSame(5, $ago['total']['novas']);
        $this->assertSame(60, $ago['total']['taxa']);

        // Período recente: quem ainda não voltou fica "a aguardar"; marcação futura já conta como regresso.
        $c7 = $this->client($fx, 'C7');
        $this->marcacao($fx, $c7, '2026-11-02 10:00', $ok, $t1);
        $c8 = $this->client($fx, 'C8');
        $this->marcacao($fx, $c8, '2026-11-03 10:00', $ok, $t2);
        $this->marcacao($fx, $c8, '2026-11-20 10:00', CalendarEvent::STATUS_AGENDADO, $t2);
        $c9 = $this->client($fx, 'C9');
        $this->marcacao($fx, $c9, '2026-11-25 10:00', CalendarEvent::STATUS_AGENDADO, $t1); // 1.ª ainda não aconteceu: não conta

        $nov = collect(app(EquipaRetornoService::class)->build([$fx['store']->id], $this->period('mes'), Carbon::now('Europe/Lisbon'))['rows'])->keyBy('nome');
        $this->assertSame(['novas' => 1, 'aguardar' => 1, 'taxa' => null], collect($nov['Inês Técnica'])->only(['novas', 'aguardar', 'taxa'])->all());
        $this->assertSame(['novas' => 1, 'voltaram' => 1, 'mesma' => 1, 'taxa' => 100], collect($nov['Joana Técnica'])->only(['novas', 'voltaram', 'mesma', 'taxa'])->all());

        $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->get(route('dashboard.equipa', ['periodo' => 'intervalo', 'desde' => '2026-08-01', 'ate' => '2026-08-31']))
            ->assertOk()
            ->assertSee('Retorno dos clientes novos')
            ->assertSee('Inês Técnica')
            ->assertSee('67%');
    }
}
