<?php

namespace App\Support;

use App\Models\Activity;
use App\Models\Agent;
use App\Models\CalendarEvent;
use App\Models\Client;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeInterface;

class ActivityLogDisplay
{
    /** Atributos omitidos na listagem (ex.: título auto-gerado, já não registado). */
    private const HIDDEN_CHANGE_ATTRIBUTES = ['title', 'password', 'synthetic', 'synthetic_causer_label', 'channel', 'timing'];

    /** @var array<int, string> */
    private static array $userNameCache = [];

    /** @var array<int, string> */
    private static array $clientNameCache = [];

    /** @var array<int, string> */
    private static array $storeNameCache = [];

    /** @var array<string, string> */
    private const ATTRIBUTE_LABELS = [
        'start_at' => 'Início',
        'end_at' => 'Fim',
        'status' => 'Estado',
        'user_id' => 'Técnico',
        'store_id' => 'Loja',
        'client_id' => 'Cliente',
        'title' => 'Título',
        'description' => 'Observações',
        'event_type' => 'Tipo de evento',
        'service_id' => 'Serviço',
        'personal_time_type_id' => 'Tipo tempo pessoal',
        'cancellation_reason' => 'Motivo cancelamento',
        'cancellation_notes' => 'Notas (cancelamento/falta)',
        'cancellation_type' => 'Tipo cancelamento',
        'refund_reserva' => 'Reembolso reserva',
        'avisou_dentro_prazo' => 'Avisou dentro do prazo',
        'cancelled_by' => 'Cancelado por',
        'notice_overridden' => 'Prazo corrigido pela receção',
        'cancellation_evaluated_at' => 'Avaliação cancelamento',
        'eventable_type' => 'Origem',
        'eventable_id' => 'Origem (ID)',
        'role' => 'Tipo de membro',
        'preferences_notes' => 'Preferências de serviço',
        'preferred_schedule' => 'Horário preferido',
        'allergies' => 'Alertas',
        'contraindications' => 'Contraindicações',
        'technical_formula' => 'Fórmula técnica',
        'technical_products' => 'Produtos técnicos',
        'technical_notes' => 'Notas técnicas',
        'origem' => 'Origem',
        'profissao' => 'Profissão',
        'type' => 'Tipo de cliente',
        'visible_in_agenda' => 'Visível na agenda',
        'visible_in_booking' => 'Visível na marcação online',
        'hidden_from_booking' => 'Oculto no booking',
        'hidden_from_agenda' => 'Oculto na agenda',
        'booking_slug' => 'URL marcação online',
        'agenda_order' => 'Ordem na agenda',
        'weekly_schedule' => 'Horário semanal',
        'commission_rate' => 'Comissão',
        'commission_unit' => 'Unidade comissão',
        'commission_effective_from' => 'Comissão a partir de',
        'retention_fee_rate' => 'Taxa de retenção',
        'retention_fee_unit' => 'Unidade retenção',
        'retention_fee_effective_from' => 'Retenção a partir de',
        'specialization' => 'Especialização / Descrição',
    ];

    /** @var array<string, string> */
    private const PAYMENT_PROPERTY_LABELS = [
        'valor' => 'Valor',
        'total' => 'Total',
        'valor_pago' => 'Valor pago',
        'sale_id' => 'Venda',
        'numero_fatura' => 'Fatura',
        'payment_method' => 'Pagamento',
        'scope' => 'Tipo',
        'invoice_status' => 'Estado fatura',
        'servicos' => 'Serviços',
        'session_id' => 'Sessão',
        'fundo_maneio' => 'Fundo de maneio',
        'dinheiro_esperado' => 'Dinheiro esperado',
        'dinheiro_contado' => 'Dinheiro contado',
        'diferenca' => 'Diferença',
        'vendas' => 'Vendas',
        'prepagamentos_atribuidos' => 'Pré-pagamentos atribuídos',
        'notas' => 'Notas',
        'motivo' => 'Motivo',
        'vendas_anuladas' => 'Vendas anuladas',
        'nota_credito' => 'Nota de crédito',
        'final_invoice_only' => 'Só fatura final',
    ];

    public static function attributeLabel(string $attr): string
    {
        return self::ATTRIBUTE_LABELS[$attr] ?? ucfirst(str_replace('_', ' ', $attr));
    }

    public static function paymentPropertyLabel(string $key): string
    {
        return self::PAYMENT_PROPERTY_LABELS[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    public static function shouldShowChangeAttribute(string $attr): bool
    {
        return ! in_array($attr, self::HIDDEN_CHANGE_ATTRIBUTES, true);
    }

    public static function contextLineForActivity(Activity $activity): ?string
    {
        return ActivityLogContext::resolveForActivity($activity);
    }

    public static function activityTitle(Activity $activity): string
    {
        $title = trim((string) ($activity->description ?? 'Alteração'));
        if ($title === '') {
            $title = 'Alteração';
        }

        if (preg_match('/^Marcação criada$/u', $title)) {
            $origemLabel = ActivityLogMarcacaoOrigin::label(ActivityLogMarcacaoOrigin::inferFromActivity($activity));
            if ($origemLabel !== null) {
                $title = 'Marcação criada ('.$origemLabel.')';
            }
        }

        $subject = $activity->subject;
        $name = match (true) {
            $subject instanceof Agent => trim((string) $subject->name),
            $subject instanceof Client => trim((string) $subject->name),
            $subject instanceof User => trim((string) $subject->name),
            default => '',
        };

        if ($name === '' || str_contains($title, $name)) {
            return $title;
        }

        if (preg_match('/^(Membro|Cliente|Conta de utilizador)\s+(criad[oa]|atualizad[oa]|eliminad[oa]|alterad[oa])/iu', $title)) {
            return $title.': '.$name;
        }

        return $title;
    }

    public static function marcacaoOrigemLabel(Activity $activity): ?string
    {
        if (($activity->event ?? '') !== 'created') {
            return null;
        }

        $subject = $activity->subject;
        if ($subject instanceof CalendarEvent && ($subject->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            return null;
        }

        return ActivityLogMarcacaoOrigin::label(ActivityLogMarcacaoOrigin::inferFromActivity($activity));
    }

    public static function causerLabel(Activity $activity): ?string
    {
        $props = $activity->properties;
        if (is_object($props) && method_exists($props, 'get')) {
            $syntheticCauser = $props->get('synthetic_causer_label');
        } elseif (is_array($props)) {
            $syntheticCauser = $props['synthetic_causer_label'] ?? null;
        } else {
            $syntheticCauser = null;
        }

        if (is_string($syntheticCauser) && trim($syntheticCauser) !== '') {
            return trim($syntheticCauser);
        }

        $causer = $activity->causer;
        if ($causer instanceof User) {
            if ($causer->isBookingClient()) {
                $name = trim((string) $causer->name);

                return ($name !== '' ? $name : 'Cliente').' (cliente)';
            }

            $name = trim((string) $causer->name);

            return $name !== '' ? $name : null;
        }

        if (($activity->event ?? '') !== 'created') {
            return null;
        }

        if (ActivityLogMarcacaoOrigin::inferFromActivity($activity) === ActivityLogMarcacaoOrigin::ONLINE) {
            return 'Cliente (convidado)';
        }

        return null;
    }

    public static function contextLine(mixed $properties): ?string
    {
        return ActivityLogContext::contextFromProperties($properties);
    }

    public static function formatLogTimestamp(?DateTimeInterface $dateTime, ?int $storeId = null): string
    {
        return DateTimeDisplay::formatInstant($dateTime, $storeId, 'd/m/Y H:i:s');
    }

    public static function formatValue(?string $attr, mixed $value, ?int $storeId = null): string
    {
        if ($value === null) {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? 'Sim' : 'Não';
        }

        if ($attr === 'status' && is_string($value)) {
            return CalendarEvent::statuses()[$value]
                ?? Agent::statusLabels()[$value]
                ?? $value;
        }

        if ($attr === 'user_id' && self::isPositiveIntId($value)) {
            return self::resolveUserName((int) $value);
        }

        if ($attr === 'store_id' && self::isPositiveIntId($value)) {
            return self::resolveStoreName((int) $value);
        }

        if ($attr === 'client_id' && self::isPositiveIntId($value)) {
            return self::resolveClientName((int) $value);
        }

        if ($attr === 'role' && is_string($value)) {
            return User::roleLabel($value);
        }

        if (in_array($attr, ['commission_unit', 'retention_fee_unit'], true) && is_string($value)) {
            return match ($value) {
                Agent::COMMISSION_UNIT_PERCENT => 'Percentagem',
                Agent::COMMISSION_UNIT_EURO => 'Euro',
                default => $value,
            };
        }

        if (in_array($attr, ['commission_rate', 'retention_fee_rate'], true) && is_numeric($value)) {
            return number_format((float) $value, 2, ',', ' ');
        }

        if ($attr === 'payment_method' && is_string($value)) {
            return Sale::paymentMethods()[$value] ?? $value;
        }

        if ($attr === 'scope' && is_string($value)) {
            return match ($value) {
                Sale::SCOPE_BOOKING_RESERVA => 'Pré-pagamento',
                Sale::SCOPE_CAIXA_LIQUIDACAO => 'Pagamento em loja',
                default => $value,
            };
        }

        if (in_array($attr, ['valor', 'total', 'valor_pago', 'fundo_maneio', 'dinheiro_esperado', 'dinheiro_contado', 'diferenca'], true) && is_numeric($value)) {
            return number_format((float) $value, 2, ',', ' ').' €';
        }

        if (self::looksLikeDateTime($attr, $value)) {
            return self::formatDateTime($value, $attr, $storeId);
        }

        if (is_array($value) || is_object($value)) {
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $json !== false ? (strlen($json) > 50 ? substr($json, 0, 50).'…' : $json) : '[valor complexo]';
        }

        $str = (string) $value;

        return strlen($str) > 50 ? substr($str, 0, 50).'…' : $str;
    }

    public static function formatChange(string $attr, mixed $oldVal, mixed $newVal, ?int $storeId = null): string
    {
        if (self::looksLikeDateTime($attr, $oldVal) || self::looksLikeDateTime($attr, $newVal)) {
            $old = self::parseDateTime($oldVal, $attr, $storeId);
            $new = self::parseDateTime($newVal, $attr, $storeId);

            if ($old instanceof CarbonInterface && $new instanceof CarbonInterface) {
                if ($old->toDateString() === $new->toDateString()) {
                    return $old->format('d/m/Y').' '.$old->format('H:i').' → '.$new->format('H:i');
                }

                return self::formatDateTime($oldVal, $attr, $storeId).' → '.self::formatDateTime($newVal, $attr, $storeId);
            }
        }

        return self::formatValue($attr, $oldVal, $storeId).' → '.self::formatValue($attr, $newVal, $storeId);
    }

    private static function isPositiveIntId(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value > 0;
        }

        return false;
    }

    private static function resolveUserName(int $userId): string
    {
        if (array_key_exists($userId, self::$userNameCache)) {
            return self::$userNameCache[$userId];
        }

        $fallback = '#'.$userId;
        try {
            $name = trim((string) (User::query()->whereKey($userId)->value('name') ?? ''));
        } catch (\Throwable) {
            return self::$userNameCache[$userId] = $fallback;
        }

        return self::$userNameCache[$userId] = ($name !== '' ? $name : $fallback);
    }

    private static function resolveClientName(int $clientId): string
    {
        if (array_key_exists($clientId, self::$clientNameCache)) {
            return self::$clientNameCache[$clientId];
        }

        $fallback = '#'.$clientId;
        try {
            $name = trim((string) (Client::query()->whereKey($clientId)->value('name') ?? ''));
        } catch (\Throwable) {
            return self::$clientNameCache[$clientId] = $fallback;
        }

        return self::$clientNameCache[$clientId] = ($name !== '' ? $name : $fallback);
    }

    private static function resolveStoreName(int $storeId): string
    {
        if (array_key_exists($storeId, self::$storeNameCache)) {
            return self::$storeNameCache[$storeId];
        }

        $fallback = '#'.$storeId;
        try {
            $name = trim((string) (Store::query()->whereKey($storeId)->value('name') ?? ''));
        } catch (\Throwable) {
            return self::$storeNameCache[$storeId] = $fallback;
        }

        return self::$storeNameCache[$storeId] = ($name !== '' ? $name : $fallback);
    }

    private static function looksLikeDateTime(?string $attr, mixed $value): bool
    {
        if (! is_string($value) || $value === '') {
            return false;
        }

        if (in_array($attr, ['start_at', 'end_at', 'created_at', 'updated_at', 'cancellation_evaluated_at'], true)) {
            return true;
        }

        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}[T\s]/', $value);
    }

    private static function parseDateTime(mixed $value, ?string $attr = null, ?int $storeId = null): ?CarbonInterface
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            $parsed = Carbon::parse($value);

            // Horários de marcação são gravados como relógio de parede (sem offset na BD).
            if (self::isWallClockCalendarField($attr)) {
                return $parsed->utc();
            }

            return $parsed->timezone(self::timezone($storeId));
        } catch (\Throwable) {
            return null;
        }
    }

    private static function formatDateTime(mixed $value, ?string $attr = null, ?int $storeId = null): string
    {
        if (self::isWallClockCalendarField($attr)) {
            try {
                return DateTimeDisplay::marcacaoWallClock(Carbon::parse($value), 'd/m/Y H:i', (string) $value);
            } catch (\Throwable) {
                return (string) $value;
            }
        }

        $dt = self::parseDateTime($value, $attr, $storeId);

        return $dt instanceof CarbonInterface
            ? DateTimeDisplay::formatInstant($dt, $storeId, 'd/m/Y H:i')
            : (string) $value;
    }

    private static function isWallClockCalendarField(?string $attr): bool
    {
        return in_array($attr, ['start_at', 'end_at'], true);
    }

    private static function timezone(?int $storeId = null): string
    {
        if ($storeId !== null && $storeId > 0) {
            return StoreBusinessTime::timezoneForStore($storeId);
        }

        if (function_exists('app')) {
            $currentStoreId = app(CurrentStore::class)->tryId();
            if ($currentStoreId) {
                return StoreBusinessTime::timezoneForStore($currentStoreId);
            }
        }

        return DateTimeDisplay::businessTimezone();
    }
}
