<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Agenda → «Pago» → «Ver pagamento». */
class AgendaPaymentDetailsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private CalendarEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organization::query()->create(['name' => 'Org PD', 'slug' => 'org-pd', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja PD', 'slug' => 'loja-pd', 'timezone' => 'Europe/Lisbon']);
        $client = Client::query()->create(['store_id' => $this->store->id, 'organization_id' => $org->id, 'name' => 'Cliente PD', 'type' => Client::TYPE_POTENCIAL_CLIENTE]);
        $this->event = CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $client->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_COMPLETO, 'title' => 'Marcação', 'start_at' => now()->subHour(), 'end_at' => now(),
        ]);
        $sale = fn (array $a) => Sale::query()->create($a + [
            'store_id' => $this->store->id, 'calendar_event_id' => $this->event->id, 'client_id' => $client->id,
            'data_emissao' => now()->toDateString(), 'issue_without_fiscal_id' => true,
        ]);
        $sale(['numero_fatura' => 'FR PD/1', 'total' => 6, 'valor_pago' => 6, 'payment_method' => Sale::PAYMENT_MBWAY, 'scope' => Sale::SCOPE_BOOKING_RESERVA, 'status' => Sale::STATUS_PAGO]);
        $sale(['numero_fatura' => 'FR PD/2', 'total' => 24, 'valor_pago' => 24, 'payment_method' => Sale::PAYMENT_DINHEIRO, 'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO,
            'status' => Sale::STATUS_ANULADO, 'cancelled_at' => now(), 'cancellation_reason' => 'Marcação errada']);
        Booking::query()->create([
            'store_id' => $this->store->id, 'public_id' => (string) Str::ulid(), 'total_price' => 30, 'paid_amount' => 6,
            'wallet_applied_cents' => 0, 'remaining_amount' => 24, 'deposit_percent_used' => 20, 'payment_status' => Booking::PAYMENT_PAID,
            'calendar_event_id' => $this->event->id, 'client_id' => $client->id, 'request_payload' => [], 'stripe_payment_intent_id' => 'pi_pd_booking',
        ]);
    }

    private function user(string $role, string $email): User
    {
        $u = User::query()->create(['name' => 'U '.$role, 'email' => $email, 'password' => Hash::make('password'), 'role' => $role, 'organization_id' => $this->store->organization_id]);
        Agent::query()->create(['user_id' => $u->id, 'store_id' => $this->store->id, 'name' => $u->name, 'status' => Agent::STATUS_ACTIVE]);
        $u->stores()->sync([$this->store->id]);

        return $u;
    }

    public function test_rececao_ve_os_detalhes_do_pagamento(): void
    {
        $res = $this->actingAs($this->user(User::ROLE_RECECAO, 'rec-pd@test.test'))
            ->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->getJson(route('agenda.events.payment_details', $this->event))
            ->assertOk();
        $html = $res->json('html');
        $this->assertStringContainsString('Pago no booking online', $html);
        $this->assertStringContainsString('payments/pi_pd_booking', $html);
        $this->assertStringContainsString('Pré-pagamento · MBWay', $html);
        $this->assertStringContainsString('FR PD/1', $html);
        $this->assertStringContainsString('Pagamento na loja', $html);
        $this->assertStringContainsString('Anulada', $html);
        $this->assertStringContainsString('Marcação errada', $html);
    }

    public function test_tecnica_nao_ve(): void
    {
        $this->actingAs($this->user(User::ROLE_PRESTADOR, 'tec-pd@test.test'))
            ->withSession([SetCurrentStore::SESSION_KEY => $this->store->id])
            ->getJson(route('agenda.events.payment_details', $this->event))
            ->assertForbidden();
    }
}
