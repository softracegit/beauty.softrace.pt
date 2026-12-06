# Lembretes de marcação (SMS e email)

> Documento inicial — completar quando se trabalhar neste módulo.

## Onde se configura
- **Definições › Lembretes** (`definicoes.lembretes`, `DefinicoesController::lembretes` / `updateLembretes`), por loja.
- Guardado em `CrmSetting` com a chave `reminders.settings` (JSON). Leitura e validação em `App\Services\BookingReminderSettings` (`forStore`, `validateAndNormalize`, `save`). Valores por defeito vêm de `config/booking.php` / `.env`.
- Os limites por execução (`*_max_per_run`) não aparecem na UI: ficam no `.env` ou no valor já guardado.

## Os quatro lembretes
| Lembrete | Comando (corre a cada minuto) | Job | Estados elegíveis |
|---|---|---|---|
| SMS dia anterior | `booking:dispatch-sms-reminders` | `SendBookingReminderSmsJob` | só Agendado (depois de enviar passa a Notificado; o texto pede confirmação com link) |
| Email dia anterior | `booking:dispatch-email-reminders` | `SendBookingEmailReminderJob` | Agendado, Notificado, Confirmado |
| SMS próprio dia | `booking:dispatch-same-day-sms-reminders` | `SendBookingSameDayReminderSmsJob` | Agendado, Notificado, Confirmado* |
| Email próprio dia | `booking:dispatch-same-day-email-reminders` | `SendBookingSameDayEmailReminderJob` | Agendado, Notificado, Confirmado* |

\* Confirmado só se a opção **"Enviar também a marcações já confirmadas"** (`same_day_include_confirmed`, ligada por defeito) estiver ligada. Regra em `BookingReminderSettings::sameDayAllowsStatus()`; aplicada no comando (não despacha) e no job (se a cliente confirmar entretanto, não envia e não marca falha).

Comandos em `routes/console.php`. Cada marcação recebe cada lembrete uma vez: colunas `booking_sms_reminder_*`, `booking_email_reminder_*`, `booking_sms_same_day_*`, `booking_email_same_day_*` (`_sent_at` / `_failed_at`).

## Regras comuns
- **Cliente:** precisa de `notify_sms_booking_reminders` + telefone (SMS) ou `notify_email_booking_reminders` + email (email).
- **Dia anterior:** só entre `day_before_send_start_hour` e `day_before_send_end_hour`, e só depois de `min_minutes_after_created` desde a criação da marcação.
- **Próprio dia:** só quando faltam entre `same_day_lead_min_minutes` e `same_day_lead_max_minutes` para a marcação, e só dentro da janela `same_day_send_start_minutes`–`same_day_send_end_minutes`. As horas são as do negócio (`booking.business_timezone`).
- **SMS para países bloqueados** ao remetente alfanumérico: marca `*_failed_at` sem chamar a Twilio (`PhoneDisplay::isBlockedForAlphanumericSender`).
- **Textos:** `lang/<locale>/booking.php` (`sms.reminder_body`, `sms.same_day_reminder_body`); tom formal para o cliente.
- **Registo:** envios ficam no log de atividade da marcação (`MarcacaoReminderActivityLogger`).

## Cuidados
- Não ativar o cron em staging com credenciais reais de SMS no `.env`.
- Nos testes, fixar `Carbon` **e** `CarbonImmutable` com `setTestNow` numa hora em UTC (os comandos usam `CarbonImmutable::now`); com uma hora em fuso local, as datas lidas da BD mudam de fuso e a janela de antecedência falha.

## Testes
`tests/Feature/Booking/SendBookingSameDayReminderSmsTest.php`, `SameDayReminderConfirmedOptionTest.php`, `tests/Feature/Definicoes/LembretesSettingsTest.php`, `tests/Unit/BookingReminderSettingsTest.php`.
