# CRM de estética — contexto para o Claude

Lê isto primeiro. Para o módulo em que vais trabalhar, lê também o ficheiro em `docs/dev/` (índice em `docs/dev/README.md`).
Não leias ficheiros grandes inteiros (ex.: `public/template/js/agenda.js` tem ~17 000 linhas): procura com `grep -n` e lê só o troço.

## Regras de trabalho
- Responder em **português europeu**, tratando o Daniel por **tu**.
- **Nunca fazer commit nem push** sem pedido explícito.
- Fluxo: implementar → correr testes → confirmar que o ficheiro no projeto é a versão esperada (md5) antes de o substituir → enviar resumo curto em PT com a lista de ficheiros.
- Não gerar prints nem verificação visual (Playwright) no final de cada feature, para poupar tokens. Só quando o Daniel pedir.
- Textos do booking (cliente final): tom **formal**.
- Não copiar a BD de produção para staging sem anonimizar. Não ativar o cron em staging com credenciais reais de SMS no `.env`.
- Nunca colocar segredos (passwords, tokens) em ficheiros ou respostas.
- Depois de cada feature, propor a atualização do `.md` do módulo em `docs/dev/`.
- **Ajuda:** uma feature só fica pronta com a ajuda revista. Na proposta, indicar os artigos e prints afetados (`php artisan ajuda:rever <ficheiros alterados>`); entregar código e artigos juntos; no resumo final, uma linha «Ajuda» (artigos alterados, prints a refazer ou «sem impacto»). Pedir autorização antes de refazer prints. Ver `docs/dev/ajuda.md`.

## Stack
- Laravel (PHP) + Blade, Bootstrap, ícones Phosphor (`ph`, `ph-duotone`), gráficos ApexCharts, JS sem framework (`public/template/js/*.js`).
- Template base SmartAdmin (`resources/views/partials/layouts/main.blade.php`).
- Testes: PHPUnit (`tests/Feature`, `tests/Unit`), SQLite em memória.
- Projeto local do Daniel: `D:\xampp\htdocs\workspace\Projetos\Admin` (branch `main`).

## Conceitos-chave (detalhe em `docs/dev/arquitetura.md`)
- **Multi-tenant:** `Organization` (marca) → várias `Store` (lojas). Clientes são por organização; marcações, vendas e agentes por loja. Helpers: `current_store()`, `current_store_id()`, `current_organization_id()`.
- **Perfis** (`User::ROLE_*`): `admin`, `rececao`, `prestador` (técnica/prestador de serviço), `super_admin`, `cliente` (booking). `gerente` e `tecnico` estão deprecados.
- **Hora da loja:** usar sempre `App\Support\StoreBusinessTime` (ex.: `nowForStore($storeId)`), fuso Europe/Lisbon. Datas na BD em UTC.
- **Marcação** = `CalendarEvent` com `event_type = marcacao`. Estados: agendado, notificado, confirmado, chegou, iniciado, terminado, completo, faltou, cancelado, anulado.
- **Modo posto** (`App\Support\CrmPrivacyLock`): bloqueio de privacidade na receção — esconde contactos e dados sensíveis.

## Armadilhas conhecidas
- SQLite: join `sales` ↔ `calendar_events` com filtro de estado é muito lento (sem índice em `sales.calendar_event_id`). Fazer em dois passos: ids dos eventos primeiro, depois `whereIn` em lotes de 900.
- Origem da marcação: `source = online` → booking; `agenda` / `import` / `sistema` → agenda; `null` com linha em `bookings` → booking.
- Testes com `RefreshDatabase`: `Client` precisa de `organization_id` (o route binding é por organização, senão dá 404).
- Em testes, não criar helpers chamados `get()` ou `seed()` (colidem com o `TestCase`).
- Testes: passam todos (dez. 2026), a qualquer hora e também no verão. Uma falha é sempre nova: procurar a causa antes de entregar.
