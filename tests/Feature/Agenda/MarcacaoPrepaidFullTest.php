<?php

namespace Tests\Feature\Agenda;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Agent;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\CalendarEventService;
use App\Models\Category;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Sale;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Marcação paga a 100% só com pré-pagamento (ex.: booking): comporta-se como normal até «Concluir» (Pago);
 * a fatura final da caixa ou o estado «Pago» é que bloqueiam.
 */
class MarcacaoPrepaidFullTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{store: Store, staff: User, client: Client, event: CalendarEvent}
     */
    private function fixture(string $status = CalendarEvent::STATUS_CONFIRMADO): array
    {
        Carbon::setTestNow(Carbon::parse('2026-06-15 09:00:00', 'Europe/Lisbon')->utc());

        $org = Organization::query()->create(['name' => 'Org Prepaid', 'slug' => 'org-prepaid', 'status' => 'active']);
        $store = Store::query()->create([
            'organization_id' => $org->id, 'name' => 'Loja Prepaid', 'slug' => 'loja-prepaid', 'timezone' => 'Europe/Lisbon',
        ]);
        $client = Client::query()->create([
            'organization_id' => $org->id, 'store_id' => $store->id, 'name' => 'Cliente Prepaid',
            'email' => 'cliente-prepaid@test.test', 'type' => Client::TYPE_POTENCIAL_CLIENTE,
        ]);
        $category = Category::query()->create(['store_id' => $store->id, 'name' => 'Cat', 'sort_order' => 1]);
        $service = Service::query()->create([
            'store_id' => $store->id, 'category_id' => $category->id, 'name' => 'Serviço',
            'duration' => 30, 'price' => 30, 'online_price' => 30, 'sort_order' => 1,
        ]);
        $staff = User::query()->create([
            'name' => 'Receção Prepaid', 'email' => 'rececao-prepaid@test.test', 'password' => Hash::make('password'),
            'role' => User::ROLE_RECECAO, 'organization_id' => $org->id,
        ]);
        Agent::query()->create([
            'user_id' => $staff->id, 'store_id' => $store->id, 'name' => 'Receção Prepaid',
            'status' => Agent::STATUS_ACTIVE, 'visible_in_agenda' => true,
        ]);
        $staff->stores()->sync([$store->id]);

        $start = Carbon::parse('2026-06-15 10:00:00', 'Europe/Lisbon');
        $event = CalendarEvent::query()->create([
            'store_id' => $store->id, 'client_id' => $client->id, 'user_id' => $staff->id,
            'event_type' => CalendarEvent::TYPE_MARCACAO, 'status' => $status, 'source' => 'online',
            'title' => 'Marcação online', 'service_id' => $service->id,
            'start_at' => $start->copy()->utc(), 'end_at' => $start->copy()->addMinutes(30)->utc(),
        ]);
        CalendarEventService::query()->create([
            'calendar_event_id' => $event->id, 'service_id' => $service->id, 'duration' => 30, 'price' => 30, 'sort_order' => 0,
        ]);

        // Pago a 100% no booking: venda de pré-pagamento (já faturada) pelo total.
        Booking::query()->create([
            'store_id' => $store->id, 'public_id' => (string) Str::ulid(), 'total_price' => 30, 'paid_amount' => 30,
            'remaining_amount' => 0, 'deposit_percent_used' => 100, 'payment_status' => Booking::PAYMENT_PAID,
            'calendar_event_id' => $event->id, 'client_id' => $client->id, 'request_payload' => [],
        ]);
        Sale::query()->create([
            'store_id' => $store->id, 'calendar_event_id' => $event->id, 'client_id' => $client->id,
            'numero_fatura' => 'FR PRE/1', 'data_emissao' => now()->toDateString(),
            'total' => 30.0, 'valor_pago' => 30.0, 'payment_method' => Sale::PAYMENT_CARTAO,
            'scope' => Sale::SCOPE_BOOKING_RESERVA, 'status' => Sale::STATUS_PAGO,
            'invoice_status' => Sale::INVOICE_STATUS_FATURADO, 'issue_without_fiscal_id' => true,
        ]);

        return compact('store', 'staff', 'client', 'event');
    }

    private function asStaff(array $fx)
    {
        return $this->actingAs($fx['staff'])->withSession([SetCurrentStore::SESSION_KEY => $fx['store']->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function agendaEvent(array $fx): array
    {
        $list = $this->asStaff($fx)->getJson(route('agenda.events', [
            'start' => '2026-06-14 00:00:00', 'end' => '2026-06-16 00:00:00', 'for_resources' => 1,
        ]))->assertOk()->json();

        return collect($list)->firstWhere('id', (string) $fx['event']->id);
    }

    public function test_paga_a_100_no_booking_continua_editavel_e_muda_de_estado(): void
    {
        $fx = $this->fixture();

        $ev = $this->agendaEvent($fx);
        $this->assertTrue($ev['extendedProps']['invoice_settled'], 'Mostra «Pago».');
        $this->assertFalse($ev['extendedProps']['settlement_locked']);
        $this->assertTrue($ev['editable']);

        $this->asStaff($fx)->postJson(route('agenda.events.status', $fx['event']), ['status' => CalendarEvent::STATUS_CHEGOU])
            ->assertOk();
        $this->assertSame(CalendarEvent::STATUS_CHEGOU, $fx['event']->fresh()->status);

        $newStart = Carbon::parse('2026-06-15 11:00:00', 'Europe/Lisbon');
        $this->asStaff($fx)->putJson(route('agenda.events.update', $fx['event']), [
            'start_at' => $newStart->copy()->utc()->toIso8601String(),
            'end_at' => $newStart->copy()->addMinutes(30)->utc()->toIso8601String(),
        ])->assertOk();
        $this->assertTrue($fx["event"]->fresh()->start_at->equalTo($newStart));
    }

    public function test_concluir_passa_a_pago_bloqueia_e_nao_pede_fatura_final(): void
    {
        $fx = $this->fixture(CalendarEvent::STATUS_TERMINADO);
        // Como no booking com carteira: a venda só regista a parte do cartão (20 €), os 10 € de créditos ficam no booking.
        Sale::query()->where('calendar_event_id', $fx['event']->id)->update(['total' => 20.0, 'valor_pago' => 20.0]);
        Booking::query()->where('calendar_event_id', $fx['event']->id)->update(['wallet_applied_cents' => 1000]);

        $this->asStaff($fx)->postJson(route('agenda.events.status', $fx['event']), ['status' => CalendarEvent::STATUS_COMPLETO])
            ->assertOk();
        $this->assertSame(CalendarEvent::STATUS_COMPLETO, $fx['event']->fresh()->status);

        $ev = $this->agendaEvent($fx);
        $this->assertTrue($ev['extendedProps']['settlement_locked']);
        $this->assertFalse($ev['editable']);
        $this->assertFalse($ev['extendedProps']['pending_final_invoice'], 'O pré-pagamento já foi faturado.');

        $detail = $this->asStaff($fx)->getJson(route('agenda.events.show', $fx['event']))->assertOk()->json();
        $this->assertFalse($detail['pending_final_invoice']);
        $this->assertTrue($detail['settlement_locked']);

        $this->asStaff($fx)->postJson(route('agenda.events.status', $fx['event']), ['status' => CalendarEvent::STATUS_CHEGOU])
            ->assertStatus(422);
    }

    public function test_com_fatura_final_da_caixa_continua_bloqueada(): void
    {
        $fx = $this->fixture();
        Sale::query()->where('calendar_event_id', $fx['event']->id)->update(['total' => 10.0, 'valor_pago' => 10.0]);
        Booking::query()->where('calendar_event_id', $fx['event']->id)->update(['paid_amount' => 10]);
        Sale::query()->create([
            'store_id' => $fx['store']->id, 'calendar_event_id' => $fx['event']->id, 'client_id' => $fx['client']->id,
            'numero_fatura' => 'FR CX/1', 'data_emissao' => now()->toDateString(),
            'total' => 20.0, 'valor_pago' => 20.0, 'payment_method' => Sale::PAYMENT_DINHEIRO,
            'scope' => Sale::SCOPE_CAIXA_LIQUIDACAO, 'status' => Sale::STATUS_PAGO,
            'invoice_status' => Sale::INVOICE_STATUS_FATURADO, 'issue_without_fiscal_id' => true,
        ]);

        $ev = $this->agendaEvent($fx);
        $this->assertTrue($ev['extendedProps']['settlement_locked']);
        $this->assertFalse($ev['editable']);

        $this->asStaff($fx)->postJson(route('agenda.events.status', $fx['event']), ['status' => CalendarEvent::STATUS_CHEGOU])
            ->assertStatus(422);
    }
}
