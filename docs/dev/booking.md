# Booking (marcação online)

> Documento inicial — completar quando se trabalhar neste módulo.

- Rotas públicas: prefixo `booking/{store:slug}` (middleware `booking`, `booking.locale`), nomes `booking.*`. Área de cliente: `booking.conta.*` (auth + `booking.client`).
- Controllers: `BookingController`, `BookingClientAuthController`, `BookingContactVerificationController` (OTP), `BookingSlotHoldController`, `BookingPaymentController`, `BookingSavedCardController`, `BookingSmsActionController`, `BookingAccountCancelController`, `BookingAccountWalletController`.
- Serviços: `BookingSlotHoldService` (reserva temporária de horário), `OnlineBookingCheckoutService`, `AgendaDepositService` / `DepositPolicy` (sinal), `BookingCartPriceToken` (preço congelado), `BookingOtpSendRateLimiter`.
- Pagamentos: Stripe (cartão e MB Way, `StripeMbwayWaitStatus`).
- Marcações criadas aqui têm `source = online` (contam como "booking" nos dashboards).
- Idiomas: `lang/<locale>/booking.php` (`BookingLocale`). Textos para o cliente: tom formal.
