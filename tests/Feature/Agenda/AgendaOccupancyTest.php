<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\BookingSlotHold;
use App\Models\CalendarEvent;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Seletor de hora do offcanvas: intervalos ocupados de um(a) prestador(a) num dia. */
class AgendaOccupancyTest extends TestCase
{
    use RefreshDatabase;

    private string $tz = 'Europe/Lisbon';

    private Store $store;

    private User $rececao;

    private User $ana;

    private User $bia;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-21 08:00:00', $this->tz)->utc());
        $org = Organization::query()->create(['name' => 'Org Ocup', 'slug' => 'org-ocup', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Ocup', 'slug' => 'loja-ocup', 'timezone' => $this->tz]);
        $this->rececao = User::query()->create([
            'name' => 'Receção', 'email' => 'rececao-ocup@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_RECECAO, 'organization_id' => $org->id,
        ]);
        $this->rececao->stores()->sync([$this->store->id]);
        $this->ana = $this->tecnica('Ana', $org->id);
        $this->bia = $this->tecnica('Bia', $org->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tecnica(string $name, int $orgId): User
    {
        $u = User::query()->create([
            'name' => $name, 'email' => strtolower($name).'-ocup@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_PRESTADOR, 'organization_id' => $orgId,
        ]);
        Agent::query()->create([
            'user_id' => $u->id, 'store_id' => $this->store->id, 'name' => $name,
            'status' => Agent::STATUS_ACTIVE, 'visible_in_agenda' => true, 'visible_in_booking' => true,
        ]);
        $u->stores()->sync([$this->store->id]);

        return $u;
    }

    private function event(User $u, string $from, string $to, array $extra = []): CalendarEvent
    {
        return CalendarEvent::query()->create($extra + [
            'store_id' => $this->store->id, 'user_id' => $u->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_CONFIRMADO, 'title' => 'M',
            'start_at' => $this->at('2026-10-21 '.$from), 'end_at' => $this->at('2026-10-21 '.$to),
        ]);
    }

    /** Hora de Lisboa no fuso da aplicação (como a agenda grava). */
    private function at(string $local): Carbon
    {
        return Carbon::parse($local, $this->tz)->setTimezone(config('app.timezone'));
    }

    private function asUser(User $u)
    {
        return $this->actingAs($u)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id]);
    }

    public function test_devolve_ocupacao_do_dia_sem_canceladas_nem_a_propria_marcacao(): void
    {
        $this->event($this->ana, '10:00', '11:00');
        $this->event($this->ana, '12:00', '12:30', ['event_type' => CalendarEvent::TYPE_TEMPO_PESSOAL]);
        $this->event($this->ana, '14:00', '15:00', ['status' => CalendarEvent::STATUS_CANCELADO]);
        $editing = $this->event($this->ana, '16:00', '17:00');
        $this->event($this->ana, '10:00', '11:00', ['start_at' => $this->at('2026-10-22 10:00'), 'end_at' => $this->at('2026-10-22 11:00')]);
        $this->event($this->bia, '09:00', '10:00');
        BookingSlotHold::query()->create([
            'store_id' => $this->store->id, 'public_id' => (string) Str::ulid(), 'session_token' => 'sessao-ocupacao-1234',
            'selected_user_id' => $this->ana->id, 'slot_date' => '2026-10-21',
            'slot_start_at' => Carbon::parse('2026-10-21 18:00', $this->tz)->utc(), 'slot_end_at' => Carbon::parse('2026-10-21 19:00', $this->tz)->utc(),
            'duration_minutes' => 60, 'agent_id_raw' => 'any', 'services_signature' => 'x', 'expires_at' => now()->addMinutes(6), 'meta' => [],
        ]);

        $res = $this->asUser($this->rececao)->getJson(route('agenda.occupancy', ['data' => '2026-10-21', 'user_id' => $this->ana->id, 'ignorar' => $editing->id]))
            ->assertOk();
        $rows = collect($res->json('intervals'))->map(fn ($r) => [
            Carbon::parse($r['start'])->setTimezone($this->tz)->format('H:i'),
            Carbon::parse($r['end'])->setTimezone($this->tz)->format('H:i'),
            $r['kind'],
        ])->sortBy(0)->values()->all();

        $this->assertSame([
            ['10:00', '11:00', 'marcacao'],
            ['12:00', '12:30', 'pausa'],
            ['18:00', '19:00', 'reserva_online'],
        ], $rows);
        $this->assertArrayNotHasKey('title', $res->json('intervals.0'));
    }

    public function test_prestadora_so_ve_a_sua_ocupacao(): void
    {
        $this->event($this->bia, '09:00', '10:00');
        $this->event($this->ana, '11:00', '12:00');

        $this->asUser($this->ana)->getJson(route('agenda.occupancy', ['data' => '2026-10-21', 'user_id' => $this->bia->id]))
            ->assertOk()->assertJsonCount(0, 'intervals');
        $this->asUser($this->ana)->getJson(route('agenda.occupancy', ['data' => '2026-10-21', 'user_id' => $this->ana->id]))
            ->assertOk()->assertJsonCount(1, 'intervals');
    }

    public function test_tecnica_de_outra_loja_usa_as_marcacoes_e_o_horario_dela(): void
    {
        $outra = Store::query()->create([
            'organization_id' => $this->store->organization_id, 'name' => 'Loja 2', 'slug' => 'loja-2-ocup', 'timezone' => $this->tz,
            'weekly_schedule' => ['wed' => ['enabled' => true, 'start' => '10:00', 'end' => '18:00']],
        ]);
        $this->rececao->stores()->sync([$this->store->id, $outra->id]);
        $carla = User::query()->create([
            'name' => 'Carla', 'email' => 'carla-ocup@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_PRESTADOR, 'organization_id' => $this->store->organization_id,
        ]);
        Agent::query()->create([
            'user_id' => $carla->id, 'store_id' => $outra->id, 'name' => 'Carla', 'status' => Agent::STATUS_ACTIVE,
            'visible_in_agenda' => true, 'weekly_schedule' => ['wed' => ['enabled' => true, 'start' => '11:00', 'end' => '17:00']],
        ]);
        CalendarEvent::query()->create([
            'store_id' => $outra->id, 'user_id' => $carla->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_CONFIRMADO, 'title' => 'M',
            'start_at' => $this->at('2026-10-21 14:00'), 'end_at' => $this->at('2026-10-21 15:00'),
        ]);

        $this->asUser($this->rececao)->getJson(route('agenda.occupancy', ['data' => '2026-10-21', 'user_id' => $carla->id]))
            ->assertOk()
            ->assertJsonCount(1, 'intervals')
            ->assertJsonPath('window', ['start' => '11:00', 'end' => '17:00']);
    }

    public function test_marcacao_da_tecnica_noutra_loja_tambem_ocupa(): void
    {
        $outra = Store::query()->create(['organization_id' => $this->store->organization_id, 'name' => 'Loja 3', 'slug' => 'loja-3-ocup', 'timezone' => $this->tz]);
        CalendarEvent::query()->create([
            'store_id' => $outra->id, 'user_id' => $this->ana->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_CONFIRMADO, 'title' => 'M',
            'start_at' => $this->at('2026-10-21 09:00'), 'end_at' => $this->at('2026-10-21 10:00'),
        ]);

        $this->asUser($this->rececao)->getJson(route('agenda.occupancy', ['data' => '2026-10-21', 'user_id' => $this->ana->id]))
            ->assertOk()->assertJsonCount(1, 'intervals');
    }

    public function test_valida_data(): void
    {
        $this->asUser($this->rececao)->getJson(route('agenda.occupancy', ['data' => '21/10/2026', 'user_id' => $this->ana->id]))
            ->assertStatus(422);
    }
}
