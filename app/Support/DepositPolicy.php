<?php

namespace App\Support;

use App\Models\CrmSetting;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Pré-pagamento: regras partilhadas (tiers) + toggles independentes Agenda / Booking.
 * Scope: organização com override por loja (CrmSetting).
 */
final class DepositPolicy
{
    public const MODE_PERCENT = 'percent';

    public const MODE_FIXED = 'fixed';

    public const CHANNEL_AGENDA = 'agenda';

    public const CHANNEL_BOOKING = 'booking';

    /** Quem paga: todas as clientes, nenhuma, ou por regras (novas e com faltas recentes). */
    public const WHO_ALL = 'all';

    public const WHO_NONE = 'none';

    public const WHO_RULES = 'rules';

    /** Valores por defeito das regras (Termos, cláusulas 4 e 5). */
    public const RULES_DEPOSIT_AFTER_DEFAULT = 1;

    public const RULES_FULL_AFTER_DEFAULT = 2;

    public const RULES_WINDOW_MONTHS_DEFAULT = 12;

    /**
     * @return array{
     *     agenda_enabled: bool,
     *     booking_enabled: bool,
     *     tiers: list<array{up_to: float|null, mode: string, value: float}>
     * }
     */
    public static function forStore(?int $storeId = null): array
    {
        $raw = CrmSetting::getString(CrmSetting::KEY_BOOKING_DEPOSIT_POLICY, '', $storeId);
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return self::normalize($decoded);
            }
        }

        return self::fallbackFromConfig($storeId);
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    public static function setForStore(array $policy, ?int $storeId = null): void
    {
        $normalized = self::normalize($policy);
        if ($normalized['who_pays'] === self::WHO_RULES && $normalized['rules_count_from'] === null) {
            $normalized['rules_count_from'] = self::defaultCountFrom($storeId);
        }
        CrmSetting::setString(
            CrmSetting::KEY_BOOKING_DEPOSIT_POLICY,
            json_encode($normalized, JSON_UNESCAPED_UNICODE),
            $storeId,
        );
        // Chave legada = toggle Booking.
        CrmSetting::setBool(
            CrmSetting::KEY_BOOKING_ONLINE_PAYMENT_REQUIRED,
            $normalized['booking_enabled'] && $normalized['who_pays'] !== self::WHO_NONE,
            $storeId,
        );
    }

    /**
     * Ao ligar «por regras» (ou numa política antiga sem o campo), as faltas passam a contar a partir de hoje,
     * para não penalizar o histórico anterior às regras. Se a loja já estava em «por regras» e a data foi apagada,
     * fica vazia (conta toda a janela).
     */
    private static function defaultCountFrom(?int $storeId): ?string
    {
        $raw = CrmSetting::getString(CrmSetting::KEY_BOOKING_DEPOSIT_POLICY, '', $storeId);
        $previous = $raw !== '' ? json_decode($raw, true) : null;
        if (is_array($previous)
            && ($previous['who_pays'] ?? null) === self::WHO_RULES
            && array_key_exists('rules_count_from', $previous)) {
            return null;
        }

        $now = $storeId !== null && $storeId > 0
            ? StoreBusinessTime::nowForStore($storeId)
            : now((string) config('booking.business_timezone', 'Europe/Lisbon'));

        return $now->toDateString();
    }

    /**
     * Início (UTC) da contagem de faltas: o mais recente entre «hoje − N meses» e a data «contar a partir de» (meia-noite da loja).
     */
    public static function incidentsSince(array $policy, ?int $storeId = null): CarbonInterface
    {
        $since = now()->subMonths(max(1, (int) ($policy['rules_window_months'] ?? self::RULES_WINDOW_MONTHS_DEFAULT)));
        $from = $policy['rules_count_from'] ?? null;
        if (is_string($from) && $from !== '') {
            $tz = $storeId !== null && $storeId > 0
                ? StoreBusinessTime::timezoneForStore($storeId)
                : (string) config('booking.business_timezone', 'Europe/Lisbon');
            $fromUtc = Carbon::createFromFormat('Y-m-d', $from, $tz)->startOfDay()->utc();
            if ($fromUtc->greaterThan($since)) {
                return $fromUtc;
            }
        }

        return $since;
    }

    public static function isAgendaEnabled(?int $storeId = null): bool
    {
        $policy = self::forStore($storeId);

        return $policy['agenda_enabled'] === true && $policy['who_pays'] !== self::WHO_NONE;
    }

    public static function isBookingEnabled(?int $storeId = null): bool
    {
        $policy = self::forStore($storeId);

        return $policy['booking_enabled'] === true && $policy['who_pays'] !== self::WHO_NONE;
    }

    /** @deprecated Use isBookingEnabled() / isAgendaEnabled() */
    public static function isEnabled(?int $storeId = null): bool
    {
        return self::isBookingEnabled($storeId);
    }

    public static function amountForSubtotal(
        float $subtotal,
        ?int $storeId = null,
        string $channel = self::CHANNEL_BOOKING,
    ): float {
        $policy = self::forStore($storeId);
        if (! self::channelActive($policy, $channel) || $subtotal <= 0.00001) {
            return 0.0;
        }

        $tier = self::matchTier($policy['tiers'], $subtotal);
        if ($tier === null) {
            return 0.0;
        }

        return self::amountFromTier($tier, $subtotal);
    }

    /**
     * @return array{
     *     enabled: bool,
     *     agenda_enabled: bool,
     *     booking_enabled: bool,
     *     amount: float,
     *     mode: string|null,
     *     value: float|null,
     *     percent_equivalent: int
     * }
     */
    public static function resolve(
        ?int $storeId,
        float $subtotal,
        string $channel = self::CHANNEL_BOOKING,
    ): array {
        $policy = self::forStore($storeId);
        $channelOn = self::channelActive($policy, $channel);

        if (! $channelOn || $subtotal <= 0.00001) {
            return [
                'enabled' => false,
                'agenda_enabled' => $policy['agenda_enabled'],
                'booking_enabled' => $policy['booking_enabled'],
                'amount' => 0.0,
                'mode' => null,
                'value' => null,
                'percent_equivalent' => 0,
            ];
        }

        $tier = self::matchTier($policy['tiers'], $subtotal);
        if ($tier === null) {
            return [
                'enabled' => true,
                'agenda_enabled' => $policy['agenda_enabled'],
                'booking_enabled' => $policy['booking_enabled'],
                'amount' => 0.0,
                'mode' => null,
                'value' => null,
                'percent_equivalent' => 0,
            ];
        }

        $amount = self::amountFromTier($tier, $subtotal);
        $percentEq = $tier['mode'] === self::MODE_PERCENT
            ? (int) round($tier['value'])
            : ($subtotal > 0.00001 ? (int) round(($amount / $subtotal) * 100) : 0);

        return [
            'enabled' => true,
            'agenda_enabled' => $policy['agenda_enabled'],
            'booking_enabled' => $policy['booking_enabled'],
            'amount' => $amount,
            'mode' => $tier['mode'],
            'value' => $tier['value'],
            'percent_equivalent' => max(0, min(100, $percentEq)),
        ];
    }

    /**
     * Normaliza input do formulário Definições / Lojas.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     agenda_enabled: bool,
     *     booking_enabled: bool,
     *     tiers: list<array{up_to: float|null, mode: string, value: float}>
     * }
     */
    public static function normalize(array $input): array
    {
        $hasSplit = array_key_exists('agenda_enabled', $input)
            || array_key_exists('booking_enabled', $input);

        if ($hasSplit) {
            $agendaEnabled = self::truthy($input['agenda_enabled'] ?? false);
            $bookingEnabled = self::truthy($input['booking_enabled'] ?? false);
        } elseif (array_key_exists('enabled', $input)) {
            // Legado: um único toggle → aplica aos dois canais.
            $both = self::truthy($input['enabled']);
            $agendaEnabled = $both;
            $bookingEnabled = $both;
        } else {
            $agendaEnabled = true;
            $bookingEnabled = true;
        }

        $tiersIn = $input['tiers'] ?? [];
        if (! is_array($tiersIn)) {
            $tiersIn = [];
        }

        $tiers = [];
        foreach ($tiersIn as $row) {
            if (! is_array($row)) {
                continue;
            }
            $mode = (string) ($row['mode'] ?? self::MODE_PERCENT);
            if (! in_array($mode, [self::MODE_PERCENT, self::MODE_FIXED], true)) {
                $mode = self::MODE_PERCENT;
            }

            $rawUpTo = $row['up_to'] ?? null;
            $upTo = null;
            if ($rawUpTo !== null && $rawUpTo !== '' && is_numeric($rawUpTo)) {
                $upTo = round(max(0.0, (float) $rawUpTo), 2);
            }

            $value = is_numeric($row['value'] ?? null) ? (float) $row['value'] : 0.0;
            if ($mode === self::MODE_PERCENT) {
                $value = max(0.0, min(100.0, $value));
            } else {
                $value = max(0.0, round($value, 2));
            }

            $tiers[] = [
                'up_to' => $upTo,
                'mode' => $mode,
                'value' => $value,
            ];
        }

        if ($tiers === []) {
            $tiers = self::fallbackFromConfig()['tiers'];
        }

        usort($tiers, static function (array $a, array $b): int {
            if ($a['up_to'] === null && $b['up_to'] === null) {
                return 0;
            }
            if ($a['up_to'] === null) {
                return 1;
            }
            if ($b['up_to'] === null) {
                return -1;
            }

            return $a['up_to'] <=> $b['up_to'];
        });

        $hasCatchAll = false;
        foreach ($tiers as $t) {
            if ($t['up_to'] === null) {
                $hasCatchAll = true;
                break;
            }
        }
        if (! $hasCatchAll) {
            $last = $tiers[array_key_last($tiers)];
            $tiers[] = [
                'up_to' => null,
                'mode' => $last['mode'],
                'value' => $last['value'],
            ];
        }

        return [
            'agenda_enabled' => $agendaEnabled,
            'booking_enabled' => $bookingEnabled,
            'tiers' => array_values($tiers),
        ] + self::normalizeWhoPays($input);
    }

    /**
     * Quem paga e parâmetros das regras (vêm no mesmo JSON da política; sem valor = todas pagam, como antes).
     *
     * @param  array<string, mixed>  $input
     * @return array{who_pays: string, rules_deposit_after: int, rules_full_after: int, rules_window_months: int, rules_count_from: string|null, rules_reset_after_full_paid: bool}
     */
    public static function normalizeWhoPays(array $input): array
    {
        $who = (string) ($input['who_pays'] ?? self::WHO_ALL);
        if (! in_array($who, [self::WHO_ALL, self::WHO_NONE, self::WHO_RULES], true)) {
            $who = self::WHO_ALL;
        }
        $depositAfter = max(1, min(20, (int) ($input['rules_deposit_after'] ?? self::RULES_DEPOSIT_AFTER_DEFAULT)));
        // 0 = sem pagamento integral antecipado.
        $fullAfter = max(0, min(20, (int) ($input['rules_full_after'] ?? self::RULES_FULL_AFTER_DEFAULT)));
        $window = max(1, min(36, (int) ($input['rules_window_months'] ?? self::RULES_WINDOW_MONTHS_DEFAULT)));
        // Por defeito ligado: uma marcação paga na totalidade antecipadamente e concluída «limpa» as faltas anteriores.
        $resetAfterFullPaid = array_key_exists('rules_reset_after_full_paid', $input) && $input['rules_reset_after_full_paid'] !== null
            ? filter_var($input['rules_reset_after_full_paid'], FILTER_VALIDATE_BOOLEAN)
            : true;
        $countFrom = trim((string) ($input['rules_count_from'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $countFrom) !== 1
            || ! checkdate((int) substr($countFrom, 5, 2), (int) substr($countFrom, 8, 2), (int) substr($countFrom, 0, 4))) {
            $countFrom = null;
        }

        return [
            'who_pays' => $who,
            'rules_deposit_after' => $depositAfter,
            'rules_full_after' => $fullAfter,
            'rules_window_months' => $window,
            'rules_count_from' => $countFrom,
            'rules_reset_after_full_paid' => $resetAfterFullPaid,
        ];
    }

    /**
     * Sem política gravada: % do .env e estado legado booking.online_payment_required.
     *
     * @return array{
     *     agenda_enabled: bool,
     *     booking_enabled: bool,
     *     tiers: list<array{up_to: float|null, mode: string, value: float}>
     * }
     */
    private static function fallbackFromConfig(?int $storeId = null): array
    {
        $percent = max(0, min(100, (int) config('booking.deposit_percent', 20)));
        $legacyOnline = CrmSetting::getBool(CrmSetting::KEY_BOOKING_ONLINE_PAYMENT_REQUIRED, true, $storeId);

        return [
            // Toggles independentes do valor das regras (pode ter 0% com canal ligado).
            'agenda_enabled' => $legacyOnline,
            'booking_enabled' => $legacyOnline,
            'tiers' => [
                [
                    'up_to' => null,
                    'mode' => self::MODE_PERCENT,
                    'value' => (float) $percent,
                ],
            ],
        ] + self::normalizeWhoPays([]);
    }

    /**
     * @param  array{agenda_enabled: bool, booking_enabled: bool, tiers: list}  $policy
     */
    private static function channelActive(array $policy, string $channel): bool
    {
        if (($policy['who_pays'] ?? self::WHO_ALL) === self::WHO_NONE) {
            return false;
        }

        return match ($channel) {
            self::CHANNEL_AGENDA => $policy['agenda_enabled'] === true,
            self::CHANNEL_BOOKING => $policy['booking_enabled'] === true,
            default => false,
        };
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true
            || $value === 1
            || $value === '1'
            || $value === 'on';
    }

    /**
     * @param  list<array{up_to: float|null, mode: string, value: float}>  $tiers
     * @return array{up_to: float|null, mode: string, value: float}|null
     */
    private static function matchTier(array $tiers, float $subtotal): ?array
    {
        foreach ($tiers as $tier) {
            if ($tier['up_to'] === null) {
                return $tier;
            }
            if ($subtotal <= ((float) $tier['up_to']) + 0.00001) {
                return $tier;
            }
        }

        return $tiers !== [] ? $tiers[array_key_last($tiers)] : null;
    }

    /**
     * @param  array{up_to: float|null, mode: string, value: float}  $tier
     */
    private static function amountFromTier(array $tier, float $subtotal): float
    {
        if ($tier['mode'] === self::MODE_FIXED) {
            return round(min(max(0.0, (float) $tier['value']), $subtotal), 2);
        }

        $pct = max(0.0, min(100.0, (float) $tier['value']));

        return round($subtotal * ($pct / 100), 2);
    }
}
