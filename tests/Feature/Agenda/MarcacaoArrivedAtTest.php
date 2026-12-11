<?php

namespace Tests\Feature\Agenda;

use App\Models\CalendarEvent;
use App\Models\Organization;
use App\Models\Store;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Hora de chegada: guardada ao passar a «Chegou», mantida nos estados seguintes, apagada se voltar atrás. */
class MarcacaoArrivedAtTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:07:00', 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 10:07:00', 'UTC'));
        $org = Organization::query()->create(['name' => 'Org Chegada', 'slug' => 'org-chegada', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Chegada', 'slug' => 'loja-chegada']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function marcacao(string $type = CalendarEvent::TYPE_MARCACAO): CalendarEvent
    {
        return CalendarEvent::query()->create([
            'store_id' => $this->store->id,
            'event_type' => $type,
            'status' => CalendarEvent::STATUS_CONFIRMADO,
            'title' => 'Marcação',
            'start_at' => Carbon::parse('2026-12-07 10:00:00', 'UTC'),
            'end_at' => Carbon::parse('2026-12-07 11:00:00', 'UTC'),
        ]);
    }

    public function test_chegou_guarda_a_hora_e_os_estados_seguintes_mantem_na(): void
    {
        $ev = $this->marcacao();
        $this->assertNull($ev->arrived_at);

        $ev->update(['status' => CalendarEvent::STATUS_CHEGOU]);
        $this->assertSame('2026-12-07 10:07', $ev->fresh()->arrived_at->format('Y-m-d H:i'));

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:15:00', 'UTC'));
        $ev->update(['status' => CalendarEvent::STATUS_INICIADO]);
        $ev->update(['status' => CalendarEvent::STATUS_TERMINADO]);
        $ev->update(['status' => CalendarEvent::STATUS_COMPLETO]);
        $this->assertSame('2026-12-07 10:07', $ev->fresh()->arrived_at->format('Y-m-d H:i'));
    }

    public function test_voltar_atras_apaga_a_hora_e_nova_chegada_regista_outra(): void
    {
        $ev = $this->marcacao();
        $ev->update(['status' => CalendarEvent::STATUS_CHEGOU]);
        $ev->update(['status' => CalendarEvent::STATUS_CONFIRMADO]);
        $this->assertNull($ev->fresh()->arrived_at);

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:25:00', 'UTC'));
        $ev->update(['status' => CalendarEvent::STATUS_CHEGOU]);
        $this->assertSame('10:25', $ev->fresh()->arrived_at->format('H:i'));
    }

    public function test_iniciado_sem_chegou_nao_inventa_hora(): void
    {
        $ev = $this->marcacao();
        $ev->update(['status' => CalendarEvent::STATUS_INICIADO]);
        $this->assertNull($ev->fresh()->arrived_at);
    }
}
