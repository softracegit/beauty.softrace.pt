<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\BookingSmsActionLink;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Notifications\ClientAppointmentReminderNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Dashboard de Marcações: confirmadas pela cliente no link da SMS vs no do email. */
class ConfirmacaoCanalTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 09:00:00', 'UTC'));

        $org = Organization::query()->create(['name' => 'Org Canal', 'slug' => 'org-canal', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Canal', 'slug' => 'loja-canal']);
        $this->admin = User::query()->create([
            'name' => 'Admin', 'email' => 'admin-canal@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $this->admin->id, 'store_id' => $this->store->id, 'name' => 'Admin', 'status' => Agent::STATUS_ACTIVE]);
        $this->admin->stores()->sync([$this->store->id]);
        $this->client = Client::query()->create([
            'organization_id' => $org->id, 'store_id' => $this->store->id, 'name' => 'Cliente Canal',
            'phone' => '+351912000111', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function marcacao(string $status = CalendarEvent::STATUS_NOTIFICADO): CalendarEvent
    {
        $start = now()->addDay();

        return CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $this->client->id, 'user_id' => $this->admin->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'marcacao_source' => 'agenda',
            'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
    }

    private function confirmar(CalendarEvent $event, string $channel): CalendarEvent
    {
        $link = BookingSmsActionLink::findOrCreateForEvent($event, $channel);
        $this->post(route('booking.sms.confirm', ['token' => $link->token]))->assertOk();

        return $event->fresh();
    }

    private function dashboard()
    {
        return $this->actingAs($this->admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->get(route('dashboard.marcacoes', ['periodo' => 'mes']))->assertOk();
    }

    public function test_cada_canal_tem_o_seu_link_e_fica_registado(): void
    {
        $event = $this->marcacao();
        $sms = BookingSmsActionLink::findOrCreateForEvent($event, 'sms');
        $email = BookingSmsActionLink::findOrCreateForEvent($event, 'email');
        $this->assertNotSame($sms->token, $email->token);
        $this->assertSame($sms->id, BookingSmsActionLink::findOrCreateForEvent($event, 'sms')->id);

        $event = $this->confirmar($event, 'email');
        $this->assertSame(CalendarEvent::STATUS_CONFIRMADO, $event->status);
        $this->assertSame('email', $event->client_confirmed_channel);
        $this->assertNotNull($event->client_confirmed_at);

        // Abrir depois o outro link não muda o canal
        $this->assertSame('email', $this->confirmar($event, 'sms')->client_confirmed_channel);
    }

    public function test_email_de_lembrete_leva_o_link_do_email(): void
    {
        $event = $this->marcacao();
        $mail = (new ClientAppointmentReminderNotification($event->id))->toMail($this->client);
        $link = BookingSmsActionLink::query()->where('calendar_event_id', $event->id)->sole();

        $this->assertSame('email', $link->channel);
        $this->assertStringContainsString($link->token, (string) $mail->actionUrl);
    }

    public function test_link_antigo_confirma_sem_canal(): void
    {
        $event = $this->marcacao();
        BookingSmsActionLink::query()->create(['token' => 'antigo1234', 'calendar_event_id' => $event->id, 'expires_at' => now()->addDay()]);
        $this->post(route('booking.sms.confirm', ['token' => 'antigo1234']))->assertOk();

        $this->assertSame(CalendarEvent::STATUS_CONFIRMADO, $event->fresh()->status);
        $this->assertNull($event->fresh()->client_confirmed_channel);
    }

    public function test_voltar_a_por_confirmar_apaga_o_canal(): void
    {
        $event = $this->confirmar($this->marcacao(), 'sms');

        $event->update(['status' => CalendarEvent::STATUS_COMPLETO]);
        $this->assertSame('sms', $event->fresh()->client_confirmed_channel);

        $event->update(['status' => CalendarEvent::STATUS_AGENDADO]);
        $this->assertNull($event->fresh()->client_confirmed_channel);
        $this->assertNull($event->fresh()->client_confirmed_at);
    }

    public function test_barra_e_numeros_clicaveis(): void
    {
        $this->dashboard()->assertSee('Sem confirmações por SMS ou email');

        $this->confirmar($this->marcacao(), 'sms');
        $this->confirmar($this->marcacao(), 'sms')->update(['status' => CalendarEvent::STATUS_COMPLETO]);
        $this->confirmar($this->marcacao(), 'email');
        $this->confirmar($this->marcacao(), 'email')->update(['status' => CalendarEvent::STATUS_FALTOU]); // não conta
        $this->marcacao(CalendarEvent::STATUS_CONFIRMADO); // confirmada pela equipa

        $response = $this->dashboard()
            ->assertSeeInOrder(['Confirmadas vs não confirmadas', 'Confirmadas por SMS vs Email', '1 confirmada sem canal registado', 'Agenda vs Booking']);
        $this->assertSame(
            ['sms' => 2, 'email' => 1, 'total' => 3, 'sem_canal' => 1, 'pct_sms' => 67, 'pct_email' => 33],
            $response->viewData('dash')['confirmacao_canal'],
        );

        foreach (['confirmadas_sms' => 2, 'confirmadas_email' => 1] as $metric => $expected) {
            $csv = $this->get(route('dashboard.detalhe.marcacoes', [
                'metrica' => $metric, 'desde' => '2026-11-01', 'ate' => '2026-11-30', 'formato' => 'csv',
            ]))->assertOk();
            $this->assertSame($expected, substr_count($csv->streamedContent(), 'Cliente Canal'), $metric);
        }
    }
}
