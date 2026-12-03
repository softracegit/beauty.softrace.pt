<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Detalhe da marcação na agenda: "1.ª visita" e "Faz anos" (só no próprio dia da marcação). */
class AgendaClientBadgesTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org = Organization::query()->create(['name' => 'Org CB', 'slug' => 'org-cb', 'status' => 'active']);
        $store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja CB', 'slug' => 'loja-cb']);
        $admin = User::query()->create(['name' => 'Admin CB', 'email' => 'admin-cb@test.test', 'password' => Hash::make('password'), 'role' => User::ROLE_ADMIN, 'organization_id' => $org->id]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $store->id, 'name' => 'Admin CB', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$store->id]);

        return compact('org', 'store', 'admin');
    }

    private function client(array $fx, string $name, ?string $birth): Client
    {
        static $n = 0;
        $n++;

        return Client::query()->create(['store_id' => $fx['store']->id, 'organization_id' => $fx['org']->id, 'name' => $name, 'phone' => '9180000'.$n, 'birth_date' => $birth, 'type' => Client::TYPE_POTENCIAL_CLIENTE]);
    }

    private function marcacao(array $fx, Client $client, string $when, string $status = CalendarEvent::STATUS_AGENDADO): CalendarEvent
    {
        $start = Carbon::parse($when, 'Europe/Lisbon')->utc();

        return CalendarEvent::query()->create([
            'store_id' => $fx['store']->id, 'client_id' => $client->id, 'user_id' => $fx['admin']->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'title' => 'Marcação',
            'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
    }

    private function show(array $fx, CalendarEvent $event): array
    {
        return $this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->getJson(route('agenda.events.show', $event))->assertOk()->json();
    }

    public function test_primeira_visita_e_aniversario_so_no_dia(): void
    {
        $fx = $this->fixture();
        $nova = $this->client($fx, 'Nora Nova', '1990-12-10');
        $antiga = $this->client($fx, 'Ana Antiga', '1985-12-02');
        $this->marcacao($fx, $antiga, '2026-11-03 10:00', CalendarEvent::STATUS_COMPLETO);
        $this->marcacao($fx, $nova, '2026-11-20 10:00', CalendarEvent::STATUS_CANCELADO); // cancelada: não conta

        $dNova = $this->show($fx, $this->marcacao($fx, $nova, '2026-12-10 11:00'));
        $this->assertTrue($dNova['client_first_visit']);
        $this->assertTrue($dNova['client_birthday_on_appointment_day']);
        $this->assertSame(36, $dNova['client_birthday_age']);

        // Mesmo mês mas outro dia: já não há nada de aniversário.
        $dAntiga = $this->show($fx, $this->marcacao($fx, $antiga, '2026-12-10 15:00'));
        $this->assertFalse($dAntiga['client_first_visit']);
        $this->assertFalse($dAntiga['client_birthday_on_appointment_day']);
        $this->assertArrayNotHasKey('client_birthday_in_month', $dAntiga);
        $this->assertArrayNotHasKey('client_birthday_tense', $dAntiga);
    }

    public function test_grelha_marca_primeira_visita_e_aniversario(): void
    {
        $fx = $this->fixture();
        // A técnica da agenda tem de ser uma técnica ativa (não admin) para aparecer na grelha.
        $tec = User::query()->create(['name' => 'Inês CB', 'email' => 'ines-cb@test.test', 'password' => Hash::make('password'), 'role' => User::ROLE_PRESTADOR, 'organization_id' => $fx['org']->id]);
        Agent::query()->create(['user_id' => $tec->id, 'store_id' => $fx['store']->id, 'name' => 'Inês CB', 'status' => Agent::STATUS_ACTIVE, 'visible_in_agenda' => true]);
        $tec->stores()->sync([$fx['store']->id]);
        $fx['admin'] = User::query()->find($fx['admin']->id);

        $nova = $this->client($fx, 'Nora Nova', '1990-12-10');
        $antiga = $this->client($fx, 'Ana Antiga', null);
        $mk = function (Client $c, string $when) use ($fx, $tec) {
            $start = Carbon::parse($when, 'Europe/Lisbon')->utc();

            return CalendarEvent::query()->create([
                'store_id' => $fx['store']->id, 'client_id' => $c->id, 'user_id' => $tec->id,
                'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => CalendarEvent::STATUS_AGENDADO, 'title' => 'Marcação',
                'start_at' => $start, 'end_at' => $start->copy()->addHour(),
            ]);
        };
        $mk($antiga, '2026-11-03 10:00');
        $eNova = $mk($nova, '2026-12-10 11:00');
        $eNova2 = $mk($nova, '2026-12-17 11:00'); // 2.ª visita da Nora
        $eAntiga = $mk($antiga, '2026-12-10 15:00');

        $feed = collect($this->actingAs($fx['admin'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id])
            ->getJson(route('agenda.events', ['start' => '2026-12-07', 'end' => '2026-12-21']))->assertOk()->json())
            ->keyBy(fn ($e) => (int) $e['id']);

        $this->assertTrue($feed[$eNova->id]['extendedProps']['client_first_visit']);
        $this->assertTrue($feed[$eNova->id]['extendedProps']['client_birthday_on_appointment_day']);
        $this->assertFalse($feed[$eNova2->id]['extendedProps']['client_first_visit']);
        $this->assertFalse($feed[$eAntiga->id]['extendedProps']['client_first_visit']);
    }

    public function test_29_de_fevereiro_conta_a_28_em_ano_nao_bissexto(): void
    {
        $fx = $this->fixture();
        $c = $this->client($fx, 'Bia Bissexta', '2000-02-29');
        $this->assertNotNull($c->birthdayHighlight(Carbon::parse('2027-02-28 12:00', 'Europe/Lisbon')));
        $this->assertNull($c->birthdayHighlight(Carbon::parse('2027-03-01 12:00', 'Europe/Lisbon')));
        $this->assertNull($c->birthdayHighlight(Carbon::parse('2027-02-10 12:00', 'Europe/Lisbon')));
    }
}
