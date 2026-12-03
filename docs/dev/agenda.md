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
- Estados terminais (faltou/cancelado) pedem motivo (`MarcacaoTerminalReasons`).
- Sugestões para "colar" marcações e reduzir buracos: `MarcacaoGlueSuggestionsService` (usado também no dashboard Ocupação).
