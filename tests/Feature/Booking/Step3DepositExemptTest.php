<?php

namespace Tests\Feature\Booking;

use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use App\Support\DepositPolicy;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Checkout do booking: a cliente habitual dispensada pelas regras vê logo «Hoje não paga nada» e «Marcar»,
 * sem o bloco de pré-pagamento a aparecer e desaparecer.
 */
class Step3DepositExemptTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Client $client;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organization::query()->create(['name' => 'Org Step3', 'slug' => 'org-step3', 'status' => 'active']);
        $this->store = Store::query()->create([
            'organization_id' => $org->id,
            'name' => 'Loja Step3',
            'slug' => 'loja-step3',
            'timezone' => 'Europe/Lisbon',
        ]);
        $this->client = Client::query()->create([
            'organization_id' => $org->id,
            'store_id' => $this->store->id,
            'name' => 'Cliente Step3',
            'email' => 'cliente-step3@test.test',
            'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        $this->user = User::query()->create([
            'name' => 'Cliente Step3',
            'email' => 'cliente-step3@test.test',
            'password' => Hash::make('password'),
            'role' => User::ROLE_CLIENTE,
            'organization_id' => $org->id,
            'client_id' => $this->client->id,
        ]);

        DepositPolicy::setForStore([
            'agenda_enabled' => true,
            'booking_enabled' => true,
            'tiers' => [['up_to' => null, 'mode' => 'percent', 'value' => 20]],
            'who_pays' => DepositPolicy::WHO_RULES,
        ], $this->store->id);
    }

    private function step3()
    {
        return $this->actingAs($this->user)->get(route('booking.step3', ['store' => $this->store->slug]));
    }

    public function test_cliente_habitual_ve_hoje_nao_paga_nada_sem_bloco_de_pagamento(): void
    {
        $start = Carbon::now()->subMonth();
        CalendarEvent::query()->create([
            'store_id' => $this->store->id,
            'client_id' => $this->client->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_COMPLETO,
            'title' => 'Marcação',
            'start_at' => $start,
            'end_at' => $start->copy()->addHour(),
        ]);

        $this->step3()
            ->assertOk()
            ->assertSee('data-booking-payment-required="0"', false)
            ->assertSee(__('booking.partials.pay_at_store_title'))
            ->assertSee(__('booking.deposit_requirement.regular_client'))
            ->assertSee('id="booking-deposit-help-modal"', false)
            ->assertDontSee('js.stripe.com/v3', false);
    }

    public function test_cliente_nova_continua_com_pre_pagamento(): void
    {
        $this->step3()
            ->assertOk()
            ->assertSee('data-booking-payment-required="1"', false)
            ->assertDontSee(__('booking.deposit_requirement.regular_client'));
    }

    public function test_ajuda_do_pre_pagamento_mostra_as_regras_da_loja(): void
    {
        $this->step3()
            ->assertOk()
            ->assertSee('data-bs-target="#booking-deposit-help-modal"', false)
            ->assertSee(__('booking.deposit_help.first_visit_body'))
            ->assertSee(trans_choice('booking.deposit_help.full_body', 2, [
                'count' => 2,
                'period' => trans_choice('booking.deposit_help.period', 12, ['months' => 12]),
            ]))
            ->assertSee(__('booking.deposit_help.reset_body'));
    }

    public function test_sem_pre_pagamento_no_booking_nao_ha_ajuda(): void
    {
        DepositPolicy::setForStore([
            'agenda_enabled' => true,
            'booking_enabled' => true,
            'tiers' => [['up_to' => null, 'mode' => 'percent', 'value' => 20]],
            'who_pays' => DepositPolicy::WHO_NONE,
        ], $this->store->id);

        $this->step3()->assertOk()->assertDontSee('booking-deposit-help-modal', false);
    }
}
