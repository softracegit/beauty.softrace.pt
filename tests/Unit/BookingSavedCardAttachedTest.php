<?php

namespace Tests\Unit;

use App\Models\BookingSavedCard;
use PHPUnit\Framework\TestCase;
use Stripe\PaymentMethod;

/** Só se guarda no CRM o cartão que o Stripe associou à cliente (caixa «guardar para compras futuras» marcada). */
class BookingSavedCardAttachedTest extends TestCase
{
    public function test_cartao_associado_a_cliente_conta_como_guardado(): void
    {
        $pm = PaymentMethod::constructFrom(['id' => 'pm_1', 'object' => 'payment_method', 'customer' => 'cus_A']);
        $this->assertTrue(BookingSavedCard::isAttachedToCustomer($pm, 'cus_A'));

        $expanded = PaymentMethod::constructFrom(['id' => 'pm_1', 'object' => 'payment_method', 'customer' => ['id' => 'cus_A', 'object' => 'customer']]);
        $this->assertTrue(BookingSavedCard::isAttachedToCustomer($expanded, 'cus_A'));
    }

    public function test_cartao_usado_uma_vez_ou_de_outra_cliente_nao_conta(): void
    {
        $once = PaymentMethod::constructFrom(['id' => 'pm_2', 'object' => 'payment_method', 'customer' => null]);
        $this->assertFalse(BookingSavedCard::isAttachedToCustomer($once, 'cus_A'));

        $other = PaymentMethod::constructFrom(['id' => 'pm_3', 'object' => 'payment_method', 'customer' => 'cus_B']);
        $this->assertFalse(BookingSavedCard::isAttachedToCustomer($other, 'cus_A'));
        $this->assertFalse(BookingSavedCard::isAttachedToCustomer($other, ''));
    }
}
