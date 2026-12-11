<?php

namespace Tests\Feature\Booking;

use App\Models\Organization;
use App\Models\Sale;
use App\Models\Store;
use App\Support\PaymentMethodCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O pagamento Stripe do booking só oferece o que está ligado no CRM (coluna Booking):
 * cartão, MB WAY e Multibanco; tudo o resto fica de fora, mesmo que esteja activo no Stripe.
 */
class BookingStripePaymentMethodsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organization::query()->create(['name' => 'Org Métodos', 'slug' => 'org-metodos', 'status' => 'active']);
        $this->store = Store::query()->create(['organization_id' => $org->id, 'name' => 'Loja Métodos', 'slug' => 'loja-metodos']);
    }

    /**
     * @param  array<string, bool>  $booking
     */
    private function saveBookingFlags(array $booking): void
    {
        $rows = [];
        $sort = 0;
        foreach (array_keys(PaymentMethodCatalog::definitions()) as $code) {
            $rows[] = ['code' => $code, 'sort' => $sort += 10, 'agenda' => false, 'booking' => $booking[$code] ?? false];
        }
        PaymentMethodCatalog::saveFromRequest($rows, $this->store->id);
    }

    public function test_so_os_metodos_ligados_no_crm_vao_para_o_stripe(): void
    {
        $this->saveBookingFlags([
            Sale::PAYMENT_CARTAO => true,
            Sale::PAYMENT_MBWAY => true,
            Sale::PAYMENT_MULTIBANCO => true,
        ]);
        $this->assertSame(['card', 'mb_way', 'multibanco'], PaymentMethodCatalog::bookingStripeTypes($this->store->id));

        $this->saveBookingFlags([Sale::PAYMENT_MBWAY => true]);
        $this->assertSame(['mb_way'], PaymentMethodCatalog::bookingStripeTypes($this->store->id));
    }

    public function test_metodos_manuais_ligados_no_booking_nao_chegam_ao_stripe(): void
    {
        $this->saveBookingFlags([
            Sale::PAYMENT_DINHEIRO => true,
            Sale::PAYMENT_TRANSFERENCIA => true,
            Sale::PAYMENT_MBWAY_MANUAL => true,
            Sale::PAYMENT_CREDITOS_CARTEIRA => true,
        ]);

        $this->assertSame([], PaymentMethodCatalog::bookingStripeTypes($this->store->id));
    }

    public function test_segue_a_ordem_das_definicoes(): void
    {
        $rows = [
            ['code' => Sale::PAYMENT_MULTIBANCO, 'sort' => 10, 'agenda' => false, 'booking' => true],
            ['code' => Sale::PAYMENT_CARTAO, 'sort' => 20, 'agenda' => false, 'booking' => true],
        ];
        PaymentMethodCatalog::saveFromRequest($rows, $this->store->id);

        $this->assertSame(['multibanco', 'card'], PaymentMethodCatalog::bookingStripeTypes($this->store->id));
    }
}
