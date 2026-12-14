<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\CrmSetting;
use App\Models\Store;
use App\Models\User;
use App\Support\BookingPublicUrl;
use App\Support\BookingTheme;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Definições operacionais por loja (Booking, flags de pagamento, tempo pessoal)
 * e aplicação em massa a todas as lojas da organização (menus Definições).
 */
class StoreOperationalSettingsService
{
    /**
     * @return list<int>
     */
    public function storeIdsForOrganization(int $organizationId): array
    {
        return Store::query()
            ->where('organization_id', $organizationId)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function representativeStoreId(int $organizationId): ?int
    {
        $ids = $this->storeIdsForOrganization($organizationId);

        return $ids[0] ?? null;
    }

    /**
     * Lojas da organização com nome (ordenadas).
     *
     * @return \Illuminate\Support\Collection<int, Store>
     */
    public function storesForOrganization(int $organizationId)
    {
        return Store::query()
            ->where('organization_id', $organizationId)
            ->orderBy('name')
            ->get(['id', 'name', 'organization_id']);
    }

    /**
     * Lojas cujas definições desta secção diferem da referência (não serão sobrescritas).
     *
     * @return list<array{id: int, name: string}>
     */
    public function storesWithSpecificBookingSettings(int $organizationId): array
    {
        return $this->storesDivergingFromRepresentative(
            $organizationId,
            fn (int $storeId): string => $this->bookingFingerprint($storeId),
        );
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function storesWithSpecificPaymentFlagSettings(int $organizationId): array
    {
        return $this->storesDivergingFromRepresentative(
            $organizationId,
            fn (int $storeId): string => $this->paymentFlagsFingerprint($storeId),
        );
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public function storesWithSpecificPersonalTimeSettings(int $organizationId): array
    {
        return $this->storesDivergingFromRepresentative(
            $organizationId,
            fn (int $storeId): string => $this->personalTimeFingerprint($storeId),
        );
    }

    /**
     * @param  callable(int): string  $fingerprint
     * @return list<array{id: int, name: string}>
     */
    private function storesDivergingFromRepresentative(int $organizationId, callable $fingerprint): array
    {
        $repId = $this->representativeStoreId($organizationId);
        if ($repId === null) {
            return [];
        }

        $baseline = $fingerprint($repId);
        $out = [];
        foreach ($this->storesForOrganization($organizationId) as $store) {
            $storeId = (int) $store->id;
            if ($storeId === $repId) {
                continue;
            }
            if ($fingerprint($storeId) !== $baseline) {
                $out[] = ['id' => $storeId, 'name' => (string) $store->name];
            }
        }

        return $out;
    }

    private function bookingFingerprint(int $storeId): string
    {
        return implode('|', [
            CrmSetting::bookingSlotHoldMinutes($storeId),
            CrmSetting::bookingMinLeadMinutes($storeId),
            CrmSetting::bookingCartTtlHours($storeId),
            CrmSetting::bookingSlotIntervalMinutes($storeId),
            CrmSetting::bookingSuggestedSlotsEnabled($storeId) ? '1' : '0',
            CrmSetting::bookingCancellationNoticeHours($storeId),
            CrmSetting::bookingAnyStaffRule($storeId),
            CrmSetting::bookingTheme($storeId),
            CrmSetting::bookingWidth($storeId),
            CrmSetting::bookingServicesLayout($storeId),
            md5(CrmSetting::bookingCancellationPolicyText($storeId)),
            (string) (Store::query()->whereKey($storeId)->value('booking_domain') ?? ''),
        ]);
    }

    private function paymentFlagsFingerprint(int $storeId): string
    {
        return implode('|', [
            CrmSetting::posGorjetaEnabled($storeId) ? '1' : '0',
            md5(json_encode(\App\Support\DepositPolicy::forStore($storeId), JSON_UNESCAPED_UNICODE) ?: ''),
        ]);
    }

    private function personalTimeFingerprint(int $storeId): string
    {
        return CrmSetting::personalTimeLimitStoreHours($storeId) ? '1' : '0';
    }

    /**
     * @return array<string, mixed>
     */
    public function bookingViewData(int $storeId): array
    {
        return [
            'bookingSlotHoldMinutes' => CrmSetting::bookingSlotHoldMinutes($storeId),
            'bookingMinLeadMinutes' => CrmSetting::bookingMinLeadMinutes($storeId),
            'bookingCartTtlHours' => CrmSetting::bookingCartTtlHours($storeId),
            'bookingSlotIntervalMinutes' => CrmSetting::bookingSlotIntervalMinutes($storeId),
            'bookingSlotIntervalOptions' => CrmSetting::BOOKING_SLOT_INTERVAL_MINUTES_OPTIONS,
            'bookingSuggestedSlotsEnabled' => CrmSetting::bookingSuggestedSlotsEnabled($storeId),
            'bookingCancellationNoticeHours' => CrmSetting::bookingCancellationNoticeHours($storeId),
            'bookingAnyStaffRules' => CrmSetting::bookingAnyStaffRulesUi(),
            'bookingAnyStaffRule' => CrmSetting::bookingAnyStaffRule($storeId),
            'bookingTheme' => CrmSetting::bookingTheme($storeId),
            'bookingThemes' => BookingTheme::registry(),
            'bookingWidth' => CrmSetting::bookingWidth($storeId),
            'bookingWidths' => CrmSetting::bookingWidths(),
            'bookingServicesLayout' => CrmSetting::bookingServicesLayout($storeId),
            'bookingServicesLayouts' => CrmSetting::bookingServicesLayouts(),
            'bookingCancellationPolicyText' => CrmSetting::bookingCancellationPolicyText($storeId),
            'bookingDomain' => (string) (Store::query()->whereKey($storeId)->value('booking_domain') ?? ''),
        ];
    }

    /**
     * @return array{
     *   booking_slot_hold_minutes: int,
     *   booking_min_lead_minutes?: int,
     *   booking_cart_ttl_hours: int,
     *   booking_slot_interval_minutes: int,
     *   booking_cancellation_notice_hours: int,
     *   booking_any_staff_rule: string,
     *   booking_theme: string|null
     * }
     */
    public function validateBooking(Request $request, int $fallbackStoreIdForRule): array
    {
        if ($request->exists('booking_domain')) {
            $rawDomain = $request->input('booking_domain');
            $request->merge([
                'booking_domain' => is_string($rawDomain) && trim($rawDomain) !== ''
                    ? BookingPublicUrl::normalizeHost($rawDomain)
                    : null,
            ]);
        }

        $validated = $request->validate([
            'booking_slot_hold_minutes' => ['required', 'integer', 'min:1', 'max:240'],
            'booking_min_lead_minutes' => ['nullable', 'integer', 'min:0', 'max:'.CrmSetting::BOOKING_MIN_LEAD_MINUTES_MAX],
            'booking_cart_ttl_hours' => [
                'required',
                'integer',
                'min:'.CrmSetting::BOOKING_CART_TTL_HOURS_MIN,
                'max:'.CrmSetting::BOOKING_CART_TTL_HOURS_MAX,
            ],
            'booking_slot_interval_minutes' => [
                'required',
                'integer',
                'in:'.implode(',', CrmSetting::BOOKING_SLOT_INTERVAL_MINUTES_OPTIONS),
            ],
            'booking_suggested_slots_enabled' => ['sometimes', 'boolean'],
            'booking_cancellation_notice_hours' => [
                'required',
                'integer',
                'min:'.CrmSetting::BOOKING_CANCELLATION_NOTICE_HOURS_MIN,
                'max:'.CrmSetting::BOOKING_CANCELLATION_NOTICE_HOURS_MAX,
            ],
            'booking_any_staff_rule' => ['nullable', 'string', 'in:'.implode(',', array_keys(CrmSetting::bookingAnyStaffRules()))],
            'booking_any_staff_rule_options' => ['nullable', 'array', 'min:1', 'max:1'],
            'booking_any_staff_rule_options.*' => ['string', 'in:'.implode(',', array_keys(CrmSetting::bookingAnyStaffRules()))],
            'booking_theme' => ['nullable', 'string', 'in:'.implode(',', array_keys(BookingTheme::registry()))],
            'booking_width' => ['nullable', 'string', 'in:'.implode(',', array_keys(CrmSetting::bookingWidths()))],
            'booking_services_layout' => ['nullable', 'string', 'in:'.implode(',', array_keys(CrmSetting::bookingServicesLayouts()))],
            'booking_cancellation_policy_text' => ['nullable', 'string', 'max:'.CrmSetting::BOOKING_CANCELLATION_POLICY_TEXT_MAX],
            'booking_domain' => ['nullable', 'string', 'max:255', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/'],
        ], [
            'booking_slot_hold_minutes.min' => 'O tempo de reserva deve ser pelo menos 1 minuto.',
            'booking_slot_hold_minutes.max' => 'O tempo de reserva não pode exceder 240 minutos.',
            'booking_min_lead_minutes.min' => 'A antecedência mínima não pode ser negativa.',
            'booking_min_lead_minutes.max' => 'A antecedência mínima não pode exceder 1440 minutos (24 horas).',
            'booking_cart_ttl_hours.min' => 'O tempo de memória do carrinho deve ser pelo menos 1 hora.',
            'booking_cart_ttl_hours.max' => 'O tempo de memória do carrinho não pode exceder 168 horas (7 dias).',
            'booking_slot_interval_minutes.in' => 'Escolha um intervalo de blocos válido.',
            'booking_cancellation_notice_hours.min' => 'O aviso mínimo não pode ser negativo.',
            'booking_cancellation_notice_hours.max' => 'O aviso mínimo não pode exceder 168 horas (7 dias).',
            'booking_any_staff_rule_options.max' => 'Selecione apenas uma regra de atribuição.',
            'booking_domain.regex' => 'Indique só o domínio, por exemplo booking.empresa.pt.',
            'booking_cancellation_policy_text.max' => 'O texto da política de cancelamento não pode exceder '.CrmSetting::BOOKING_CANCELLATION_POLICY_TEXT_MAX.' caracteres.',
        ]);

        $selectedRule = null;
        if (! empty($validated['booking_any_staff_rule_options']) && is_array($validated['booking_any_staff_rule_options'])) {
            $selectedRule = (string) ($validated['booking_any_staff_rule_options'][0] ?? '');
        } elseif (! empty($validated['booking_any_staff_rule'])) {
            $selectedRule = (string) $validated['booking_any_staff_rule'];
        }
        if ($selectedRule === null || $selectedRule === '') {
            $selectedRule = CrmSetting::bookingAnyStaffRule($fallbackStoreIdForRule);
        }

        return [
            'booking_slot_hold_minutes' => (int) $validated['booking_slot_hold_minutes'],
            'booking_min_lead_minutes' => isset($validated['booking_min_lead_minutes'])
                ? (int) $validated['booking_min_lead_minutes']
                : CrmSetting::bookingMinLeadMinutes($fallbackStoreIdForRule),
            'booking_cart_ttl_hours' => (int) $validated['booking_cart_ttl_hours'],
            'booking_slot_interval_minutes' => (int) $validated['booking_slot_interval_minutes'],
            'booking_suggested_slots_enabled' => $request->exists('booking_suggested_slots_enabled')
                ? $request->boolean('booking_suggested_slots_enabled')
                : CrmSetting::bookingSuggestedSlotsEnabled($fallbackStoreIdForRule),
            'booking_cancellation_notice_hours' => (int) $validated['booking_cancellation_notice_hours'],
            'booking_any_staff_rule' => $selectedRule,
            'booking_theme' => array_key_exists('booking_theme', $validated)
                ? (string) $validated['booking_theme']
                : null,
            'booking_width' => ! empty($validated['booking_width'])
                ? (string) $validated['booking_width']
                : null,
            'booking_services_layout' => ! empty($validated['booking_services_layout'])
                ? (string) $validated['booking_services_layout']
                : null,
            // Só entra quando o formulário envia o campo; vazio apaga o texto
            ...($request->exists('booking_cancellation_policy_text')
                ? ['booking_cancellation_policy_text' => (string) ($validated['booking_cancellation_policy_text'] ?? '')]
                : []),
            'booking_domain' => $validated['booking_domain'] ?? null,
        ];
    }

    /**
     * @param  array{
     *   booking_slot_hold_minutes: int,
     *   booking_min_lead_minutes?: int,
     *   booking_cart_ttl_hours: int,
     *   booking_slot_interval_minutes: int,
     *   booking_cancellation_notice_hours: int,
     *   booking_any_staff_rule: string,
     *   booking_theme: string|null
     * }  $data
     */
    public function applyBookingToStore(array $data, int $storeId): void
    {
        CrmSetting::setInt(CrmSetting::KEY_BOOKING_SLOT_HOLD_MINUTES, $data['booking_slot_hold_minutes'], $storeId);
        if (array_key_exists('booking_min_lead_minutes', $data)) {
            CrmSetting::setInt(CrmSetting::KEY_BOOKING_MIN_LEAD_MINUTES, (int) $data['booking_min_lead_minutes'], $storeId);
        }
        CrmSetting::setBookingCartTtlHours($data['booking_cart_ttl_hours'], $storeId);
        CrmSetting::setInt(CrmSetting::KEY_BOOKING_SLOT_INTERVAL_MINUTES, $data['booking_slot_interval_minutes'], $storeId);
        if (array_key_exists('booking_suggested_slots_enabled', $data)) {
            CrmSetting::setBookingSuggestedSlotsEnabled((bool) $data['booking_suggested_slots_enabled'], $storeId);
        }
        CrmSetting::setBookingCancellationNoticeHours($data['booking_cancellation_notice_hours'], $storeId);
        CrmSetting::setString(CrmSetting::KEY_BOOKING_ANY_STAFF_RULE, $data['booking_any_staff_rule'], $storeId);
        if ($data['booking_theme'] !== null) {
            CrmSetting::setBookingTheme($data['booking_theme'], $storeId);
        }
        if (($data['booking_width'] ?? null) !== null) {
            CrmSetting::setBookingWidth((string) $data['booking_width'], $storeId);
        }
        if (($data['booking_services_layout'] ?? null) !== null) {
            CrmSetting::setBookingServicesLayout((string) $data['booking_services_layout'], $storeId);
        }
        if (array_key_exists('booking_cancellation_policy_text', $data)) {
            CrmSetting::setBookingCancellationPolicyText((string) $data['booking_cancellation_policy_text'], $storeId);
        }
        if (array_key_exists('booking_domain', $data)) {
            $store = Store::query()->find($storeId);
            if ($store instanceof Store) {
                $domain = $data['booking_domain'];
                $store->booking_domain = is_string($domain) && $domain !== '' ? $domain : null;
                $store->save();
            }
        }
    }

    /**
     * @param  array{
     *   booking_slot_hold_minutes: int,
     *   booking_min_lead_minutes?: int,
     *   booking_cart_ttl_hours: int,
     *   booking_slot_interval_minutes: int,
     *   booking_cancellation_notice_hours: int,
     *   booking_any_staff_rule: string,
     *   booking_theme: string|null
     * }  $data
     */
    public function applyBookingToOrganization(array $data, int $organizationId, bool $overwriteAll = false): void
    {
        $repId = $this->representativeStoreId($organizationId);
        $baseline = (! $overwriteAll && $repId !== null) ? $this->bookingFingerprint($repId) : null;

        foreach ($this->storeIdsForOrganization($organizationId) as $storeId) {
            if ($baseline !== null
                && $storeId !== $repId
                && $this->bookingFingerprint($storeId) !== $baseline) {
                continue;
            }
            $this->applyBookingToStore($data, $storeId);
        }
    }

    /**
     * Copia as definições gerais de Booking (loja de referência / Definições) para esta loja.
     */
    public function resetBookingToGeneral(Store $store): bool
    {
        $orgId = (int) $store->organization_id;
        $storeId = (int) $store->id;
        $repId = $this->representativeStoreId($orgId);
        if ($repId === null || $repId === $storeId) {
            return false;
        }

        $before = $this->bookingFingerprint($storeId);
        $general = $this->bookingFingerprint($repId);
        if ($before === $general) {
            return false;
        }

        $this->applyBookingToStore([
            'booking_slot_hold_minutes' => CrmSetting::bookingSlotHoldMinutes($repId),
            'booking_min_lead_minutes' => CrmSetting::bookingMinLeadMinutes($repId),
            'booking_cart_ttl_hours' => CrmSetting::bookingCartTtlHours($repId),
            'booking_slot_interval_minutes' => CrmSetting::bookingSlotIntervalMinutes($repId),
            'booking_suggested_slots_enabled' => CrmSetting::bookingSuggestedSlotsEnabled($repId),
            'booking_cancellation_notice_hours' => CrmSetting::bookingCancellationNoticeHours($repId),
            'booking_any_staff_rule' => CrmSetting::bookingAnyStaffRule($repId),
            'booking_theme' => CrmSetting::bookingTheme($repId),
            'booking_width' => CrmSetting::bookingWidth($repId),
            'booking_services_layout' => CrmSetting::bookingServicesLayout($repId),
            'booking_domain' => Store::query()->whereKey($repId)->value('booking_domain'),
        ], $storeId);

        // Confirma que ficou igual às gerais (senão o alerta nas Definições continuaria).
        return $this->bookingFingerprint($storeId) === $general;
    }

    public function storeHasSpecificBookingSettings(Store $store): bool
    {
        $orgId = (int) $store->organization_id;
        $storeId = (int) $store->id;
        $repId = $this->representativeStoreId($orgId);
        if ($repId === null || $repId === $storeId) {
            return false;
        }

        return $this->bookingFingerprint($storeId) !== $this->bookingFingerprint($repId);
    }

    /**
     * @return array{
     *     onlineBookingPaymentRequired: bool,
     *     posGorjetaEnabled: bool,
     *     depositPolicy: array{agenda_enabled: bool, booking_enabled: bool, tiers: list<array{up_to: float|null, mode: string, value: float}>}
     * }
     */
    public function paymentFlagsViewData(int $storeId): array
    {
        $depositPolicy = \App\Support\DepositPolicy::forStore($storeId);

        return [
            'onlineBookingPaymentRequired' => (bool) ($depositPolicy['booking_enabled'] ?? false),
            'posGorjetaEnabled' => CrmSetting::posGorjetaEnabled($storeId),
            'depositPolicy' => $depositPolicy,
        ];
    }

    /**
     * @param  array{agenda_enabled?: mixed, booking_enabled?: mixed, enabled?: mixed, tiers?: mixed}|null  $depositPolicy
     */
    public function applyPaymentFlagsToStore(
        bool $posGorjetaEnabled,
        int $storeId,
        ?array $depositPolicy = null,
    ): void {
        CrmSetting::setBool(CrmSetting::KEY_POS_GORJETA_ENABLED, $posGorjetaEnabled, $storeId);
        if (is_array($depositPolicy)) {
            \App\Support\DepositPolicy::setForStore($depositPolicy, $storeId);
        }
    }

    /**
     * @param  array{agenda_enabled?: mixed, booking_enabled?: mixed, enabled?: mixed, tiers?: mixed}|null  $depositPolicy
     */
    public function applyPaymentFlagsToOrganization(
        bool $posGorjetaEnabled,
        int $organizationId,
        bool $overwriteAll = false,
        ?array $depositPolicy = null,
    ): void {
        $repId = $this->representativeStoreId($organizationId);
        $baseline = (! $overwriteAll && $repId !== null) ? $this->paymentFlagsFingerprint($repId) : null;

        foreach ($this->storeIdsForOrganization($organizationId) as $storeId) {
            if ($baseline !== null
                && $storeId !== $repId
                && $this->paymentFlagsFingerprint($storeId) !== $baseline) {
                continue;
            }
            $this->applyPaymentFlagsToStore(
                $posGorjetaEnabled,
                $storeId,
                $depositPolicy,
            );
        }
    }

    public function resetPaymentFlagsToGeneral(Store $store): bool
    {
        $orgId = (int) $store->organization_id;
        $storeId = (int) $store->id;
        $repId = $this->representativeStoreId($orgId);
        if ($repId === null || $repId === $storeId) {
            return false;
        }
        if ($this->paymentFlagsFingerprint($storeId) === $this->paymentFlagsFingerprint($repId)) {
            return false;
        }

        $this->applyPaymentFlagsToStore(
            CrmSetting::posGorjetaEnabled($repId),
            $storeId,
            \App\Support\DepositPolicy::forStore($repId),
        );

        return true;
    }

    public function storeHasSpecificPaymentFlagSettings(Store $store): bool
    {
        $orgId = (int) $store->organization_id;
        $storeId = (int) $store->id;
        $repId = $this->representativeStoreId($orgId);
        if ($repId === null || $repId === $storeId) {
            return false;
        }

        return $this->paymentFlagsFingerprint($storeId) !== $this->paymentFlagsFingerprint($repId);
    }

    /**
     * @return array{enabled: bool, tiers: list<array{up_to: float|null, mode: string, value: float}>}
     */
    public function depositPolicyFromRequest(\Illuminate\Http\Request $request): array
    {
        return \App\Support\DepositPolicy::normalize([
            'agenda_enabled' => $request->boolean('deposit_agenda_enabled'),
            'booking_enabled' => $request->boolean('deposit_booking_enabled'),
            'tiers' => $request->input('deposit_tiers', []),
            'who_pays' => $request->input('deposit_who_pays'),
            'rules_deposit_after' => $request->input('deposit_rules_deposit_after'),
            'rules_full_after' => $request->input('deposit_rules_full_after'),
            'rules_window_months' => $request->input('deposit_rules_window_months'),
            'rules_count_from' => $request->input('deposit_rules_count_from'),
            // Ausente no formulário = mantém o valor por defeito (ligado).
            'rules_reset_after_full_paid' => $request->has('deposit_rules_reset_after_full_paid')
                ? $request->boolean('deposit_rules_reset_after_full_paid')
                : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function depositPolicyValidationRules(string $prefix = ''): array
    {
        $p = $prefix;

        return [
            $p.'deposit_agenda_enabled' => ['sometimes', 'boolean'],
            $p.'deposit_booking_enabled' => ['sometimes', 'boolean'],
            $p.'deposit_tiers' => ['nullable', 'array', 'min:1'],
            $p.'deposit_tiers.*.up_to' => ['nullable', 'numeric', 'min:0'],
            $p.'deposit_tiers.*.mode' => ['required_with:'.$p.'deposit_tiers', 'string', 'in:percent,fixed'],
            $p.'deposit_tiers.*.value' => ['required_with:'.$p.'deposit_tiers', 'numeric', 'min:0'],
            $p.'deposit_who_pays' => ['nullable', 'string', 'in:all,none,rules'],
            $p.'deposit_rules_deposit_after' => ['nullable', 'integer', 'min:1', 'max:20'],
            $p.'deposit_rules_full_after' => ['nullable', 'integer', 'min:0', 'max:20'],
            $p.'deposit_rules_window_months' => ['nullable', 'integer', 'min:1', 'max:36'],
            $p.'deposit_rules_count_from' => ['nullable', 'date_format:Y-m-d'],
            $p.'deposit_rules_reset_after_full_paid' => ['sometimes', 'boolean'],
        ];
    }

    public function applyPersonalTimeLimitToStore(bool $limit, int $storeId): void
    {
        CrmSetting::setPersonalTimeLimitStoreHours($limit, $storeId);
    }

    public function applyPersonalTimeLimitToOrganization(bool $limit, int $organizationId, bool $overwriteAll = false): void
    {
        $repId = $this->representativeStoreId($organizationId);
        $baseline = (! $overwriteAll && $repId !== null) ? $this->personalTimeFingerprint($repId) : null;

        foreach ($this->storeIdsForOrganization($organizationId) as $storeId) {
            if ($baseline !== null
                && $storeId !== $repId
                && $this->personalTimeFingerprint($storeId) !== $baseline) {
                continue;
            }
            $this->applyPersonalTimeLimitToStore($limit, $storeId);
        }
    }

    public function resetPersonalTimeToGeneral(Store $store): bool
    {
        $orgId = (int) $store->organization_id;
        $storeId = (int) $store->id;
        $repId = $this->representativeStoreId($orgId);
        if ($repId === null || $repId === $storeId) {
            return false;
        }
        if ($this->personalTimeFingerprint($storeId) === $this->personalTimeFingerprint($repId)) {
            return false;
        }

        $this->applyPersonalTimeLimitToStore(
            CrmSetting::personalTimeLimitStoreHours($repId),
            $storeId,
        );

        return true;
    }

    public function storeHasSpecificPersonalTimeSettings(Store $store): bool
    {
        $orgId = (int) $store->organization_id;
        $storeId = (int) $store->id;
        $repId = $this->representativeStoreId($orgId);
        if ($repId === null || $repId === $storeId) {
            return false;
        }

        return $this->personalTimeFingerprint($storeId) !== $this->personalTimeFingerprint($repId);
    }

    /**
     * @return array{agents: \Illuminate\Support\Collection, personalTimeLimitStoreHours: bool, storeHoursLabel: string, roles: array<string, string>, showStoreColumn: bool}
     */
    public function equipaViewDataForStore(Store $store): array
    {
        $storeId = (int) $store->id;
        $agents = Agent::query()
            ->activeTeamMembers($storeId)
            ->with(['user:id,name,role', 'store:id,name'])
            ->orderBy('agenda_order')
            ->orderBy('name')
            ->get();

        return [
            'agents' => $agents,
            'roles' => User::roles(),
            'personalTimeLimitStoreHours' => CrmSetting::personalTimeLimitStoreHours($storeId),
            'storeHoursLabel' => $store->hoursDisplayLabel(),
            'showStoreColumn' => false,
        ];
    }

    /**
     * @return array{agents: \Illuminate\Support\Collection, personalTimeLimitStoreHours: bool, storeHoursLabel: string, roles: array<string, string>, showStoreColumn: bool}
     */
    public function equipaViewDataForOrganization(int $organizationId): array
    {
        $storeIds = $this->storeIdsForOrganization($organizationId);
        $repId = $storeIds[0] ?? 0;
        $repStore = $repId > 0 ? Store::query()->find($repId) : null;

        $agents = Agent::query()
            ->whereIn('store_id', $storeIds)
            ->where('status', '!=', Agent::STATUS_INACTIVE)
            ->with(['user:id,name,role', 'store:id,name'])
            ->orderBy('store_id')
            ->orderBy('agenda_order')
            ->orderBy('name')
            ->get();

        return [
            'agents' => $agents,
            'roles' => User::roles(),
            'personalTimeLimitStoreHours' => $repId > 0
                ? CrmSetting::personalTimeLimitStoreHours($repId)
                : false,
            'storeHoursLabel' => $repStore?->hoursDisplayLabel() ?? '09:00–20:00',
            'showStoreColumn' => true,
        ];
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $members
     * @param  list<int>  $allowedStoreIds
     */
    public function applyEquipaMembers(array $members, array $allowedStoreIds): void
    {
        foreach ($members as $agentId => $row) {
            $isVisibleInAgenda = (bool) ($row['visible_in_agenda'] ?? false);
            $agendaOrder = $row['agenda_order'] ?? null;
            if ($isVisibleInAgenda && ($agendaOrder === null || $agendaOrder === '')) {
                throw ValidationException::withMessages([
                    "members.$agentId.agenda_order" => 'Indique a ordem na agenda para membros visíveis na agenda.',
                ]);
            }
        }

        $agentIds = array_map('intval', array_keys($members));
        if ($agentIds === []) {
            return;
        }

        $agents = Agent::query()
            ->whereIn('store_id', $allowedStoreIds)
            ->with('user:id,role')
            ->whereIn('id', $agentIds)
            ->get()
            ->keyBy('id');

        DB::transaction(function () use ($members, $agents): void {
            foreach ($members as $agentId => $row) {
                $agent = $agents->get((int) $agentId);
                if (! $agent || ! $agent->user) {
                    continue;
                }

                $role = (string) ($row['role'] ?? $agent->user->role);
                if ($agent->user->role !== $role) {
                    $agent->user->role = $role;
                    $agent->user->save();
                }

                $visibleAgenda = (bool) ($row['visible_in_agenda'] ?? false);
                $visibleBooking = (bool) ($row['visible_in_booking'] ?? false);
                $agendaOrder = $visibleAgenda ? (int) ($row['agenda_order'] ?? 0) : 0;

                $agent->update([
                    'visible_in_agenda' => $visibleAgenda,
                    'visible_in_booking' => $visibleBooking,
                    'agenda_order' => $agendaOrder,
                ]);
            }
        });
    }
}
