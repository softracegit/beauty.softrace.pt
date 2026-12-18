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
- Cancelamentos na conta e pelo link do SMS gravam `cancelled_by = cliente`. Os textos automáticos (sem motivo escrito) estão em `MarcacaoTerminalReasons::ONLINE_SEM_MOTIVO`: se mudarem em `lang/`, juntar o novo e manter o antigo.
- Testes: `tests/Feature/Booking/BookingLinkOriginTest`.
- Idiomas: `lang/<locale>/booking.php` (`BookingLocale`). Textos para o cliente: tom formal.
