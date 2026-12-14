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
use App\Services\DepositRequirementService;
use App\Services\FaltasHistoricoService as FH;
use App\Support\DepositPolicy;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Dashboard Clientes → «Faltas e pré-pagamento» e histórico por cliente (modal «Situação no booking»).
 * O «agora» do histórico tem de bater com o badge da receção (standingForClient).
 */
class FaltasHistoricoTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Store $store;

    private Service $service;

    private User $admin;

    private int $phoneSeq = 300;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:00:00', 'UTC'));

        $this->org = Organization::query()->create(['name' => 'Org FH', 'slug' => 'org-fh', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $this->org->id, 'name' => 'Loja FH', 'slug' => 'loja-fh', 'timezone' => 'Europe/Lisbon']);
        $category = Category::query()->create(['store_id' => $this->store->id, 'name' => 'Cat', 'sort_order' => 1]);
        $this->service = Service::query()->create([
            'store_id' => $this->store->id, 'category_id' => $category->id, 'name' => 'Manicure',
            'duration' => 60, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $this->admin = User::query()->create([
            'name' => 'Admin FH', 'email' => 'admin-fh@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $this->org->id,
        ]);
        Agent::query()->create(['user_id' => $this->admin->id, 'store_id' => $this->store->id, 'name' => 'Admin FH', 'status' => Agent::STATUS_ACTIVE]);
        $this->admin->stores()->sync([$this->store->id]);

        DepositPolicy::setForStore([
            'agenda_enabled' => true,
            'booking_enabled' => true,
            'tiers' => [['up_to' => null, 'mode' => 'percent', 'value' => 20]],
            'who_pays' => DepositPolicy::WHO_RULES,
            'rules_count_from' => '2024-01-01',
        ], $this->store->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function cliente(string $name): Client
    {
        return Client::query()->create([
            'organization_id' => $this->org->id, 'store_id' => $this->store->id, 'name' => $name,
            'phone' => '912000'.(++$this->phoneSeq), 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    private function marcacao(Client $client, string $status, string $startUtc, array $extra = []): CalendarEvent
    {
        $start = Carbon::parse($startUtc, 'UTC');
        $event = CalendarEvent::query()->create(array_merge([
            'store_id' => $this->store->id, 'client_id' => $client->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => $status, 'title' => 'Marcação', 'service_id' => $this->service->id,
            'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ], $extra));
        CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $this->service->id, 'duration' => 60, 'price' => 30, 'sort_order' => 0,
        ]);

        return $event;
    }

    /** Paga a 100% no booking (anula as faltas anteriores quando concluída e começada). */
    private function payFull(Client $client, CalendarEvent $event): void
    {
        Booking::query()->create([
            'store_id' => $this->store->id, 'public_id' => (string) Str::ulid(), 'total_price' => 30, 'paid_amount' => 30,
            'remaining_amount' => 0, 'deposit_percent_used' => 100, 'payment_status' => Booking::PAYMENT_PAID,
            'calendar_event_id' => $event->id, 'client_id' => $client->id, 'request_payload' => [],
        ]);
        Sale::query()->create([
            'store_id' => $this->store->id, 'calendar_event_id' => $event->id, 'client_id' => $client->id,
            'numero_fatura' => 'FR PRE/'.$event->id, 'data_emissao' => now()->toDateString(),
            'total' => 30, 'valor_pago' => 30, 'payment_method' => Sale::PAYMENT_CARTAO,
            'scope' => Sale::SCOPE_BOOKING_RESERVA, 'status' => Sale::STATUS_PAGO, 'issue_without_fiscal_id' => true,
        ]);
    }

    private function row(Client $client): array
    {
        return app(FH::class)->clientsWithIncidents($this->org->id, $this->store->id)
            ->first(fn ($r) => $r['client']->id === $client->id);
    }

    private function assertMatchesStanding(Client $client, array $row): void
    {
        $standing = app(DepositRequirementService::class)->standingForClient($client, $this->store->id);
        $this->assertSame($standing['level'] ?? FH::LEVEL_NONE, $row['level'], 'O histórico tem de bater com o badge da receção.');
        $this->assertSame((int) $standing['incidents'], (int) $row['counted']);
    }

    public function test_entra_em_pre_pagamento_e_paga_tudo_e_falta_antiga_ja_expirou(): void
    {
        $c = $this->cliente('Fátima Faltas');
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2025-08-01 10:00:00'); // saiu da janela de 12 meses a 01/08/2026
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $this->marcacao($c, CalendarEvent::STATUS_CANCELADO, '2026-10-01 10:00:00', ['avisou_dentro_prazo' => false]);

        $row = $this->row($c);
        $this->assertSame(FH::LEVEL_FULL, $row['level']);
        $this->assertSame(2, $row['counted']);
        $this->assertTrue($row['level_since']->equalTo(Carbon::parse('2026-10-01 10:00:00', 'UTC')));
        $this->assertTrue($row['next_expiry']->equalTo(Carbon::parse('2027-09-01 10:00:00', 'UTC')));
        $this->assertMatchesStanding($c, $row);

        $kinds = array_column($row['entries'], 'kind');
        $this->assertSame(['incident', 'expired', 'incident', 'incident'], $kinds);
        $this->assertSame([FH::LEVEL_DEPOSIT, FH::LEVEL_NONE, FH::LEVEL_DEPOSIT, FH::LEVEL_FULL], array_column($row['entries'], 'level_after'));
    }

    public function test_marcacao_paga_a_100_anula_e_fica_em_ja_passaram(): void
    {
        $c = $this->cliente('Rosa Recuperou');
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2026-10-01 10:00:00');
        $paid = $this->marcacao($c, CalendarEvent::STATUS_COMPLETO, '2026-11-01 10:00:00');
        $this->payFull($c, $paid);

        $row = $this->row($c);
        $this->assertSame(FH::LEVEL_NONE, $row['level']);
        $this->assertSame(FH::LEVEL_FULL, $row['max_level']);
        $this->assertSame('reset', $row['exit_reason']);
        $this->assertTrue($row['exited_at']->equalTo(Carbon::parse('2026-11-01 10:00:00', 'UTC')));
        $this->assertMatchesStanding($c, $row);

        // Uma falta depois volta a contar.
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2026-11-20 10:00:00');
        $row = $this->row($c);
        $this->assertSame(FH::LEVEL_DEPOSIT, $row['level']);
        $this->assertSame(1, $row['counted']);
        $this->assertMatchesStanding($c, $row);
    }

    public function test_falta_anulada_e_cancelamento_futuro(): void
    {
        $c = $this->cliente('Ana Anulada');
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00', [
            'incident_waived_at' => now(), 'incident_waived_reason' => 'Doença', 'incident_waived_by_user_id' => $this->admin->id,
        ]);
        // Cancelou fora do prazo uma marcação de amanhã: já conta hoje.
        $this->marcacao($c, CalendarEvent::STATUS_CANCELADO, '2026-12-08 10:00:00', ['avisou_dentro_prazo' => false]);

        $row = $this->row($c);
        $this->assertSame(FH::LEVEL_DEPOSIT, $row['level']);
        $this->assertSame(1, $row['counted']);
        $this->assertSame(['waived', 'incident'], array_column($row['entries'], 'kind'));
        $this->assertMatchesStanding($c, $row);
    }

    public function test_faltas_antes_da_data_de_inicio_da_contagem_nao_contam(): void
    {
        $policy = DepositPolicy::forStore($this->store->id);
        $policy['rules_count_from'] = '2026-09-15';
        DepositPolicy::setForStore($policy, $this->store->id);

        $c = $this->cliente('Clara Contagem');
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2026-10-01 10:00:00');

        $row = $this->row($c);
        $this->assertSame(['before_count', 'incident'], array_column($row['entries'], 'kind'));
        $this->assertSame(FH::LEVEL_DEPOSIT, $row['level']);
        $this->assertMatchesStanding($c, $row);
    }

    public function test_dashboard_e_modal_mostram_a_situacao(): void
    {
        $c = $this->cliente('Paula Paga Tudo');
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $this->marcacao($c, CalendarEvent::STATUS_FALTOU, '2026-10-01 10:00:00');
        $r = $this->cliente('Rita Recuperou');
        $this->marcacao($r, CalendarEvent::STATUS_FALTOU, '2026-09-01 10:00:00');
        $paid = $this->marcacao($r, CalendarEvent::STATUS_COMPLETO, '2026-11-01 10:00:00');
        $this->payFull($r, $paid);

        $as = fn () => $this->actingAs($this->admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id]);

        $as()->get(route('dashboard.clientes', ['periodo' => 'mes']))
            ->assertOk()
            ->assertSee('Faltas e pré-pagamento')
            ->assertSee('Paula Paga Tudo')
            ->assertSee('Rita Recuperou')
            ->assertSee('Pagou tudo e compareceu')
            ->assertSee(route('clientes.faltas-historico', $c), false);

        $as()->get(route('clientes.faltas-historico', $c))
            ->assertOk()
            ->assertSee('Ao marcar online, paga a totalidade antecipadamente por causa das faltas.')
            ->assertSee('Faltou')
            ->assertSee('Passa a: Paga tudo')
            ->assertSee('Manicure');

        $as()->get(route('clientes.faltas-historico', $r))
            ->assertOk()
            ->assertSee('Compareceu e pagou tudo antecipadamente: anulou 1 falta')
            ->assertSee('Volta ao normal')
            ->assertSee('Marcações online pagas')
            ->assertSee('pagamento total');

    }
}
