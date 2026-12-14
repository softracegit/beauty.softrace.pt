<?php

use App\Jobs\SendBookingEmailReminderJob;
use App\Jobs\SendBookingReminderSmsJob;
use App\Jobs\SendBookingSameDayEmailReminderJob;
use App\Jobs\SendBookingSameDayReminderSmsJob;
use App\Models\CalendarEvent;
use App\Models\CrmSetting;
use App\Services\BookingReminderSettings;
use App\Services\ClientWalletService;
use App\Services\VendusApiService;
use App\Services\VendusPaymentMethodResolver;
use App\Services\ZappyImport\ZappyImportService;
use App\Support\PhoneDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('vendus:test-connection', function (VendusApiService $vendus) {
    $this->comment('A testar ligacao a API Vendus...');

    $result = $vendus->testConnection();

    if ($result['ok']) {
        $this->info($result['message'].' (HTTP '.$result['status'].')');

        return self::SUCCESS;
    }

    $this->error($result['message'].' (HTTP '.$result['status'].')');

    return self::FAILURE;
})->purpose('Testa autenticacao e acesso a API Vendus');

Artisan::command('vendus:list-payment-methods', function (VendusPaymentMethodResolver $resolver) {
    if ((string) config('services.vendus.api_key') === '' || (string) config('services.vendus.base_url') === '') {
        $this->error('Configure VENDUS_API_KEY e VENDUS_BASE_URL no .env.');

        return self::FAILURE;
    }

    if ((bool) config('services.vendus.simulate', false)) {
        $this->warn('VENDUS_SIMULATE=true: a listagem ainda chama a API; em alternativa desative para testes reais.');
    }

    $rows = $resolver->listPaymentMethods();
    if ($rows === []) {
        $this->warn('Nenhum meio de pagamento devolvido (ou falha na API). Verifique os logs.');

        return self::FAILURE;
    }

    $this->table(
        ['id', 'title', 'type', 'status'],
        array_map(static function (array $r): array {
            return [
                (string) ($r['id'] ?? ''),
                (string) ($r['title'] ?? ''),
                (string) ($r['type'] ?? ''),
                (string) ($r['status'] ?? ''),
            ];
        }, $rows)
    );

    $this->line('');
    $this->comment('Mapeamento interno: dinheiro→NU, mbway→MBWAY, multibanco→MB, transferencia→TB, cartao/cartao_tpa→CC/CD, outro→OU.');
    $this->comment('Override fixo no .env: VENDUS_PAYMENT_METHOD_ID=<id>');

    return self::SUCCESS;
})->purpose('Lista meios de pagamento Vendus (ids para FR / debug)');

Artisan::command('booking:dispatch-sms-reminders', function () {
    $tz = (string) config('booking.business_timezone', config('app.timezone', 'UTC'));
    $nowLocal = CarbonImmutable::now($tz);
    $nowUtc = CarbonImmutable::now('UTC');
    $hourLocal = (int) $nowLocal->format('G');
    $settingsByStore = [];
    $dispatchedByStore = [];

    // «Amanhã» civil na timezone de negócio: regra de recurso para marcações feitas já dentro do prazo de cancelamento.
    $tomorrowStartLocal = $nowLocal->addDay()->startOfDay();
    $tomorrowEndLocal = $tomorrowStartLocal->addDay();
    $tomorrowStartUtc = $tomorrowStartLocal->utc();
    $tomorrowEndUtc = $tomorrowEndLocal->utc();
    $noticeByStore = [];

    $count = 0;
    $skippedDisabled = 0;
    $skippedWindow = 0;
    $skippedTooSoon = 0;
    $skippedNotYet = 0;
    $blockedCountry = 0;
    $failed = 0;

    // Candidatas: os próximos 15 dias (antecedência máx. 7 dias + prazo de cancelamento); o filtro fino é por loja.
    CalendarEvent::query()
        ->where('event_type', CalendarEvent::TYPE_MARCACAO)
        ->where('status', CalendarEvent::STATUS_AGENDADO)
        ->whereNull('booking_sms_reminder_sent_at')
        ->whereNull('booking_sms_reminder_failed_at')
        ->where('start_at', '>', $nowUtc)
        ->where('start_at', '<', $nowUtc->addDays(15))
        ->whereHas('client', function ($q): void {
            $q->where('notify_sms_booking_reminders', true)
                ->whereNotNull('phone')
                ->where('phone', '!=', '');
        })
        ->with(['client:id,phone'])
        ->select(['id', 'store_id', 'start_at', 'created_at', 'client_id'])
        ->orderBy('id')
        ->chunkById(100, function ($events) use (
            &$count,
            &$skippedDisabled,
            &$skippedWindow,
            &$skippedTooSoon,
            &$skippedNotYet,
            &$blockedCountry,
            &$failed,
            &$settingsByStore,
            &$dispatchedByStore,
            &$noticeByStore,
            $nowUtc,
            $hourLocal,
            $tomorrowStartUtc,
            $tomorrowEndUtc
        ): bool {
            foreach ($events as $event) {
                $storeId = (int) ($event->store_id ?? 0);
                $settings = $settingsByStore[$storeId] ??= BookingReminderSettings::forStore($storeId > 0 ? $storeId : null);
                if (! $settings['sms_day_before_enabled']) {
                    $skippedDisabled++;

                    continue;
                }
                // Sai a partir de «fim do prazo de cancelamento − X h», para a cliente ainda poder cancelar sem custos.
                // Se a marcação foi feita já dentro do prazo, fica a regra antiga: SMS no dia anterior.
                $noticeHours = $noticeByStore[$storeId] ??= CrmSetting::bookingCancellationNoticeHours($storeId > 0 ? $storeId : null);
                $startUtc = $event->start_at->copy()->utc();
                $deadlineUtc = $startUtc->copy()->subHours(max(0, $noticeHours));
                $targetUtc = BookingReminderSettings::confirmSmsTargetUtc($settings, $startUtc, $noticeHours);
                $beforeDeadline = $nowUtc->lt($deadlineUtc);
                $dueEarly = $beforeDeadline && $nowUtc->gte($targetUtc);
                $dueFallback = ! $beforeDeadline
                    && $startUtc->gte($tomorrowStartUtc)
                    && $startUtc->lt($tomorrowEndUtc);
                if (! $dueEarly && ! $dueFallback) {
                    $skippedNotYet++;

                    continue;
                }
                if (! BookingReminderSettings::isWithinDayBeforeSendWindow($settings, $hourLocal)) {
                    $skippedWindow++;

                    continue;
                }
                $maxPerRun = (int) $settings['sms_day_before_max_per_run'];
                $storeCount = (int) ($dispatchedByStore[$storeId] ?? 0);
                if ($storeCount >= $maxPerRun) {
                    continue;
                }
                $minMinutesAfterCreated = (int) $settings['min_minutes_after_created'];
                if ($minMinutesAfterCreated > 0) {
                    $createdBeforeUtc = $nowUtc->subMinutes($minMinutesAfterCreated);
                    if ($event->created_at === null || $event->created_at->gt($createdBeforeUtc)) {
                        $skippedTooSoon++;

                        continue;
                    }
                }
                $phone = $event->client?->phone;
                if (is_string($phone) && PhoneDisplay::isBlockedForAlphanumericSender($phone)) {
                    $updated = CalendarEvent::query()
                        ->whereKey($event->id)
                        ->whereNull('booking_sms_reminder_sent_at')
                        ->whereNull('booking_sms_reminder_failed_at')
                        ->update(['booking_sms_reminder_failed_at' => now()]);
                    if ($updated > 0) {
                        $blockedCountry++;
                        Log::info('booking_sms_reminder_blocked_destination_country', [
                            'calendar_event_id' => (int) $event->id,
                            'reason' => 'blocked_destination_country',
                        ]);
                    }

                    continue;
                }
                try {
                    SendBookingReminderSmsJob::dispatch((int) $event->id);
                    $dispatchedByStore[$storeId] = $storeCount + 1;
                    $count++;
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('booking_sms_reminder_dispatch_failed', [
                        'calendar_event_id' => (int) $event->id,
                        'message' => $e->getMessage(),
                'exception' => get_class($e),
                    ]);
                }
            }

            return true;
        });

    $this->info(sprintf(
        'SMS lembretes despachados: %d (antes do fim do prazo de cancelamento, ou amanhã %s se já dentro do prazo; TZ=%s; ainda não=%d; desligados=%d; fora janela=%d; adiados delay=%d; país bloqueado=%d; falhas=%d)',
        $count,
        $tomorrowStartLocal->format('Y-m-d'),
        $tz,
        $skippedNotYet,
        $skippedDisabled,
        $skippedWindow,
        $skippedTooSoon,
        $blockedCountry,
        $failed
    ));

    return self::SUCCESS;
})->purpose('Despacha o SMS de confirmação antes do fim do prazo de cancelamento (ou no dia anterior, se já dentro do prazo)');

Schedule::command('booking:dispatch-sms-reminders')
    ->everyMinute()
    // Expiração curta: se o processo morrer a meio, o lock não bloqueia o resto do dia
    // (default do Laravel é 1440 min = 24h — causa «No scheduled commands are ready to run»).
    ->withoutOverlapping(5);

Artisan::command('booking:dispatch-same-day-sms-reminders', function () {
    $tz = (string) config('booking.business_timezone', config('app.timezone', 'UTC'));
    $nowLocal = CarbonImmutable::now($tz);
    $nowUtc = CarbonImmutable::now('UTC');
    $minutesNow = ((int) $nowLocal->format('G')) * 60 + (int) $nowLocal->format('i');

    // Janela SQL ampla; filtro fino de lead/janela por loja no loop.
    $leadWindowStartUtc = $nowUtc->addMinutes(1);
    $leadWindowEndUtc = $nowUtc->addMinutes(1440);
    $todayStartLocal = $nowLocal->startOfDay();
    $todayEndLocal = $todayStartLocal->addDay();
    $todayStartUtc = $todayStartLocal->utc();
    $todayEndUtc = $todayEndLocal->utc();

    $count = 0;
    $skippedDisabled = 0;
    $skippedWindow = 0;
    $skippedLead = 0;
    $blockedCountry = 0;
    $failed = 0;
    $settingsByStore = [];
    $dispatchedByStore = [];

    CalendarEvent::query()
        ->where('event_type', CalendarEvent::TYPE_MARCACAO)
        ->whereIn('status', SendBookingSameDayReminderSmsJob::ELIGIBLE_STATUSES)
        ->whereNull('booking_sms_same_day_sent_at')
        ->whereNull('booking_sms_same_day_failed_at')
        ->where('start_at', '>=', $todayStartUtc)
        ->where('start_at', '<', $todayEndUtc)
        ->where('start_at', '>=', $leadWindowStartUtc)
        ->where('start_at', '<=', $leadWindowEndUtc)
        ->whereHas('client', function ($q): void {
            $q->where('notify_sms_booking_reminders', true)
                ->whereNotNull('phone')
                ->where('phone', '!=', '');
        })
        ->with(['client:id,phone'])
        ->select(['id', 'store_id', 'start_at', 'client_id', 'status'])
        ->orderBy('id')
        ->chunkById(100, function ($events) use (
            &$count,
            &$skippedDisabled,
            &$skippedWindow,
            &$skippedLead,
            &$blockedCountry,
            &$failed,
            &$settingsByStore,
            &$dispatchedByStore,
            $nowUtc,
            $minutesNow
        ): bool {
            foreach ($events as $event) {
                $storeId = (int) ($event->store_id ?? 0);
                $settings = $settingsByStore[$storeId] ??= BookingReminderSettings::forStore($storeId > 0 ? $storeId : null);
                if (! $settings['sms_same_day_enabled']) {
                    $skippedDisabled++;

                    continue;
                }
                if (! BookingReminderSettings::sameDayAllowsStatus($settings, (string) $event->status)) {
                    $skippedDisabled++;

                    continue;
                }
                if (! BookingReminderSettings::isWithinSameDaySendWindow($settings, $minutesNow)) {
                    $skippedWindow++;

                    continue;
                }
                $leadMin = (int) $settings['same_day_lead_min_minutes'];
                $leadMax = max($leadMin, (int) $settings['same_day_lead_max_minutes']);
                $startAt = $event->start_at;
                $leadStart = $nowUtc->addMinutes($leadMin);
                $leadEnd = $nowUtc->addMinutes($leadMax);
                if ($startAt === null || $startAt->lt($leadStart) || $startAt->gt($leadEnd)) {
                    $skippedLead++;

                    continue;
                }
                $maxPerRun = (int) $settings['sms_same_day_max_per_run'];
                $storeCount = (int) ($dispatchedByStore[$storeId] ?? 0);
                if ($storeCount >= $maxPerRun) {
                    continue;
                }
                $phone = $event->client?->phone;
                if (is_string($phone) && PhoneDisplay::isBlockedForAlphanumericSender($phone)) {
                    $updated = CalendarEvent::query()
                        ->whereKey($event->id)
                        ->whereNull('booking_sms_same_day_sent_at')
                        ->whereNull('booking_sms_same_day_failed_at')
                        ->update(['booking_sms_same_day_failed_at' => now()]);
                    if ($updated > 0) {
                        $blockedCountry++;
                        Log::info('booking_sms_same_day_blocked_destination_country', [
                            'calendar_event_id' => (int) $event->id,
                            'reason' => 'blocked_destination_country',
                        ]);
                    }

                    continue;
                }
                try {
                    SendBookingSameDayReminderSmsJob::dispatch((int) $event->id);
                    $dispatchedByStore[$storeId] = $storeCount + 1;
                    $count++;
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('booking_sms_same_day_dispatch_failed', [
                        'calendar_event_id' => (int) $event->id,
                        'message' => $e->getMessage(),
                'exception' => get_class($e),
                    ]);
                }
            }

            return true;
        });

    $this->info(sprintf(
        'SMS mesmo dia despachados: %d (hoje %s; TZ=%s; desligados=%d; fora janela=%d; fora lead=%d; país bloqueado=%d; falhas=%d)',
        $count,
        $todayStartLocal->format('Y-m-d'),
        $tz,
        $skippedDisabled,
        $skippedWindow,
        $skippedLead,
        $blockedCountry,
        $failed
    ));

    return self::SUCCESS;
})->purpose('Despacha SMS de lembrete no próprio dia (2–3h antes, sem link)');

Schedule::command('booking:dispatch-same-day-sms-reminders')
    ->everyMinute()
    ->withoutOverlapping(5);

Artisan::command('booking:dispatch-same-day-email-reminders', function () {
    $tz = (string) config('booking.business_timezone', config('app.timezone', 'UTC'));
    $nowLocal = CarbonImmutable::now($tz);
    $nowUtc = CarbonImmutable::now('UTC');
    $minutesNow = ((int) $nowLocal->format('G')) * 60 + (int) $nowLocal->format('i');

    $leadWindowStartUtc = $nowUtc->addMinutes(1);
    $leadWindowEndUtc = $nowUtc->addMinutes(1440);
    $todayStartLocal = $nowLocal->startOfDay();
    $todayEndLocal = $todayStartLocal->addDay();
    $todayStartUtc = $todayStartLocal->utc();
    $todayEndUtc = $todayEndLocal->utc();

    $count = 0;
    $skippedDisabled = 0;
    $skippedWindow = 0;
    $skippedLead = 0;
    $failed = 0;
    $settingsByStore = [];
    $dispatchedByStore = [];

    CalendarEvent::query()
        ->where('event_type', CalendarEvent::TYPE_MARCACAO)
        ->whereIn('status', SendBookingSameDayEmailReminderJob::ELIGIBLE_STATUSES)
        ->whereNull('booking_email_same_day_sent_at')
        ->whereNull('booking_email_same_day_failed_at')
        ->where('start_at', '>=', $todayStartUtc)
        ->where('start_at', '<', $todayEndUtc)
        ->where('start_at', '>=', $leadWindowStartUtc)
        ->where('start_at', '<=', $leadWindowEndUtc)
        ->whereHas('client', function ($q): void {
            $q->where('notify_email_booking_reminders', true)
                ->whereNotNull('email')
                ->where('email', '!=', '');
        })
        ->select(['id', 'store_id', 'start_at', 'client_id', 'status'])
        ->orderBy('id')
        ->chunkById(100, function ($events) use (
            &$count,
            &$skippedDisabled,
            &$skippedWindow,
            &$skippedLead,
            &$failed,
            &$settingsByStore,
            &$dispatchedByStore,
            $nowUtc,
            $minutesNow
        ): bool {
            foreach ($events as $event) {
                $storeId = (int) ($event->store_id ?? 0);
                $settings = $settingsByStore[$storeId] ??= BookingReminderSettings::forStore($storeId > 0 ? $storeId : null);
                if (! $settings['email_same_day_enabled']) {
                    $skippedDisabled++;

                    continue;
                }
                if (! BookingReminderSettings::sameDayAllowsStatus($settings, (string) $event->status)) {
                    $skippedDisabled++;

                    continue;
                }
                if (! BookingReminderSettings::isWithinSameDaySendWindow($settings, $minutesNow)) {
                    $skippedWindow++;

                    continue;
                }
                $leadMin = (int) $settings['same_day_lead_min_minutes'];
                $leadMax = max($leadMin, (int) $settings['same_day_lead_max_minutes']);
                $startAt = $event->start_at;
                $leadStart = $nowUtc->addMinutes($leadMin);
                $leadEnd = $nowUtc->addMinutes($leadMax);
                if ($startAt === null || $startAt->lt($leadStart) || $startAt->gt($leadEnd)) {
                    $skippedLead++;

                    continue;
                }
                $maxPerRun = (int) $settings['email_max_per_run'];
                $storeCount = (int) ($dispatchedByStore[$storeId] ?? 0);
                if ($storeCount >= $maxPerRun) {
                    continue;
                }
                try {
                    SendBookingSameDayEmailReminderJob::dispatch((int) $event->id);
                    $dispatchedByStore[$storeId] = $storeCount + 1;
                    $count++;
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('booking_email_same_day_dispatch_failed', [
                        'calendar_event_id' => (int) $event->id,
                        'message' => $e->getMessage(),
                'exception' => get_class($e),
                    ]);
                }
            }

            return true;
        });

    $this->info(sprintf(
        'Email mesmo dia despachados: %d (hoje %s; TZ=%s; desligados=%d; fora janela=%d; fora lead=%d; falhas=%d)',
        $count,
        $todayStartLocal->format('Y-m-d'),
        $tz,
        $skippedDisabled,
        $skippedWindow,
        $skippedLead,
        $failed
    ));

    return self::SUCCESS;
})->purpose('Despacha email de lembrete no próprio dia (2–3h antes, sem botão confirmar)');

Schedule::command('booking:dispatch-same-day-email-reminders')
    ->everyMinute()
    ->withoutOverlapping(5);

Artisan::command('booking:dispatch-email-reminders', function () {
    $tz = (string) config('booking.business_timezone', config('app.timezone', 'UTC'));
    $nowLocal = CarbonImmutable::now($tz);
    $nowUtc = CarbonImmutable::now('UTC');
    $hourLocal = (int) $nowLocal->format('G');

    $tomorrowStartLocal = $nowLocal->addDay()->startOfDay();
    $tomorrowEndLocal = $tomorrowStartLocal->addDay();
    $windowStartUtc = $tomorrowStartLocal->utc();
    $windowEndUtc = $tomorrowEndLocal->utc();

    $count = 0;
    $skippedDisabled = 0;
    $skippedWindow = 0;
    $skippedTooSoon = 0;
    $failed = 0;
    $settingsByStore = [];
    $dispatchedByStore = [];

    CalendarEvent::query()
        ->where('event_type', CalendarEvent::TYPE_MARCACAO)
        ->whereIn('status', SendBookingEmailReminderJob::ELIGIBLE_STATUSES)
        ->whereNull('booking_email_reminder_sent_at')
        ->whereNull('booking_email_reminder_failed_at')
        ->where('start_at', '>=', $windowStartUtc)
        ->where('start_at', '<', $windowEndUtc)
        ->whereHas('client', function ($q): void {
            $q->where('notify_email_booking_reminders', true)
                ->whereNotNull('email')
                ->where('email', '!=', '');
        })
        ->select(['id', 'store_id', 'start_at', 'created_at', 'client_id'])
        ->orderBy('id')
        ->chunkById(100, function ($events) use (
            &$count,
            &$skippedDisabled,
            &$skippedWindow,
            &$skippedTooSoon,
            &$failed,
            &$settingsByStore,
            &$dispatchedByStore,
            $nowUtc,
            $hourLocal
        ): bool {
            foreach ($events as $event) {
                $storeId = (int) ($event->store_id ?? 0);
                $settings = $settingsByStore[$storeId] ??= BookingReminderSettings::forStore($storeId > 0 ? $storeId : null);
                if (! $settings['email_day_before_enabled']) {
                    $skippedDisabled++;

                    continue;
                }
                if (! BookingReminderSettings::isWithinDayBeforeSendWindow($settings, $hourLocal)) {
                    $skippedWindow++;

                    continue;
                }
                $maxPerRun = (int) $settings['email_max_per_run'];
                $storeCount = (int) ($dispatchedByStore[$storeId] ?? 0);
                if ($storeCount >= $maxPerRun) {
                    continue;
                }
                $minMinutesAfterCreated = (int) $settings['min_minutes_after_created'];
                if ($minMinutesAfterCreated > 0) {
                    $createdBeforeUtc = $nowUtc->subMinutes($minMinutesAfterCreated);
                    if ($event->created_at === null || $event->created_at->gt($createdBeforeUtc)) {
                        $skippedTooSoon++;

                        continue;
                    }
                }
                try {
                    SendBookingEmailReminderJob::dispatch((int) $event->id);
                    $dispatchedByStore[$storeId] = $storeCount + 1;
                    $count++;
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('booking_email_reminder_dispatch_failed', [
                        'calendar_event_id' => (int) $event->id,
                        'message' => $e->getMessage(),
                'exception' => get_class($e),
                    ]);
                }
            }

            return true;
        });

    $this->info(sprintf(
        'Email lembretes despachados: %d (dia da marcação = amanhã %s; TZ=%s; desligados=%d; fora janela=%d; adiados delay=%d; falhas=%d)',
        $count,
        $tomorrowStartLocal->format('Y-m-d'),
        $tz,
        $skippedDisabled,
        $skippedWindow,
        $skippedTooSoon,
        $failed
    ));

    return self::SUCCESS;
})->purpose('Despacha email de lembrete no dia anterior à marcação');

Schedule::command('booking:dispatch-email-reminders')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('staff:send-daily-appointment-digest')
    ->dailyAt('08:30')
    ->timezone((string) config('booking.business_timezone', 'Europe/Lisbon'))
    ->withoutOverlapping(30);

Artisan::command('wallet:reconcile {--store=} {--fix}', function (ClientWalletService $wallet) {
    $storeId = $this->option('store');
    $fix = (bool) $this->option('fix');

    if ($storeId !== null && ! ctype_digit((string) $storeId)) {
        $this->error('A opção --store deve ser um ID numérico.');

        return self::FAILURE;
    }

    $storeFilter = $storeId !== null ? (int) $storeId : null;

    $this->comment(sprintf(
        'A reconciliar carteiras%s%s...',
        $storeFilter !== null ? ' da loja #'.$storeFilter : '',
        $fix ? ' (corrigir saldos em cache)' : '',
    ));

    $mismatches = $wallet->reconcileAll($storeFilter, $fix);

    if ($mismatches->isEmpty()) {
        $this->info('Todas as carteiras estão consistentes (SUM(ledger) = wallet_balance_cents).');

        return self::SUCCESS;
    }

    $this->table(
        ['client_id', 'store_id', 'cached_cents', 'ledger_cents', 'drift_cents', 'fixed'],
        $mismatches->map(static fn ($r) => [
            $r->clientId,
            $r->storeId,
            $r->cachedBalanceCents,
            $r->ledgerBalanceCents,
            $r->driftCents(),
            $r->wasFixed ? 'yes' : 'no',
        ])->all(),
    );

    if ($fix) {
        $remaining = $wallet->reconcileAll($storeFilter, false);
        if ($remaining->isEmpty()) {
            $this->info('Saldos corrigidos; reconciliação concluída sem discrepâncias.');

            return self::SUCCESS;
        }

        $this->error('Ainda existem discrepâncias após correção.');

        return self::FAILURE;
    }

    $this->warn(sprintf(
        '%d cliente(s) com discrepância. Execute com --fix para alinhar wallet_balance_cents ao ledger.',
        $mismatches->count(),
    ));

    return self::FAILURE;
})->purpose('Audita consistência entre ledger e saldo em cache das carteiras');

Artisan::command(
    'zappy:purge {--store=1 : ID da loja} {--dry-run : Simular sem apagar} {--force : Não pedir confirmação} {--without-clients : Não apagar clientes importados do Zappy} {--with-catalog : Apagar também serviços importados, extras e taxas}',
    function (ZappyImportService $importer) {
        $storeId = (int) ($this->option('store') ?: config('zappy_import.default_store_id', 1));
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $purgeClients = ! (bool) $this->option('without-clients');
        $purgeCatalog = (bool) $this->option('with-catalog');

        $this->warn($purgeClients
            ? 'Remove marcações, vendas e clientes importados do Zappy.'
            : 'Remove marcações e vendas importadas do Zappy (clientes mantêm-se).');
        if ($purgeCatalog) {
            $this->warn('Com --with-catalog: apaga serviços com ref Zappy, extras e taxas da loja (categorias de serviços mantêm-se).');
        } else {
            $this->comment('Serviços/extras/taxas mantêm-se. Use --with-catalog para reimportar o catálogo do CSV.');
        }

        if (! $dryRun && ! $force && ! $this->confirm("Apagar dados Zappy da loja #{$storeId}?", false)) {
            $this->comment('Cancelado.');

            return self::SUCCESS;
        }

        try {
            $stats = $importer->purgeImportedData($storeId, $dryRun, $purgeClients, $purgeCatalog);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rows = [];
        foreach ($stats as $key => $value) {
            if ($value > 0) {
                $rows[] = [$key, $value];
            }
        }

        if ($rows !== []) {
            $this->table(['o que será '.($dryRun ? 'apagado' : 'apagado'), 'quantidade'], $rows);
        } else {
            $this->comment('Nada encontrado para apagar.');
        }

        if ($stats['clients_skipped'] > 0) {
            $this->warn(sprintf(
                '%d cliente(s) com ref Zappy não apagado(s): têm marcações ou vendas fora do import.',
                $stats['clients_skipped'],
            ));
        }

        if ($dryRun) {
            $this->warn('Dry-run: nada foi apagado.');
        } else {
            $this->info('Purge concluído.');
        }

        $this->newLine();
        $this->line('Reimportação recomendada:');
        $catalog = $purgeCatalog ? ' --with-catalog' : '';
        $this->line('  1. php artisan zappy:purge --store='.$storeId.$catalog.' --force');
        $this->line('  2. php artisan zappy:import --store='.$storeId);
        $this->line('  3. php artisan zappy:import --store='.$storeId.' --repair-times --repair-orphan-paid --repair-missing-services --repair-sale-discounts --repair-sale-dates --repair-sale-invoice-status --repair-relink-sales --repair-client-dates');
        if (! $purgeClients) {
            $this->comment('Nota: usou --without-clients; a lista de clientes não foi limpa.');
        }

        return self::SUCCESS;
    }
)->purpose('Apaga marcações/vendas/referências importadas do Zappy (preparar reimportação)');

Artisan::command(
    'zappy:import {--store=1 : ID da loja} {--dry-run : Simular sem gravar} {--fresh : Apagar referências Zappy da loja antes de importar} {--only= : Passos separados por vírgula (services,clients,appointments,sales)} {--repair-times : Corrigir horas das marcações já importadas (fuso Zappy→UTC)} {--repair-invoice-alerts : Atualizar scope das vendas importadas para caixa_liquidacao} {--repair-merge : Fundir marcações consecutivas do mesmo cliente/técnica} {--repair-relink-sales : Religar vendas (inclui fora de canceladas + repartição)} {--repair-orphan-paid : Corrigir marcações pagas sem venda (relink ou venda sintética)} {--repair-sale-discounts : Preencher desconto das vendas importadas a partir do CSV} {--repair-sale-dates : Corrigir data_emissao das vendas importadas a partir do CSV} {--repair-sale-invoice-status : Alinhar invoice_status (rascunho/faturado) com status do vendas.csv} {--repair-appointment-clients : Realinhar client_id das marcações/vendas ao nome Zappy (corrige fichas poluídas)} {--repair-missing-services : Associar serviço por defeito a marcações importadas sem serviço} {--repair-client-dates : Corrigir data de criação dos clientes a partir do CSV Zappy} {--repair-distribute-sales : Repartir faturas por evento após separação de visitas}',
    function (ZappyImportService $importer) {
    $storeId = (int) ($this->option('store') ?: config('zappy_import.default_store_id', 1));
    $dryRun = (bool) $this->option('dry-run');
    $fresh = (bool) $this->option('fresh');
    $repairTimes = (bool) $this->option('repair-times');
    $repairInvoiceAlerts = (bool) $this->option('repair-invoice-alerts');
    $repairMerge = (bool) $this->option('repair-merge');
    $repairRelinkSales = (bool) $this->option('repair-relink-sales');
    $repairOrphanPaid = (bool) $this->option('repair-orphan-paid');
    $repairSaleDiscounts = (bool) $this->option('repair-sale-discounts');
    $repairSaleDates = (bool) $this->option('repair-sale-dates');
    $repairSaleInvoiceStatus = (bool) $this->option('repair-sale-invoice-status');
    $repairAppointmentClients = (bool) $this->option('repair-appointment-clients');
    $repairMissingServices = (bool) $this->option('repair-missing-services');
    $repairDistributeSales = (bool) $this->option('repair-distribute-sales');
    $repairClientDates = (bool) $this->option('repair-client-dates');
    $only = trim((string) ($this->option('only') ?? ''));

    if ($repairTimes || $repairInvoiceAlerts || $repairMerge || $repairRelinkSales || $repairOrphanPaid || $repairSaleDiscounts || $repairSaleDates || $repairSaleInvoiceStatus || $repairAppointmentClients || $repairMissingServices || $repairDistributeSales || $repairClientDates) {
        $this->info(sprintf(
            'Reparação importação Zappy → loja #%d%s',
            $storeId,
            $dryRun ? ' [DRY-RUN]' : '',
        ));
        try {
            $stats = $importer->run($storeId, $dryRun, false, [], $repairTimes, $repairInvoiceAlerts, $repairMerge, $repairRelinkSales, $repairOrphanPaid, $repairSaleDiscounts, $repairMissingServices, $repairDistributeSales, $repairClientDates, $repairSaleDates, $repairSaleInvoiceStatus, $repairAppointmentClients);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    } else {
        $steps = $only !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $only))))
            : ['services', 'clients', 'appointments', 'sales'];

        $allowed = ['services', 'clients', 'appointments', 'sales'];
        $invalid = array_diff($steps, $allowed);
        if ($invalid !== []) {
            $this->error('Passos inválidos em --only: '.implode(', ', $invalid));
            $this->line('Permitidos: '.implode(', ', $allowed));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Importação Zappy → loja #%d%s%s%s',
            $storeId,
            $dryRun ? ' [DRY-RUN]' : '',
            $fresh ? ' [FRESH]' : '',
            $only !== '' ? ' (apenas: '.implode(', ', $steps).')' : '',
        ));

        try {
            $stats = $importer->run($storeId, $dryRun, $fresh, $steps);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    $rows = [];
    foreach ($stats as $key => $value) {
        if ($value > 0) {
            $rows[] = [$key, $value];
        }
    }

    if ($rows !== []) {
        $this->table(['métrica', 'valor'], $rows);
    } else {
        $this->comment('Nenhuma alteração contabilizada.');
    }

    if ($dryRun) {
        $this->warn('Dry-run: nada foi gravado na base de dados.');
    } else {
        $this->info('Importação concluída.');
    }

    return self::SUCCESS;
})->purpose('Importa CSVs do Zappy (serviços, clientes, marcações, vendas)');

Artisan::command(
    'store:purge-sql {--store=1 : ID da loja} {--output= : Caminho do ficheiro .sql} {--with-catalog : Apagar também agent_service da loja (preserva catálogo da org, users/agents)} {--full : Apagar também agents e CRM (não apaga catálogo da org)}',
    function () {
        $storeId = max(1, (int) $this->option('store'));
        $mode = (bool) $this->option('full')
            ? \App\Services\StoreDataSqlPurger::MODE_FULL
            : ((bool) $this->option('with-catalog')
                ? \App\Services\StoreDataSqlPurger::MODE_CATALOG
                : \App\Services\StoreDataSqlPurger::MODE_DATA);
        $output = $this->option('output')
            ?: storage_path('app/exports/store_'.$storeId.'_purge.sql');

        $dir = dirname($output);
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            $this->error('Não foi possível criar a pasta: '.$dir);

            return self::FAILURE;
        }

        $sql = (new \App\Services\StoreDataSqlPurger($storeId, $mode))->purgeSql();
        file_put_contents($output, $sql);

        $this->info('SQL de limpeza gravado em: '.$output);
        $this->comment(match ($mode) {
            \App\Services\StoreDataSqlPurger::MODE_FULL => 'Modo completo: inclui agents; catálogo da organização preservado.',
            \App\Services\StoreDataSqlPurger::MODE_CATALOG => 'Modo com pivots: apaga agent_service da loja; preserva catálogo da org, users e agents.',
            default => 'Modo dados: preserva users, agents e catálogo da organização.',
        });

        return self::SUCCESS;
    }
)->purpose('Gera SQL para limpar dados da loja no servidor (evita erros #1062 Duplicate entry)');

Artisan::command(
    'store:agents-sql {--store=1 : ID da loja} {--output= : Caminho do ficheiro .sql (por defeito: storage/app/exports/store_{id}_agents.sql)}',
    function () {
        $storeId = max(1, (int) $this->option('store'));
        $output = $this->option('output')
            ?: storage_path('app/exports/store_'.$storeId.'_agents.sql');

        $dir = dirname($output);
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            $this->error('Não foi possível criar a pasta: '.$dir);

            return self::FAILURE;
        }

        file_put_contents($output, (new \App\Services\StoreAgentsSqlExporter($storeId))->export());
        $this->info('SQL de agentes gravado em: '.$output);
        $this->comment('Importar no servidor se técnicos/agenda não aparecerem (users devem existir com os mesmos emails).');

        return self::SUCCESS;
    }
)->purpose('Gera SQL de agentes ligados a users por email (para o servidor)');

Artisan::command(
    'store:export-sql {--store=1 : ID da loja} {--output= : Caminho do ficheiro .sql} {--without-org-store : Não exportar organizations/stores} {--with-purge : Gerar também o SQL de limpeza} {--with-catalog : Incluir agent_service da loja (não exporta catálogo da org)} {--full : Export/purge completo (inclui agents; sem catálogo da org)}',
    function () {
        $storeId = max(1, (int) $this->option('store'));
        $withoutOrgStore = (bool) $this->option('without-org-store');
        $mode = (bool) $this->option('full')
            ? \App\Services\StoreDataSqlPurger::MODE_FULL
            : ((bool) $this->option('with-catalog')
                ? \App\Services\StoreDataSqlPurger::MODE_CATALOG
                : \App\Services\StoreDataSqlPurger::MODE_DATA);
        $output = $this->option('output')
            ?: storage_path('app/exports/store_'.$storeId.'_data.sql');

        $dir = dirname($output);
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            $this->error('Não foi possível criar a pasta: '.$dir);

            return self::FAILURE;
        }

        $exporter = new \App\Services\StoreDataSqlExporter($storeId, $mode);
        $sql = $exporter->export($withoutOrgStore);

        file_put_contents($output, $sql);

        $sizeKb = round(filesize($output) / 1024, 1);
        $this->info('Export SQL gravado em: '.$output.' ('.$sizeKb.' KB)');
        $this->comment(match ($mode) {
            \App\Services\StoreDataSqlPurger::MODE_FULL => 'Modo completo: agents + dados (catálogo da organização não é exportado).',
            \App\Services\StoreDataSqlPurger::MODE_CATALOG => 'Modo com pivots: dados + agent_service (sem entidades de catálogo).',
            default => 'Modo dados: clientes, marcações, vendas… (catálogo da org permanece no servidor).',
        });

        if ((bool) $this->option('with-purge')) {
            $purgePath = storage_path('app/exports/store_'.$storeId.'_purge.sql');
            file_put_contents($purgePath, (new \App\Services\StoreDataSqlPurger($storeId, $mode))->purgeSql());
            $this->info('SQL de limpeza gravado em: '.$purgePath);
        }

        return self::SUCCESS;
    }
)->purpose('Exporta dados da loja para importar no servidor via phpMyAdmin');

Artisan::command('wallet:expire-credits', function (ClientWalletService $wallet) {
    $count = $wallet->expireDueCredits();
    $this->info(sprintf('Créditos expirados: %d', $count));

    return self::SUCCESS;
})->purpose('Regista como «Crédito expirado» os créditos da carteira com validade ultrapassada (ex.: 12 meses após um cancelamento)');

Artisan::command('booking:finalize-paid-without-appointment', function () {
    // Pagamentos do booking confirmados no Stripe sem passo final no browser (página fechada, rede caiu):
    // espera 3 min para o browser concluir com as escolhas finais (NIF, email da fatura) e depois cria a marcação.
    $graceCutoff = now()->subMinutes(3);
    $maxAttempts = 5;
    $candidates = \App\Models\Booking::query()
        ->whereNull('calendar_event_id')
        ->whereNotNull('stripe_payment_intent_id')
        // Ao fim de 5 erros deixa de tentar: fica «requer atenção» no relatório Pagamentos Booking.
        ->whereNull('finalize_failed_at')
        ->where('updated_at', '<=', $graceCutoff)
        ->where(function ($q): void {
            // Confirmado pelo webhook: até 7 dias. Ainda pendente (webhook pode não ter chegado): só a última hora.
            $q->where(fn ($q2) => $q2->where('payment_status', \App\Models\Booking::PAYMENT_PAID)->where('created_at', '>=', now()->subDays(7)))
                ->orWhere(fn ($q2) => $q2->where('payment_status', \App\Models\Booking::PAYMENT_PENDING)->where('created_at', '>=', now()->subHour()));
        })
        ->orderBy('id')
        ->limit(25)
        ->get(['id', 'store_id', 'stripe_payment_intent_id']);

    $created = 0;
    foreach ($candidates as $booking) {
        // No máximo uma consulta ao Stripe por booking a cada 5 min.
        if (! \Illuminate\Support\Facades\Cache::add('booking-finalize-check:'.$booking->id, 1, now()->addMinutes(5))) {
            continue;
        }
        if (! \App\Support\StripeCredentials::isReady((int) $booking->store_id)) {
            continue;
        }
        try {
            $intent = app(\App\Services\StripePaymentIntentFetcher::class)
                ->retrieve((int) $booking->store_id, (string) $booking->stripe_payment_intent_id);
            if ($intent->status !== 'succeeded') {
                continue;
            }
            $event = app(\App\Http\Controllers\BookingPaymentController::class)
                ->finalizePaidBookingInBackground((int) $booking->id, $intent);
            if ($event !== null) {
                $created++;
            }
        } catch (\Throwable $e) {
            $attempts = (int) \App\Models\Booking::query()->whereKey($booking->id)->value('finalize_attempts') + 1;
            $gaveUp = $attempts >= $maxAttempts;
            \App\Models\Booking::query()->whereKey($booking->id)->update([
                'finalize_attempts' => $attempts,
                'finalize_error' => mb_substr(get_class($e).': '.$e->getMessage(), 0, 255),
                'finalize_failed_at' => $gaveUp ? now() : null,
            ]);
            \Illuminate\Support\Facades\Log::error($gaveUp ? 'booking_finalize_background_gave_up' : 'booking_finalize_background_failed', [
                'booking_id' => $booking->id,
                'attempt' => $attempts,
                'message' => $e->getMessage(),
                'exception' => get_class($e),
            ]);
            if ($gaveUp) {
                report($e);
            }
        }
    }
    $this->info(sprintf('Marcações criadas a partir de pagamentos sem passo final: %d', $created));

    return self::SUCCESS;
})->purpose('Cria a marcação de pagamentos do booking confirmados no Stripe quando o browser não concluiu (página fechada)');

Schedule::command('booking:finalize-paid-without-appointment')
    ->everyMinute()
    ->withoutOverlapping(5);

Artisan::command('booking:sync-stripe-fees {--all : Também pagamentos com mais de 30 dias (preencher o histórico)} {--limit=100}', function () {
    // Comissão do Stripe e valor líquido dos pagamentos do booking e da Agenda (Relatórios → Pagamentos Stripe).
    // A balance transaction pode demorar uns minutos a existir: o que ainda não tem fica para a próxima vez.
    $maxAttempts = 10;
    $limit = max(1, (int) $this->option('limit'));
    $pendingFees = function (\Illuminate\Database\Eloquent\Builder $q) {
        return $q->whereNull('stripe_fee_synced_at')
            // Ao fim de 10 tentativas (≈ 5 h) deixa de tentar: a comissão fica «não obtida» no relatório.
            ->whereNull('stripe_fee_failed_at')
            ->whereNotNull('stripe_payment_intent_id')
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->when(! $this->option('all'), fn ($w) => $w->where('created_at', '>=', now()->subDays(30)))
            ->orderBy('id');
    };

    $items = collect();
    foreach ($pendingFees(\App\Models\Payment::query()->where('status', \App\Models\Payment::STATUS_SUCCEEDED)->with('booking:id,store_id'))->limit($limit)->get() as $p) {
        $items->push([$p, (int) ($p->booking?->store_id ?? 0), 'stripe-fee-check:']);
    }
    foreach ($pendingFees(\App\Models\AgendaStripePayment::query())->limit($limit)->get() as $p) {
        $items->push([$p, (int) $p->store_id, 'stripe-fee-check-agenda:']);
    }

    $synced = 0;
    $pending = 0;
    $fetcher = app(\App\Services\StripePaymentIntentFetcher::class);
    foreach ($items as [$payment, $storeId, $cachePrefix]) {
        if ($storeId <= 0 || ! \App\Support\StripeCredentials::isReady($storeId)) {
            continue;
        }
        // Sem balance transaction ainda: volta a tentar no máximo de 30 em 30 min.
        if (! \Illuminate\Support\Facades\Cache::add($cachePrefix.$payment->id, 1, now()->addMinutes(30))) {
            continue;
        }
        $giveUpIfLast = function () use ($payment, $maxAttempts): bool {
            $attempts = (int) $payment->stripe_fee_attempts + 1;
            $gaveUp = $attempts >= $maxAttempts;
            $payment->forceFill(['stripe_fee_attempts' => $attempts, 'stripe_fee_failed_at' => $gaveUp ? now() : null])->save();

            return $gaveUp;
        };
        try {
            $fee = $fetcher->feeFor($storeId, (string) $payment->stripe_payment_intent_id);
            if ($fee === null) {
                $pending++;
                if ($giveUpIfLast()) {
                    Log::warning('stripe_fee_sync_gave_up', ['payment' => class_basename($payment), 'payment_id' => $payment->id, 'reason' => 'no_balance_transaction']);
                }

                continue;
            }
            $payment->forceFill([
                'stripe_fee' => $fee['fee'],
                'stripe_net' => $fee['net'],
                'stripe_fee_synced_at' => now(),
            ])->save();
            $synced++;
        } catch (\Throwable $e) {
            $gaveUp = $giveUpIfLast();
            Log::warning($gaveUp ? 'stripe_fee_sync_gave_up' : 'stripe_fee_sync_failed', [
                'payment' => class_basename($payment),
                'payment_id' => $payment->id,
                'attempt' => (int) $payment->stripe_fee_attempts,
                'message' => $e->getMessage(),
            ]);
        }
    }
    $this->info(sprintf('Comissões do Stripe obtidas: %d (ainda sem valor no Stripe: %d)', $synced, $pending));

    return self::SUCCESS;
})->purpose('Obtém no Stripe a comissão e o valor líquido dos pagamentos do booking e da Agenda (relatório Pagamentos Stripe)');

Artisan::command('stripe:import-agenda-payments {--desde=2026-09-01 : Pagamentos a partir desta data} {--loja= : Só esta loja (id)}', function () {
    // Uma vez, ao ativar: traz do Stripe os pagamentos feitos na Agenda antes de serem registados
    // (pré-pagamentos da receção por MB WAY ou cartão guardado e MB WAY na caixa). Pode repetir-se sem duplicar.
    $desde = \Illuminate\Support\Carbon::parse((string) $this->option('desde'))->startOfDay();
    $stores = \App\Models\Store::query()
        ->when($this->option('loja'), fn ($q, $id) => $q->whereKey((int) $id))
        ->get();
    $result = app(\App\Services\AgendaStripePaymentImporter::class)->import($stores, $desde, function (string $line) {
        $this->line($line);
    });
    $this->info(sprintf('Importados: %d · já existiam: %d · sem correspondência: %d', $result['importados'], $result['existentes'], $result['ignorados']));

    return self::SUCCESS;
})->purpose('Importa do Stripe os pagamentos feitos na Agenda (para o relatório Pagamentos Stripe)');

Schedule::command('booking:sync-stripe-fees')
    ->everyTenMinutes()
    ->withoutOverlapping(10);

Schedule::command('wallet:expire-credits')
    ->dailyAt('03:17')
    ->timezone((string) config('booking.business_timezone', 'Europe/Lisbon'))
    ->withoutOverlapping(30);
