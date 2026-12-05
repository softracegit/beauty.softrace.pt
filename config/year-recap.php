<?php

/*
|--------------------------------------------------------------------------
| Year Recap
|--------------------------------------------------------------------------
|
| Que slides vê cada perfil e por que ordem. A segurança não depende só
| desta lista: cada slide valida também, no servidor, se o utilizador o pode
| ver (ver App\Services\YearRecap\Slides\*::allows()).
|
*/

return [

    // Ano anunciado no aviso "novidade" (aparece uma vez a cada utilizador) e no ícone do menu.
    // 0 desliga o aviso e esconde o ícone (o endereço /year-recap continua a abrir, para testes).
    'announce_year' => (int) env('YEAR_RECAP_ANNOUNCE_YEAR', 2026),

    // Os canais (agenda vs booking online) só contam a partir desta data: antes, as marcações
    // vieram importadas do Zappy sem origem (o CRM arrancou a 12 de julho; agosto por segurança).
    // Em anos seguintes já não tem efeito.
    'canais_desde' => env('YEAR_RECAP_CANAIS_DESDE', '2026-08-01'),

    // Minutos em cache para o ano corrente. Anos fechados ficam 30 dias.
    'cache_minutes' => (int) env('YEAR_RECAP_CACHE_MINUTES', 60),

    // Abaixo disto não há história para contar: mostra o ecrã "ainda é cedo".
    'min_marcacoes' => 10,

    // Serviços que contam para "unhas feitas" (procura no nome do serviço e da categoria).
    'nail_keywords' => [
        'unha', 'manicure', 'pedicure', 'verniz', 'gel', 'gelinho', 'acrílico', 'acrilico',
        'fibra', 'nail', 'esmalte', 'francesinha', 'molde', 'tips',
    ],

    // Unhas por serviço (mãos ou pés = 10). É uma estimativa assumida no texto.
    'nails_per_service' => 10,

    'slides' => [
        'admin' => [
            'marcacoes',
            'clientes',
            'retorno',
            'servicos',
            'horario',
            'equipa',
            'canais',
            'faturacao',
            'pagamentos',
            'sms',
        ],
        'rececao' => [
            'marcacoes',
            'marcadas_por_mim',
            'clientes',
            'servicos',
            'horario',
            'equipa',
        ],
        'prestador' => [
            'marcacoes',
            'clientes',
            'retorno',
            'fieis',
            'servicos',
            'unhas',
            'horas',
            'recordes',
            'horario',
        ],
    ],

    // Destaques do último slide (os primeiros 4 disponíveis, por esta ordem).
    'finale_priority' => [
        'marcacoes', 'clientes', 'unhas', 'horas', 'retorno', 'faturacao', 'marcadas_por_mim',
    ],

];
