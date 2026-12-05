# Testes e dados de teste

## Testes
- `php artisan test` (ou `--filter=nome`). Pastas por módulo em `tests/Feature/*` e `tests/Unit`.
- Padrão de fixture: criar `Organization`, `Store`, `User` (com role) + `Agent` na loja, `$user->stores()->sync(...)`, e pedir com `withSession([SetCurrentStore::SESSION_KEY => $store->id])`.
- Há testes dependentes da data atual que podem falhar consoante o dia; confirmar se a falha já existia antes de mexer.

## Seeders de dados de teste (dashboards)
- `DashboardTestDataSeeder`: ~9 000 marcações (jan. do ano anterior até +3 semanas), 4 técnicas, 120 clientes. `SEED_STORE=<slug> php artisan db:seed --class=DashboardTestDataSeeder`.
- `DashboardTestDataCleanupSeeder`: apaga só o que tem as marcas de teste (emails `@seed.local`, faturas `SEED/`, descrição `[seed-dashboard]`).
- Ambos recusam correr com `APP_ENV=production` e não são chamados pelo `DatabaseSeeder`.

## Verificação visual
- Playwright, viewport desktop 1440×900 e mobile 390×844, página inteira; fechar o aviso do Year Recap se aparecer.
- Verificar overflow em mobile (tabs, tabelas, barras de progresso).
