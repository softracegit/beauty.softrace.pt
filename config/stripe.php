<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Stripe API keys (legado / não usado em runtime)
    |--------------------------------------------------------------------------
    |
    | As chaves de pagamento são configuradas por loja em Definições → Pagamentos
    | ({@see \App\Support\StripeCredentials}). Estes valores .env ficam apenas
    | como referência legada e não são lidos no fluxo de cobrança.
    |
    */

    'key' => env('STRIPE_API_KEY', env('STRIPE_KEY')),

    'secret' => env('STRIPE_API_SECRET', env('STRIPE_SECRET')),

    /*
    |--------------------------------------------------------------------------
    | Webhook signing secret (legado)
    |--------------------------------------------------------------------------
    |
    | O webhook usa os secrets gravados por loja nas Definições.
    |
    */

    'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | API version (opcional)
    |--------------------------------------------------------------------------
    |
    | Recomendado: deixa vazio — o stripe/stripe-php envia a versão compatível com a biblioteca.
    | Só define STRIPE_API_VERSION se copiares um valor exacto do painel Stripe (ex.: 2024-11-20.acacia).
    | Datas inventadas ou versões inválidas fazem falhar o PaymentIntent antes de aparecer o formulário de cartão.
    |
    */

    'api_version' => env('STRIPE_API_VERSION'),

    /*
    | Métodos no checkout público (/booking): vêm de Definições → Pagamentos (coluna Booking),
    | ver PaymentMethodCatalog::bookingStripeTypes. Cada método tem também de estar ligado no Dashboard do Stripe.
    | Multibanco requer EUR e conta elegível; o pagamento é assíncrono (webhook payment_intent.succeeded).
    */

];
