<?php

/**
 * Router do servidor embutido do PHP para os prints da ajuda, com a data do CRM parada.
 * Uso: PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8123 -t public scripts/ajuda-prints/servidor.php
 */
$root = dirname(__DIR__, 2);
$file = $root.'/public'.urldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (is_file($file)) {
    return false;
}

// Com a data parada no passado, o cookie da sessão nasceria expirado.
$_ENV['SESSION_LIFETIME'] = $_SERVER['SESSION_LIFETIME'] = '5256000';

require $root.'/vendor/autoload.php';
Illuminate\Support\Carbon::setTestNow(Illuminate\Support\Carbon::parse(getenv('AJUDA_AGORA') ?: '2026-12-16 10:00', 'Europe/Lisbon'));

require $root.'/public/index.php';
