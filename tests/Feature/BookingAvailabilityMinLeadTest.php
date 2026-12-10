<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BookingAvailabilityMinLeadTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{store: Store, agent: Agent}
     */
    private function fixture(): array
    {
        $org = Organization::query()->create([
            'name' => 'Org Booking Lead',
            'slug' => 'org-booking-lead',
            'status' => 'active',
        ]);
        $store = Store::query()->create([
            'organization_id' => $org->id,
            'name' => 'Loja Booking Lead',
            'slug' => 'loja-booking-lead',
            'timezone' => 'Europe/Lisbon',
            'weekly_schedule' => Store::defaultWeeklySchedule(),
        ]);
        $staff = User::query()->create([
            'name' => 'Prestador Booking Lead',
            'email' => 'prestador-booking-lead@test.test',
            'password' => Hash::make('password'),
            'role' => User::ROLE_PRESTADOR,
            'organization_id' => $org->id,
        ]);
        $agent = Agent::query()->create([
            'user_id' => $staff->id,
            'store_id' => $store->id,
            'name' => 'Prestador Booking Lead',
            'status' => Agent::STATUS_ACTIVE,
            'visible_in_booking' => true,
            'visible_in_agenda' => true,
        ]);

        return compact('store', 'agent');
    }

    public function test_today_slots_empty_when_min_lead_crosses_midnight(): void
    {
        $fx = $this->fixture();
        $tz = (string) config('booking.business_timezone', 'Europe/Lisbon');

        // Quarta-feira à noite (não feriado típico): agora + 30 min já é o dia seguinte.
        Carbon::setTestNow(Carbon::parse('2026-10-21 23:51:00', $tz));

        $response = $this->getJson(route('booking.availability', [
            'store' => $fx['store']->slug,
            'date' => '2026-10-21',
            'agent_id' => $fx['agent']->id,
            'duration' => 30,
        ]));

        $response->assertOk();
        $response->assertJsonPath('slots', []);

        Carbon::setTestNow();
    }

    public function test_today_slots_start_after_min_lead_same_evening(): void
    {
        $fx = $this->fixture();
        $tz = (string) config('booking.business_timezone', 'Europe/Lisbon');

        Carbon::setTestNow(Carbon::parse('2026-10-21 18:10:00', $tz));

        $response = $this->getJson(route('booking.availability', [
            'store' => $fx['store']->slug,
            'date' => '2026-10-21',
            'agent_id' => $fx['agent']->id,
            'duration' => 30,
        ]));

        $response->assertOk();
        $slots = $response->json('slots');
        $this->assertIsArray($slots);
        $this->assertNotEmpty($slots);
        $this->assertSame('18:45', $slots[0]);
        $this->assertNotContains('09:00', $slots);
        $this->assertNotContains('18:00', $slots);
        $this->assertNotContains('18:15', $slots);
        $this->assertNotContains('18:30', $slots);

        Carbon::setTestNow();
    }

    public function test_antecedencia_por_loja_definida_no_crm(): void
    {
        $fx = $this->fixture();
        $tz = (string) config('booking.business_timezone', 'Europe/Lisbon');
        \App\Models\CrmSetting::setInt(\App\Models\CrmSetting::KEY_BOOKING_MIN_LEAD_MINUTES, 120, $fx['store']->id);

        Carbon::setTestNow(Carbon::parse('2026-10-21 10:10:00', $tz));

        $slots = $this->getJson(route('booking.availability', [
            'store' => $fx['store']->slug,
            'date' => '2026-10-21',
            'agent_id' => $fx['agent']->id,
            'duration' => 30,
        ]))->assertOk()->json('slots');

        $this->assertNotEmpty($slots);
        $this->assertSame('12:15', $slots[0]);

        Carbon::setTestNow();
    }

    public function test_antecedencia_de_um_dia_limita_tambem_o_dia_seguinte(): void
    {
        $fx = $this->fixture();
        $tz = (string) config('booking.business_timezone', 'Europe/Lisbon');
        \App\Models\CrmSetting::setInt(\App\Models\CrmSetting::KEY_BOOKING_MIN_LEAD_MINUTES, 1440, $fx['store']->id);

        // Quarta às 10:10 com 24 h de antecedência: hoje nada; amanhã só a partir das 10:15.
        Carbon::setTestNow(Carbon::parse('2026-10-21 10:10:00', $tz));

        $today = $this->getJson(route('booking.availability', [
            'store' => $fx['store']->slug, 'date' => '2026-10-21', 'agent_id' => $fx['agent']->id, 'duration' => 30,
        ]))->assertOk()->json('slots');
        $this->assertSame([], $today);

        $tomorrow = $this->getJson(route('booking.availability', [
            'store' => $fx['store']->slug, 'date' => '2026-10-22', 'agent_id' => $fx['agent']->id, 'duration' => 30,
        ]))->assertOk()->json('slots');
        $this->assertNotEmpty($tomorrow);
        $this->assertSame('10:15', $tomorrow[0]);

        Carbon::setTestNow();
    }

    public function test_definicoes_guardam_a_antecedencia(): void
    {
        $fx = $this->fixture();
        $org = $fx['store']->organization;
        $admin = User::query()->create([
            'name' => 'Admin Lead', 'email' => 'admin-lead@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_ADMIN, 'organization_id' => $org->id,
        ]);
        Agent::query()->create(['user_id' => $admin->id, 'store_id' => $fx['store']->id, 'name' => 'Admin Lead', 'status' => Agent::STATUS_ACTIVE]);
        $admin->stores()->sync([$fx['store']->id]);
        $storeId = (int) $fx['store']->id;
        $C = \App\Models\CrmSetting::class;

        $this->actingAs($admin)
            ->withSession([\App\Http\Middleware\SetCurrentStore::SESSION_KEY => $storeId])
            ->get(route('definicoes.marcacoes'))
            ->assertOk()
            ->assertSee('Antecedência mínima para marcar')
            ->assertSee('name="booking_min_lead_minutes"', false);

        $this->actingAs($admin)
            ->withSession([\App\Http\Middleware\SetCurrentStore::SESSION_KEY => $storeId])
            ->post(route('definicoes.marcacoes.update'), [
                'booking_min_lead_minutes' => 45,
                'booking_slot_hold_minutes' => $C::bookingSlotHoldMinutes($storeId),
                'booking_cart_ttl_hours' => $C::bookingCartTtlHours($storeId),
                'booking_slot_interval_minutes' => $C::bookingSlotIntervalMinutes($storeId),
                'booking_cancellation_notice_hours' => $C::bookingCancellationNoticeHours($storeId),
                'booking_any_staff_rule' => $C::bookingAnyStaffRule($storeId),
                'booking_theme' => $C::bookingTheme($storeId),
                'booking_width' => $C::bookingWidth($storeId),
                'booking_services_layout' => $C::bookingServicesLayout($storeId),
            ])
            ->assertRedirect(route('definicoes.marcacoes'));

        $this->assertSame(45, $C::bookingMinLeadMinutes($storeId));
    }
}
