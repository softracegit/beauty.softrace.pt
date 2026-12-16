<?php

/*
|--------------------------------------------------------------------------
| Acessos restritos a utilizadores concretos (IDs separados por vírgula no .env)
|--------------------------------------------------------------------------
*/
return [

    // Agenda → «Pago» → «Anular pagamento» (além disso, o utilizador tem de ser admin).
    'annul_payment_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('CRM_ANNUL_PAYMENT_USER_IDS', '1'))))),

];
