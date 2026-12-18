<?php

namespace App\Services;

use App\Exceptions\AppointmentCancellationException;
use App\Models\Booking;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\ClientWalletTransaction;
use App\Models\User;
use App\Notifications\AppointmentNotification;
use App\Notifications\ClientAppointmentCancelledNotification;
use App\Support\BookingLocale;
use App\Support\StoreBusinessTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class AppointmentCancellationService
{
    public function __construct(
        private CancellationPolicyService $policyService,
        private ClientWalletService $walletService,
        private ReceptionBookingNotifier $receptionBookingNotifier,
    ) {}

    /**
     * Cancela uma marcação aplicando a política de aviso e crédito na carteira quando aplicável.
     *
     * @param  array{
     *     cancellation_reason?: string|null,
     *     cancellation_type?: string|null,
     *     notify_client?: bool,
     *     notify_team?: bool,
     *     previous_status?: string|null,
     *     from_public_booking?: bool,
     *     block_if_outside_notice_period?: bool,
     *     created_by_type?: string,
     *     created_by_user_id?: int|null,
     *     cancelled_by?: string|null,
     *     notice_override?: bool,
     *     terminal_reason_id?: int|null,
     *     waives_incident?: bool,
     *     channel?: string|null,
     * }  $options  `waives_incident`: o motivo nunca conta como falta (Definições) → como dentro do prazo, e fica «não conta».
     */
    public function cancel(CalendarEvent $event, array $options = []): AppointmentCancellationResult
    {
        $event = $this->loadCancellationRelations($event);

        if (($event->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            throw new AppointmentCancellationException(
                'Apenas marcações podem ser canceladas por este fluxo.',
                AppointmentCancellationException::NOT_MARCACAO,
            );
        }

        if ($event->isMarcacaoStatusLocked()) {
            $status = (string) ($event->status ?? '');

            if ($status === CalendarEvent::STATUS_CANCELADO) {
                return new AppointmentCancellationResult(
                    event: $event,
                    policy: $this->policyService->resolveForEvent($event),
                    walletCredited: (int) ($event->wallet_credit_amount_cents ?? 0) > 0,
                    walletCreditAmountCents: (int) ($event->wallet_credit_amount_cents ?? 0),
                    alreadyCancelled: true,
                );
            }

            throw new AppointmentCancellationException(
                'Esta marcação já não pode ser cancelada.',
                AppointmentCancellationException::STATUS_LOCKED,
            );
        }

        $policy = $this->policyService->resolveForEvent($event);

        $blockClientRules = (bool) ($options['block_if_outside_notice_period'] ?? false);
        if ($blockClientRules && ! $policy->canCancelOnline()) {
            throw new AppointmentCancellationException(
                (string) __('booking.validation.cancel_too_late_contact_store', [
                    'deadline' => $policy->deadlineFormatted(),
                ]),
                AppointmentCancellationException::PAST_ONLINE_CUTOFF,
            );
        }

        $reason = trim((string) ($options['cancellation_reason'] ?? ''));
        $cancellationType = (string) ($options['cancellation_type'] ?? CalendarEvent::STATUS_CANCELADO);
        $createdByType = (string) ($options['created_by_type'] ?? ClientWalletTransaction::CREATED_BY_SYSTEM);
        $createdByUserId = isset($options['created_by_user_id']) ? (int) $options['created_by_user_id'] : null;

        // Agenda: quem cancelou e correção do prazo pela receção (a cliente avisou a tempo, registo feito depois).
        $cancelledBy = in_array($options['cancelled_by'] ?? null, [CalendarEvent::CANCELLED_BY_CLIENT, CalendarEvent::CANCELLED_BY_STORE], true)
            ? (string) $options['cancelled_by']
            : null;
        $waivesIncident = (bool) ($options['waives_incident'] ?? false);
        $noticeOverridden = ! $waivesIncident
            && $cancelledBy === CalendarEvent::CANCELLED_BY_CLIENT
            && (bool) ($options['notice_override'] ?? false)
            && ! $policy->isWithinNoticePeriod;
        // A loja cancelou, o motivo não conta como falta ou a cliente avisou a tempo: conta como «dentro do prazo» (créditos e sem falta).
        $withinNotice = $cancelledBy === CalendarEvent::CANCELLED_BY_STORE || $waivesIncident || $noticeOverridden || $policy->isWithinNoticePeriod;

        $walletTransaction = null;
        $walletCreditCents = 0;
        $refundReserva = false;

        $result = DB::transaction(function () use (
            $event,
            $policy,
            $cancelledBy,
            $noticeOverridden,
            $withinNotice,
            $waivesIncident,
            $reason,
            $cancellationType,
            $createdByType,
            $createdByUserId,
            $options,
            &$walletTransaction,
            &$walletCreditCents,
            &$refundReserva,
        ): AppointmentCancellationResult {
            $locked = CalendarEvent::query()
                ->whereKey($event->id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked = $this->loadCancellationRelations($locked);

            if ($locked->isMarcacaoStatusLocked()) {
                if ((string) ($locked->status ?? '') === CalendarEvent::STATUS_CANCELADO) {
                    return new AppointmentCancellationResult(
                        event: $locked,
                        policy: $policy,
                        walletCredited: (int) ($locked->wallet_credit_amount_cents ?? 0) > 0,
                        walletCreditAmountCents: (int) ($locked->wallet_credit_amount_cents ?? 0),
                        alreadyCancelled: true,
                    );
                }

                throw new AppointmentCancellationException(
                    'Esta marcação já não pode ser cancelada.',
                    AppointmentCancellationException::STATUS_LOCKED,
                );
            }

            if ($withinNotice && $policy->hasPaidDeposit && $policy->eligibleDepositCreditCents > 0) {
                $client = $locked->client;
                if ($client instanceof Client) {
                    $booking = $locked->onlineBooking;
                    $creditCents = $this->resolveCreditCents($policy->eligibleDepositCreditCents, $booking);

                    if ($creditCents > 0) {
                        $walletTransaction = $this->walletService->credit(
                            $client,
                            $creditCents,
                            ClientWalletTransaction::TYPE_CREDIT_CANCELLATION_IN_POLICY,
                            ClientWalletService::idempotencyKeyForCancellation((int) $locked->id),
                            [
                                'calendar_event_id' => $locked->id,
                                'booking_id' => $booking?->id,
                                'description' => $this->walletCreditDescription($locked),
                                'metadata' => [
                                    'notice_hours' => $policy->noticeHoursApplied,
                                    'within_notice_period' => true,
                                ],
                                'created_by_type' => $createdByType,
                                'created_by_user_id' => $createdByUserId,
                            ],
                        );
                        $walletCreditCents = $creditCents;
                        $refundReserva = true;
                    }
                }
            }

            $locked->forceFill([
                'status' => CalendarEvent::STATUS_CANCELADO,
                'cancellation_type' => $cancellationType,
                'cancellation_reason' => $reason !== '' ? $reason : null,
                'terminal_reason_id' => isset($options['terminal_reason_id']) ? (int) $options['terminal_reason_id'] : null,
                'cancellation_notes' => trim((string) ($options['cancellation_notes'] ?? '')) ?: null,
                'avisou_dentro_prazo' => $withinNotice,
                'cancelled_by' => $cancelledBy,
                // Onde foi feito: agenda, conta (área de cliente) ou sms (link do SMS/email).
                'cancellation_channel' => in_array($options['channel'] ?? null, [CalendarEvent::CANCEL_CHANNEL_AGENDA, CalendarEvent::CANCEL_CHANNEL_CONTA, CalendarEvent::CANCEL_CHANNEL_SMS], true)
                    ? $options['channel'] : null,
                'notice_overridden' => $noticeOverridden,
                'refund_reserva' => $refundReserva,
                'cancellation_evaluated_at' => $policy->evaluatedAtLocal->copy()->utc(),
                'cancellation_notice_hours_applied' => $policy->noticeHoursApplied,
                'wallet_credit_amount_cents' => $walletCreditCents > 0 ? $walletCreditCents : null,
            ] + ($waivesIncident ? [
                // Igual ao «não conta» dos Relatórios: fica visível na ficha e no histórico de faltas.
                'incident_waived_at' => now(),
                'incident_waived_reason' => mb_substr('Motivo «'.$reason.'» não conta como falta', 0, 255),
                'incident_waived_by_user_id' => $createdByUserId,
            ] : []))->save();

            $previousStatus = (string) ($options['previous_status'] ?? $event->status ?? CalendarEvent::STATUS_AGENDADO);
            $fromPublicBooking = (bool) ($options['from_public_booking'] ?? ($locked->onlineBooking !== null));

            if ($this->shouldSendCancellationNotifications($locked)) {
                if ((bool) ($options['notify_client'] ?? false)) {
                    $this->notifyClient($locked);
                }
                if ((bool) ($options['notify_team'] ?? false)) {
                    $this->notifyTeamOnCancellation($locked, $previousStatus, $fromPublicBooking);
                }
            }

            return new AppointmentCancellationResult(
                event: $locked->fresh(['client', 'onlineBooking', 'store']),
                policy: $policy,
                walletCredited: $walletCreditCents > 0,
                walletCreditAmountCents: $walletCreditCents,
                walletTransaction: $walletTransaction,
            );
        });

        // Histórico da marcação: quem cancelou, motivo, prazo e o que aconteceu ao pré-pagamento.
        if (! $result->alreadyCancelled) {
            try {
                app(MarcacaoPaymentActivityLogger::class)->logCancelamento(
                    $result->event,
                    $policy->hasPaidDeposit,
                    $policy->eligibleDepositCreditCents,
                    $result->walletCreditAmountCents,
                    $policy->deadlineFormatted(),
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $result;
    }

    public function shouldSendCancellationNotifications(CalendarEvent $event): bool
    {
        if (($event->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            return false;
        }

        if ($event->start_at === null) {
            return true;
        }

        $storeId = (int) ($event->store_id ?? 0);
        if ($storeId <= 0) {
            return ! $event->start_at->isPast();
        }

        $tz = StoreBusinessTime::timezoneForStore($storeId);
        $startLocal = $event->start_at->copy()->timezone($tz);

        return $startLocal->gt(StoreBusinessTime::nowForStore($storeId));
    }

    private function loadCancellationRelations(CalendarEvent $event): CalendarEvent
    {
        $event->loadMissing(['client', 'onlineBooking', 'store']);

        return $event;
    }

    private function resolveCreditCents(int $eligibleCents, ?Booking $booking): int
    {
        if ($eligibleCents <= 0) {
            return 0;
        }

        if (! $booking instanceof Booking) {
            return $eligibleCents;
        }

        $paidCents = (int) round(((float) ($booking->paid_amount ?? 0)) * 100);

        return min($eligibleCents, max(0, $paidCents));
    }

    private function walletCreditDescription(CalendarEvent $event): string
    {
        $start = $event->start_at
            ? $event->start_at->copy()->timezone(
                $this->policyService->businessTimezoneForStore((int) ($event->store_id ?? 0) ?: null)
            )->format('d/m/Y H:i')
            : '';

        return $start !== ''
            ? 'Crédito por cancelamento da marcação de '.$start
            : 'Crédito por cancelamento da marcação';
    }

    private function notifyClient(CalendarEvent $event): void
    {
        if (! $this->shouldSendCancellationNotifications($event)) {
            return;
        }

        $client = $event->client;
        $email = $client?->email;

        if (
            ! $client
            || ! (bool) ($client->notify_email_booking_updates ?? true)
            || ! $email
            || ! filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            return;
        }

        try {
            Notification::route('mail', $email)
                ->notify(
                    (new ClientAppointmentCancelledNotification($event->id))
                        ->locale(BookingLocale::emailLocale())
                );
        } catch (\Throwable $e) {
            Log::warning('Falha ao enviar email de cancelamento ao cliente.', [
                'calendar_event_id' => $event->id,
                'client_email' => $email,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function notifyTeamOnCancellation(
        CalendarEvent $event,
        string $previousStatus,
        bool $fromPublicBooking,
    ): void {
        if (! $this->shouldSendCancellationNotifications($event)) {
            return;
        }

        $technicianUserId = (int) ($event->user_id ?? 0);
        if ($technicianUserId > 0) {
            $technician = User::query()->find($technicianUserId);
            if ($technician instanceof User) {
                try {
                    $technician->notify(new AppointmentNotification(
                        (int) $event->id,
                        'status_changed',
                        $previousStatus !== '' ? $previousStatus : null,
                        $fromPublicBooking,
                    ));
                } catch (\Throwable $e) {
                    Log::warning('Falha ao notificar técnica sobre cancelamento.', [
                        'calendar_event_id' => $event->id,
                        'recipient_user_id' => $technician->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $this->receptionBookingNotifier->notifyCancellation(
            $event,
            $previousStatus !== '' ? $previousStatus : null,
            $fromPublicBooking,
        );
    }
}
