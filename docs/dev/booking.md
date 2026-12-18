# Booking (marcação online)

> Documento inicial — completar quando se trabalhar neste módulo.

- Rotas públicas: prefixo `booking/{store:slug}` (middleware `booking`, `booking.locale`), nomes `booking.*`. Área de cliente: `booking.conta.*` (auth + `booking.client`).
- Controllers: `BookingController`, `BookingClientAuthController`, `BookingContactVerificationController` (OTP), `BookingSlotHoldController`, `BookingPaymentController`, `BookingSavedCardController`, `BookingSmsActionController`, `BookingAccountCancelController`, `BookingAccountWalletController`.
- Serviços: `BookingSlotHoldService` (reserva temporária de horário), `OnlineBookingCheckoutService`, `AgendaDepositService` / `DepositPolicy` (sinal), `BookingCartPriceToken` (preço congelado), `BookingOtpSendRateLimiter`.
- Pagamentos: Stripe (cartão e MB Way, `StripeMbwayWaitStatus`).
- Sessão expirada: `/conta` e `/sair` voltam ao início do booking (`redirectGuestsTo` em `bootstrap/app.php`), nunca ao login do CRM.
- Marcações criadas aqui têm `source = online` (contam como "booking" nos dashboards).
- **Link de entrada** (`App\Support\BookingLinkOrigin`): cada marcação online guarda `booking_link` (`geral` / `tecnica`) e `booking_link_agent_id` (`agents.id` do link). Conta o último link aberto; null = sem registo (antigas ou sem link aberto), nunca «geral». `marcacao_source` não muda.
  - Sessão `booking.link_origin.{loja}`, gravada em `BookingController::index` / `indexForAgent`. É à parte de `booking.preset_agent_id.{loja}`, que comanda o fluxo e se apaga a meio.
  - Sem pagamento: lida da sessão em `confirmWithoutPayment`. Com pagamento: vai em `bookings.request_payload.link_origin` (`createIntent`) e é lida em `finalizeChargedBookingLocked` (browser e tarefa agendada).
  - «Nova marcação» dentro do booking abre a página geral, por isso conta como link geral.
- Cancelamentos na conta e pelo link do SMS gravam `cancelled_by = cliente` e `cancellation_channel` (`conta` / `sms`; a agenda grava `agenda`).
- A razão do cancelamento é obrigatória nos dois sítios (desde dez. 2026), com `App\Rules\MeaningfulText`: pelo menos 2 palavras a sério (2+ letras, uma vogal, não a mesma letra repetida) e 10 letras. Recusa «xxx xx xxxxxxx xx», «teste teste», «ok ok». Com erro, a janela volta a abrir com o texto (conta: `cancel_event_id`; SMS: redireciona para `booking.sms.manage`). No dashboard estes textos ficam em «Outros motivos».
- Os textos automáticos antigos (sem motivo escrito) estão em `MarcacaoTerminalReasons::ONLINE_SEM_MOTIVO` e continuam a contar como «Cancelado online, sem motivo» nas marcações antigas.
- Testes: `tests/Feature/Booking/CancelReasonRequiredTest`, `tests/Unit/Rules/MeaningfulTextTest`.
- Testes: `tests/Feature/Booking/BookingLinkOriginTest`.
- Idiomas: `lang/<locale>/booking.php` (`BookingLocale`). Textos para o cliente: tom formal.
