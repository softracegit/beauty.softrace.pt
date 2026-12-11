<?php

namespace Tests\Feature\Booking;

use App\Jobs\SendBookingReminderSmsJob;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\CrmSetting;
use App\Models\Organization;
use App\Models\Store;
use App\Services\BookingReminderSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * SMS de confirmação: sai «X horas antes do fim do prazo de cancelamento» (24 h + 24 h = 48 h antes),
 * para a cliente ainda cancelar sem custos; marcações feitas já dentro do prazo recebem-no no dia anterior.
 */
class ConfirmSmsBeforeDeadlineTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        // Terça, 16 jun. 2026, 12:00 em Lisboa (11:00 UTC), dentro da janela de envio.
        Carbon::setTestNow(Carbon::parse('2026-06-16 11:00:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-16 11:00:00', 'UTC'));

        $org = Organization::query()->create(['name' => 'Org Conf SMS', 'slug' => 'org-conf-sms', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja SMS', 'slug' => 'loja-sms', 'timezone' => 'Europe/Lisbon']);
        CrmSetting::setBookingCancellationNoticeHours(24, $this->store->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function event(string $startLisbon, string $suffix, string $createdUtc = '2026-06-01 10:00:00'): CalendarEvent
    {
        $client = Client::query()->create([
            'store_id' => $this->store->id, 'organization_id' => $this->store->organization_id,
            'name' => 'Cliente '.$suffix, 'phone' => '+3519123400'.$suffix,
            'notify_sms_booking_reminders' => true, 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        $start = Carbon::parse($startLisbon, 'Europe/Lisbon');
        $event = CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $client->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => CalendarEvent::STATUS_AGENDADO,
            'title' => 'Marcação '.$suffix, 'start_at' => $start->copy()->utc(), 'end_at' => $start->copy()->addHour()->utc(),
        ]);
        $event->forceFill(['created_at' => Carbon::parse($createdUtc, 'UTC')])->saveQuietly();

        return $event;
    }

    private function dispatched(): array
    {
        $ids = [];
        Queue::assertPushed(SendBookingReminderSmsJob::class, function ($job) use (&$ids) {
            $ids[] = $job->calendarEventId;

            return true;
        });

        return $ids;
    }

    public function test_sai_48h_antes_com_prazo_de_24h_e_espera_pelas_outras(): void
    {
        Queue::fake();
        $quinta = $this->event('2026-06-18 10:00', '01'); // fim do prazo: qua 10:00 → sai a partir de ter 10:00
        $sexta = $this->event('2026-06-19 10:00', '02');  // sai a partir de qua 10:00: ainda não

        Artisan::call('booking:dispatch-sms-reminders');

        $ids = $this->dispatched();
        $this->assertContains($quinta->id, $ids);
        $this->assertNotContains($sexta->id, $ids);
    }

    public function test_marcacao_feita_ja_dentro_do_prazo_recebe_no_dia_anterior(): void
    {
        Queue::fake();
        // Marcada hoje às 09:00 para amanhã às 10:00: o prazo já tinha passado quando foi feita.
        $amanha = $this->event('2026-06-17 10:00', '03', '2026-06-16 08:00:00');

        Artisan::call('booking:dispatch-sms-reminders');

        $this->assertContains($amanha->id, $this->dispatched());
    }

    public function test_antecedencia_configuravel(): void
    {
        BookingReminderSettings::save(array_merge(BookingReminderSettings::forStore($this->store->id), [
            'sms_confirm_hours_before_deadline' => 72,
        ]), $this->store->id);
        Queue::fake();
        $sexta = $this->event('2026-06-19 10:00', '04'); // fim do prazo qui 10:00; 72 h antes = seg 10:00

        Artisan::call('booking:dispatch-sms-reminders');

        $this->assertContains($sexta->id, $this->dispatched());
    }

    public function test_texto_com_dia_da_semana_cabe_num_sms(): void
    {
        $job = new SendBookingReminderSmsJob(1);
        $format = new \ReflectionMethod($job, 'formatWhenLabel');
        $format->setAccessible(true);
        $when = $format->invoke($job, Carbon::parse('2026-06-18 10:00', 'Europe/Lisbon'), 'Europe/Lisbon');

        $this->assertSame('em qui 18/06 às 10:00', $when);

        $body = __('booking.sms.reminder_body', ['url' => 'https://booking.fadastudio.pt/c/abcdefghij', 'when' => $when]);
        $this->assertLessThanOrEqual(160, mb_strlen($body));
    }
}
