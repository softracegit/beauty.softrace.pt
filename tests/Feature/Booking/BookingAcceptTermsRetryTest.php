<?php

namespace Tests\Feature\Booking;

use App\Models\Booking;
use App\Models\Organization;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Aceitar os termos antes de pagar: depois de uma tentativa recusada, a cliente pode tentar outra vez. */
class BookingAcceptTermsRetryTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organization::query()->create(['name' => 'Org AT', 'slug' => 'org-at', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja AT', 'slug' => 'loja-at', 'timezone' => 'Europe/Lisbon']);
    }

    private function booking(string $status, ?int $eventId = null): Booking
    {
        return Booking::query()->create([
            'store_id' => $this->store->id, 'public_id' => (string) Str::ulid(), 'total_price' => 15, 'paid_amount' => 0,
            'remaining_amount' => 15, 'deposit_percent_used' => 33, 'payment_status' => $status, 'calendar_event_id' => $eventId, 'request_payload' => [],
            'stripe_payment_intent_id' => 'pi_at_'.Str::random(6),
        ]);
    }

    private function accept(Booking $booking)
    {
        return $this->postJson(route('booking.payment.accept_terms', ['store' => $this->store->slug]), [
            'booking_public_id' => $booking->public_id, 'accept_terms' => true,
        ]);
    }

    public function test_pagamento_pendente_regista_os_termos(): void
    {
        $b = $this->booking(Booking::PAYMENT_PENDING);
        $this->accept($b)->assertOk();
        $this->assertNotNull($b->fresh()->legal_accepted_at);
    }

    public function test_depois_de_cartao_recusado_pode_tentar_outra_vez(): void
    {
        // O webhook payment_intent.payment_failed marca o booking como falhado; o mesmo pagamento pode ser repetido.
        $b = $this->booking(Booking::PAYMENT_FAILED);
        $this->accept($b)->assertOk();
        $this->assertSame(Booking::PAYMENT_PENDING, $b->fresh()->payment_status);
    }

    public function test_pagamento_ja_concluido_pede_para_recomecar(): void
    {
        $b = $this->booking(Booking::PAYMENT_PAID);
        $this->accept($b)->assertStatus(404)->assertJsonPath('message', __('booking.validation.payment_restart'));
    }
}
