<?php

namespace Tests\Unit;

use App\Support\StripeIntentMethod;
use Stripe\PaymentIntent;
use Tests\TestCase;

/** Método usado de facto no PaymentIntent (e não o 1.º da lista de permitidos). */
class StripeIntentMethodTest extends TestCase
{
    public function test_mbway_no_booking_com_lista_cartao_e_mbway(): void
    {
        $intent = PaymentIntent::constructFrom([
            'id' => 'pi_t1', 'payment_method_types' => ['card', 'mb_way'], 'payment_method' => 'pm_x',
            'latest_charge' => ['id' => 'ch_1', 'object' => 'charge', 'payment_method_details' => ['type' => 'mb_way']],
        ]);
        $this->assertSame('mb_way', StripeIntentMethod::type($intent));
    }

    public function test_payment_method_expandido(): void
    {
        $intent = PaymentIntent::constructFrom([
            'id' => 'pi_t2', 'payment_method_types' => ['card', 'mb_way'],
            'payment_method' => ['id' => 'pm_1', 'object' => 'payment_method', 'type' => 'card'],
        ]);
        $this->assertSame('card', StripeIntentMethod::type($intent));
    }

    public function test_lista_com_um_so_metodo(): void
    {
        $intent = PaymentIntent::constructFrom(['id' => 'pi_t3', 'payment_method_types' => ['mb_way'], 'payment_method' => 'pm_y']);
        $this->assertSame('mb_way', StripeIntentMethod::type($intent));
    }
}
