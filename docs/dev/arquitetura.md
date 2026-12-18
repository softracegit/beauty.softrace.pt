# Arquitetura

## Organizações e lojas
- `Organization` = marca. Tem várias `Store` (lojas), identificadas por `slug`.
- **Clientes** (`Client`) pertencem à organização (`organization_id`) — o mesmo cliente é partilhado entre lojas da marca. Scope: `Client::query()->forOrganization($orgId)`.
- **Marcações** (`CalendarEvent`), **vendas** (`Sale`), **agentes** (`Agent`) e caixa são por loja (`store_id`).
- `Agent` liga um `User` a uma loja (uma técnica que mudou de loja tem um agente em cada). Dados de uma técnica "de sempre" devem juntar todos os seus agentes/lojas.
- Loja atual: `current_store()` / `current_store_id()` (sessão `SetCurrentStore::SESSION_KEY`). Organização: `current_organization_id()`.
- Filtro de loja nos dashboards: `StoreContextPreference` + partial `store-context-filter` (admin pode ver "todas as lojas" = total da marca).
- O filtro dos dashboards e relatórios fica guardado à parte da loja da agenda (sessão `store_filter` + cookie `crm_store_filter`) e só muda quando vem `?loja=` nessas páginas (`StoreContextPreference::rememberFilter`). Mudar de loja na agenda, ou abrir uma marcação de outra loja, não o altera. Escolher uma loja concreta no seletor do dashboard também muda a loja da agenda; «Todas» não.

## Perfis (`App\Models\User`)
| Role | Quem | Notas |
|---|---|---|
| `admin` | Dono/gestão | Vê tudo, incluindo faturação |
| `rececao` | Receção | Agenda da loja, clientes, caixa |
| `prestador` | Técnica / prestador de serviço | Vê sobretudo a sua agenda; contactos do cliente mascarados (`ClientContactMask`); **não pode alterar telemóvel, email nem nome do cliente**; sem "ver ficha" nem "trocar cliente" |
| `super_admin` | Plataforma | Rotas `super-admin.*` |
| `cliente` | Cliente final | Só booking (`conta.*`) |

`isPrestador()` é o teste usado nos controllers. Na agenda, as permissões chegam ao JS em `agendaPerms` (ex.: `isPrestador`, `canViewClientContacts`).

## Horas e datas
- BD em UTC. Mostrar/calcular na hora da loja com `StoreBusinessTime::nowForStore($storeId)`; formatar com `App\Support\DateTimeDisplay`.
- Horário semanal da loja: `$store->normalizedWeeklySchedule()`; feriados: `PortugueseNationalHolidays`.

## Modo posto (`CrmPrivacyLock`)
- Bloqueio de privacidade para o computador da receção: esconde dados sensíveis (contactos, faturação). No `<body>` aparece a classe `crm-privacy-locked`.
- Rotas em `crm-privacy-lock.*`. O Year Recap e outras páginas sensíveis respeitam este bloqueio.

## Pastas principais
- Controllers: `app/Http/Controllers` (`CalendarController` = agenda, `DashboardController` = dashboards, `BookingController`, `RelatoriosController`, `YearRecapController`).
- Serviços: `app/Services` (dashboards em `app/Services/Dashboard/`), utilitários em `app/Support`.
- Views: `resources/views/<módulo>`; JS da agenda: `public/template/js/agenda.js`.
- Integrações: Vendus (faturação, `VendusInvoiceService`), Twilio (SMS, `TwilioSmsService`), Stripe (pagamentos/MB Way no booking).
