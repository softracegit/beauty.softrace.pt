<?php

namespace Tests\Feature\Booking;

use App\Http\Middleware\SetCurrentStore;
use App\Jobs\SendBookingSameDayEmailReminderJob;
use App\Jobs\SendBookingSameDayReminderSmsJob;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Services\BookingReminderSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Opção "Enviar também a marcações já confirmadas" nos lembretes do próprio dia (SMS e email).
 */
class SameDayReminderConfirmedOptionTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        // 12:00 em Lisboa (verão), fixado em UTC para as datas lidas da BD não mudarem de fuso.
        Carbon::setTestNow(Carbon::parse('2026-06-15 11:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-15 11:00:00', 'UTC'));

        $org = Organization::query()->create(['name' => 'Org Conf', 'slug' => 'org-conf', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Conf', 'slug' => 'loja-conf', 'timezone' => 'Europe/Lisbon']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function makeEvent(string $status, string $suffix): CalendarEvent
    {
        $client = Client::query()->create([
            'store_id' => $this->store->id,
            'organization_id' => $this->store->organization_id,
            'name' => 'Cliente '.$suffix,
            'phone' => '+3519123456'.$suffix,
            'email' => 'cliente'.$suffix.'@test.test',
            'notify_sms_booking_reminders' => true,
            'notify_email_booking_reminders' => true,
            'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);

        // Faltam 2h30 — dentro da janela por defeito (2–3h, 08:30–18:00).
        $start = Carbon::parse('2026-06-15 14:30:00', 'Europe/Lisbon');

        return CalendarEvent::query()->create([
            'store_id' => $this->store->id,
            'client_id' => $client->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => $status,
            'title' => 'Marcação '.$suffix,
            'start_at' => $start->copy()->utc(),
            'end_at' => $start->copy()->addMinutes(30)->utc(),
        ]);
    }

    private function setIncludeConfirmed(bool $on): void
    {
        BookingReminderSettings::save(array_merge(BookingReminderSettings::forStore($this->store->id), [
            'same_day_include_confirmed' => $on,
        ]), $this->store->id);
    }

    public function test_por_defeito_envia_a_confirmadas(): void
    {
        $this->assertTrue(BookingReminderSettings::forStore($this->store->id)['same_day_include_confirmed']);

        Queue::fake();
        $confirmada = $this->makeEvent(CalendarEvent::STATUS_CONFIRMADO, '01');

        Artisan::call('booking:dispatch-same-day-sms-reminders');
        Artisan::call('booking:dispatch-same-day-email-reminders');

        Queue::assertPushed(SendBookingSameDayReminderSmsJob::class, fn ($j) => $j->calendarEventId === $confirmada->id);
        Queue::assertPushed(SendBookingSameDayEmailReminderJob::class, fn ($j) => $j->calendarEventId === $confirmada->id);
    }

    public function test_desligado_nao_envia_a_confirmadas_mas_envia_as_restantes(): void
    {
        $this->setIncludeConfirmed(false);

        Queue::fake();
        $confirmada = $this->makeEvent(CalendarEvent::STATUS_CONFIRMADO, '02');
        $agendada = $this->makeEvent(CalendarEvent::STATUS_AGENDADO, '03');
        $notificada = $this->makeEvent(CalendarEvent::STATUS_NOTIFICADO, '04');

        Artisan::call('booking:dispatch-same-day-sms-reminders');
        Artisan::call('booking:dispatch-same-day-email-reminders');

        foreach ([SendBookingSameDayReminderSmsJob::class, SendBookingSameDayEmailReminderJob::class] as $job) {
            Queue::assertNotPushed($job, fn ($j) => $j->calendarEventId === $confirmada->id);
            Queue::assertPushed($job, fn ($j) => $j->calendarEventId === $agendada->id);
            Queue::assertPushed($job, fn ($j) => $j->calendarEventId === $notificada->id);
        }
    }

    public function test_job_nao_envia_nem_marca_falha_se_confirmou_entretanto(): void
    {
        $this->setIncludeConfirmed(false);
        $event = $this->makeEvent(CalendarEvent::STATUS_CONFIRMADO, '05');

        $this->app->call([new SendBookingSameDayReminderSmsJob((int) $event->id), 'handle']);
        $this->app->call([new SendBookingSameDayEmailReminderJob((int) $event->id), 'handle']);

        $event->refresh();
        $this->assertNull($event->booking_sms_same_day_sent_at);
        $this->assertNull($event->booking_sms_same_day_failed_at);
        $this->assertNull($event->booking_email_same_day_sent_at);
        $this->assertNull($event->booking_email_same_day_failed_at);
    }

    public function test_definicoes_mostram_e_guardam_a_opcao(): void
    {
        $admin = User::query()->create([
            'name' => 'Admin Conf', 'email' => 'admin-conf@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $this->store->organization_id,
        ]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $this->store->id, 'name' => 'Admin Conf', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$this->store->id]);

        $this->actingAs($admin)
            ->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->get(route('definicoes.lembretes'))
            ->assertOk()
            ->assertSee('Enviar também a marcações já confirmadas')
            ->assertSee('name="same_day_include_confirmed"', false);

        $base = [
            'sms_same_day_enabled' => '1',
            'same_day_lead_min_hours' => 2,
            'same_day_lead_max_hours' => 3,
            'same_day_send_start_hour' => 8,
            'same_day_send_end_hour' => 18,
        ];

        // Checkbox desmarcada: não vem no POST.
        $this->actingAs($admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->post(route('definicoes.lembretes.update'), $base)
            ->assertRedirect(route('definicoes.lembretes'));
        $this->assertFalse(BookingReminderSettings::forStore($this->store->id)['same_day_include_confirmed']);

        $this->actingAs($admin)->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->post(route('definicoes.lembretes.update'), $base + ['same_day_include_confirmed' => '1'])
            ->assertRedirect(route('definicoes.lembretes'));
        $this->assertTrue(BookingReminderSettings::forStore($this->store->id)['same_day_include_confirmed']);
    }
}
