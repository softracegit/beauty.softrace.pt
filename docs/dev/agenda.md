# Agenda

## Ficheiros
- Controller: `app/Http/Controllers/CalendarController.php` (marcações, clientes inline, checkout da agenda).
- View principal: `resources/views/agenda/index.blade.php` (passa `agendaPerms` e URLs ao JS).
- Painel do cliente no offcanvas: `resources/views/agenda/partials/oc-client-selected-panel.blade.php` (prefixos `agendaOc` = nova marcação, `eventDetailOc` = marcação existente).
- JS: `public/template/js/agenda.js` (~17 000 linhas — usar `grep -n`).

## Edição inline do cliente no offcanvas
- Campos: `AGENDA_OC_PROFILE_FIELD_KEYS` (name, phone, email, birth_date, nif, origem, profissao, nationality, preferred_schedule, allergies).
- Quem pode editar cada campo: `agendaOcProfileFieldEditable(fieldKey)` no `agenda.js`. Prestador **não** edita `name`, `phone`, `email`.
- Guardar: `PUT agenda/clients/{client}/profile` → `CalendarController::updateClientProfile`. No servidor: prestador recebe 403 se tentar mudar o nome; telemóvel/email do prestador são ignorados.
- Teste: `tests/Feature/Agenda/PrestadorClientNameTest.php`.

## Regras
- Prestador só pode passar a marcação para estados permitidos (`prestadorAllowedStatuses`, por omissão chegou/iniciado).
- Estados terminais (faltou/cancelado) pedem motivo. Só o cancelamento pode avisar o cliente por email; a falta nunca avisa.

## Motivos de cancelamento e falta
- Geridos em Definições › Cancelamentos e faltas (`TerminalReasonController`, view `definicoes/motivos`), por organização (iguais em todas as lojas). Tabela `terminal_reasons`: `status` (cancelado/faltou), `name`, `never_counts_as_incident`, `is_correction`, `is_active`, `sort_order`. «Outra razão» é fixa (não está na tabela) e pede texto.
- Predefinidos: `TerminalReason::ensureDefaultsForOrganization` (as listas de `MarcacaoTerminalReasons`), criados pela migração nas marcas existentes e na 1.ª utilização nas novas. A migração liga as marcações antigas com o mesmo texto (`calendar_events.terminal_reason_id`).
- A marcação guarda o texto da altura (`cancellation_reason`) e o motivo (`terminal_reason_id`). Um motivo usado não se apaga: fica inativo.
- **Nunca conta** (só cancelamentos; uma correção também): `AppointmentCancellationService` com `waives_incident` → como dentro do prazo (créditos), e grava o «não conta» (`incident_waived_at` / `_reason` / `_by_user_id`), o mesmo dos Relatórios. Reativar limpa motivo e «não conta».
- O cancelamento grava onde foi feito em `cancellation_channel` (`agenda` aqui; `conta` e `sms` no booking). Reativar limpa-o.
- **Correção da agenda:** não pergunta quem cancelou (`cancelled_by` null), nunca conta, fica à parte nos dashboards.
- «Quem cancelou?» não tem valor por omissão: o servidor responde 422 «Indique quem cancelou.» se faltar (menos nas correções). Num motivo «Nunca conta» que não é correção continua a perguntar: não muda o resultado, mas conta para o dashboard.
- Modal: `agenda/partials/cancel-marcacao-modal.blade.php` (agenda e agenda v2). Opções vêm de `MarcacaoTerminalReasons::agendaOptions()` (`C.terminalReasons`: label, waives, correction); quadro do resultado em `renderCancelMarcacaoPolicy` (`agenda.js`), com o valor pago de `CancellationPolicyService::previewPayload` (`deposit_paid_*`).
- O booking (cliente) continua a escrever o motivo livremente: não escolhe motivos.
- Testes: `tests/Feature/Agenda/MotivosCancelamentoTest`.
- Sugestões para "colar" marcações e reduzir buracos: `MarcacaoGlueSuggestionsService` (usado também no dashboard Ocupação).
