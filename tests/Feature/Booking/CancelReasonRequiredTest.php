<?php

namespace Tests\Feature\Booking;

use App\Models\BookingSmsActionLink;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Booking: a cliente tem de escrever a razão do cancelamento (área de cliente e link do SMS/email).
 */
class CancelReasonRequiredTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Client $client;

    private User $user;

    private CalendarEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00', 'Europe/Lisbon')->utc());
        $org = Organization::query()->create(['name' => 'Org Razão', 'slug' => 'org-razao', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Razão', 'slug' => 'loja-razao', 'timezone' => 'Europe/Lisbon']);
        $this->client = Client::query()->create([
            'organization_id' => $org->id, 'store_id' => $this->store->id, 'name' => 'Cliente Razão',
            'phone' => '+351912000333', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        $this->user = User::query()->create([
            'name' => 'Cliente Razão', 'email' => 'cliente-razao@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_CLIENTE, 'client_id' => $this->client->id,
        ]);
        $start = Carbon::parse('2026-06-20 15:00', 'Europe/Lisbon')->utc();
        $this->event = CalendarEvent::query()->create([
            'store_id' => $this->store->id, 'client_id' => $this->client->id, 'event_type' => CalendarEvent::TYPE_MARCACAO,
            'status' => CalendarEvent::STATUS_AGENDADO, 'title' => 'Marcação', 'start_at' => $start, 'end_at' => $start->copy()->addHour(),
        ]);
        BookingSmsActionLink::query()->create([
            'token' => 'tokenrazao1', 'calendar_event_id' => $this->event->id,
            'channel' => BookingSmsActionLink::CHANNEL_SMS, 'expires_at' => now()->addDays(40),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cancelarNaConta(array $dados)
    {
        return $this->actingAs($this->user)->post(
            route('booking.conta.marcacoes.cancel', ['store' => $this->store->slug, 'calendarEvent' => $this->event->id]),
            $dados + ['cancel_event_id' => (string) $this->event->id],
        );
    }

    public function test_area_de_cliente_recusa_sem_razao_ou_a_despachar(): void
    {
        foreach (['', 'xxx xx xxxxxxx xx', 'teste teste'] as $texto) {
            $this->cancelarNaConta(['cancellation_reason' => $texto])->assertSessionHasErrors('cancellation_reason');
        }
        $this->assertSame(CalendarEvent::STATUS_AGENDADO, $this->event->fresh()->status);

        // A página volta a abrir a janela com o texto escrito e o erro.
        $this->cancelarNaConta(['cancellation_reason' => 'xxx xx xxxxxxx xx']);
        $this->actingAs($this->user)->get(route('booking.conta.marcacoes', ['store' => $this->store->slug]))
            ->assertSee('Descreva a razão com pelo menos duas palavras')
            ->assertSee('xxx xx xxxxxxx xx')
            ->assertSee('required', false);

        $this->cancelarNaConta(['cancellation_reason' => 'Tive um imprevisto no trabalho'])->assertSessionHasNoErrors();
        $event = $this->event->fresh();
        $this->assertSame(CalendarEvent::STATUS_CANCELADO, $event->status);
        $this->assertSame('Tive um imprevisto no trabalho', $event->cancellation_reason);
        $this->assertSame(CalendarEvent::CANCEL_CHANNEL_CONTA, $event->cancellation_channel);
    }

    public function test_link_do_sms_recusa_e_volta_a_pagina_com_o_erro(): void
    {
        $this->post(route('booking.sms.cancel', ['token' => 'tokenrazao1']), ['cancellation_reason' => ''])
            ->assertRedirect(route('booking.sms.manage', ['token' => 'tokenrazao1']))
            ->assertSessionHasErrors(['cancellation_reason' => 'Indique a razão do cancelamento.']);
        $this->post(route('booking.sms.cancel', ['token' => 'tokenrazao1']), ['cancellation_reason' => 'ok ok ok ok ok'])
            ->assertSessionHasErrors('cancellation_reason');
        $this->assertSame(CalendarEvent::STATUS_AGENDADO, $this->event->fresh()->status);

        $this->get(route('booking.sms.manage', ['token' => 'tokenrazao1']))->assertOk()
            ->assertSee('ok ok ok ok ok')->assertSee('Descreva a razão com pelo menos duas palavras');

        $this->post(route('booking.sms.cancel', ['token' => 'tokenrazao1']), ['cancellation_reason' => 'Estou doente, peço desculpa'])->assertOk();
        $this->assertSame('Estou doente, peço desculpa', $this->event->fresh()->cancellation_reason);
        $this->assertSame(CalendarEvent::CANCEL_CHANNEL_SMS, $this->event->fresh()->cancellation_channel);
    }

    public function test_mensagem_na_lingua_do_telemovel(): void
    {
        $this->client->update(['phone' => '+447700900123']);
        $this->post(route('booking.sms.cancel', ['token' => 'tokenrazao1']), ['cancellation_reason' => 'x'])
            ->assertSessionHasErrors(['cancellation_reason' => 'Please describe the reason in at least two words (minimum 10 letters).']);
    }
}
