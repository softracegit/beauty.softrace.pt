<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;

/**
 * Método que a cliente usou de facto num PaymentIntent («card», «mb_way», …).
 * payment_method_types é a lista de métodos permitidos (no booking: cartão e MB WAY), não o usado.
 */
final class StripeIntentMethod
{
    public static function type(PaymentIntent $intent, ?int $storeId = null): string
    {
        $types = is_array($intent->payment_method_types ?? null) ? array_values($intent->payment_method_types) : [];
        if (count($types) === 1) {
            return strtolower((string) $types[0]);
        }

        $pm = $intent->payment_method ?? null;
        if (is_object($pm) && is_string($pm->type ?? null) && $pm->type !== '') {
            return strtolower($pm->type);
        }

        $charge = $intent->latest_charge ?? null;
        $details = is_object($charge) ? ($charge->payment_method_details ?? null) : null;
        if (is_object($details) && is_string($details->type ?? null) && $details->type !== '') {
            return strtolower($details->type);
        }

        if (is_string($pm) && $pm !== '') {
            try {
                if ($storeId) {
                    StripeCredentials::configureSdk($storeId);
                }
                $type = (string) (PaymentMethod::retrieve($pm)->type ?? '');
                if ($type !== '') {
                    return strtolower($type);
                }
            } catch (\Throwable $e) {
                Log::warning('Stripe: não foi possível ler o método de pagamento do intent.', [
                    'payment_intent' => $intent->id ?? null,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return isset($types[0]) ? strtolower((string) $types[0]) : '';
    }
}
