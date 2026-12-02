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
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarcacoesCanalTest extends TestCase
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

    public function test_dashboard_marcacoes_mostra_agenda_vs_booking_por_periodo(): void
    {
        $org = Organization::query()->create(['name' => 'Org Canal', 'slug' => 'org-canal', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Canal', 'slug' => 'loja-canal']);
        $admin = User::query()->create([
            'name' => 'Admin Canal', 'email' => 'admin-canal@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $store->id, 'name' => 'Admin Canal', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$store->id]);
        $client = Client::query()->create(['store_id' => $store->id, 'name' => 'Cliente Canal', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);

        $mk = function (string $when, ?string $source, string $status = CalendarEvent::STATUS_CONFIRMADO) use ($store, $client, $admin): CalendarEvent {
            $start = Carbon::parse($when, 'Europe/Lisbon')->utc();

            return CalendarEvent::query()->create([
                'store_id' => $store->id, 'client_id' => $client->id, 'user_id' => $admin->id,
                'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => $source,
                'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addMinutes(30),
            ]);
        };

        // Hoje: 3 pela agenda, 1 online e 1 com reserva do booking (sem origem gravada) → 60% / 40%.
        $mk('2026-11-10 14:00', 'agenda');
        $mk('2026-11-10 15:00', 'agenda');
        $mk('2026-11-10 16:00', null);
        $mk('2026-11-10 17:00', 'online');
        $comReserva = $mk('2026-11-10 18:00', null);
        Booking::query()->create([
            'store_id' => $store->id, 'public_id' => (string) Str::ulid(), 'calendar_event_id' => $comReserva->id,
            'client_id' => $client->id, 'total_price' => 20, 'paid_amount' => 0, 'remaining_amount' => 20,
            'deposit_percent_used' => 0, 'payment_status' => Booking::PAYMENT_PAID, 'request_payload' => [],
        ]);
        // Cancelada não conta.
        $mk('2026-11-10 19:00', 'online', CalendarEvent::STATUS_CANCELADO);
        // Amanhã: 1 online → 0% / 100%.
        $mk('2026-11-11 10:00', 'online');

        $response = $this->actingAs($admin)
            ->withSession([SetCurrentStore::SESSION_KEY => $store->id])
            ->get(route('dashboard.marcacoes'))
            ->assertOk()
            ->assertSee('Agenda vs Booking');

        $canal = $response->viewData('canalPorPeriodo');
        $this->assertSame(['agenda' => 3, 'booking' => 2, 'total' => 5, 'pct_agenda' => 60, 'pct_booking' => 40], $canal['hoje']);
        $this->assertSame(['agenda' => 0, 'booking' => 1, 'total' => 1, 'pct_agenda' => 0, 'pct_booking' => 100], $canal['amanha']);
        $this->assertSame(6, $canal['mes']['total']);
        $this->assertSame(3, $canal['mes']['booking']);

        // Outros períodos: meses anteriores e anos completos.
        $outros = $response->viewData('canalOutrosPeriodos');
        $this->assertSame('Outubro 2026', $outros['m-2026-10']);
        $this->assertArrayHasKey('m-2025-11', $outros);
        $this->assertSame('Ano 2026', $outros['ano-2026']);
        $this->assertSame(6, $canal['ano-2026']['total']);
        $this->assertSame(0, $canal['ano-2025']['total']);
        $this->assertSame(0, $canal['m-2026-10']['total']);
    }
}
