{{-- Variáveis: bookingThemes, bookingTheme, bookingSlotIntervalOptions, bookingSlotIntervalMinutes, bookingSlotHoldMinutes, bookingCartTtlHours, bookingAnyStaffRules, bookingAnyStaffRule, bookingCancellationNoticeHours --}}
@php
  $idPrefix = $idPrefix ?? '';
@endphp

<div class="uedit-section mb-4">
  <div class="uedit-section-title">Aparência do Booking</div>
  <div class="row g-3">
    @foreach(($bookingThemes ?? []) as $theme)
      @php
        $themeId = $theme['id'];
        [$previewBg, $previewAccent] = match ($themeId) {
            \App\Support\BookingTheme::MINIMAL => ['#ffffff', '#111111'],
            default => ['#f3f4f6', '#0d6efd'],
        };
      @endphp
      <div class="col-12 col-md-6 col-xl-4">
        <label class="d-block h-100 mb-0">
          <input
            class="form-check-input visually-hidden booking-theme-radio"
            type="radio"
            name="booking_theme"
            value="{{ $themeId }}"
            @checked(old('booking_theme', $bookingTheme ?? \App\Support\BookingTheme::FALLBACK) === $themeId)
          >
          <span class="card h-100 booking-theme-card {{ old('booking_theme', $bookingTheme ?? \App\Support\BookingTheme::FALLBACK) === $themeId ? 'is-selected' : '' }}">
            <span class="card-body d-flex flex-column gap-2">
              <span class="booking-theme-card__preview rounded-3 border" style="background: {{ $previewBg }}; --preview-accent: {{ $previewAccent }};" aria-hidden="true">
                <span class="booking-theme-card__preview-bar"></span>
                <span class="booking-theme-card__preview-chip booking-theme-card__preview-chip--active"></span>
                <span class="booking-theme-card__preview-chip"></span>
                <span class="booking-theme-card__preview-line"></span>
                <span class="booking-theme-card__preview-line booking-theme-card__preview-line--short"></span>
              </span>
              <span class="fw-semibold text-body">{{ $theme['label'] }}</span>
              <span class="small text-muted lh-sm">{{ $theme['description'] }}</span>
            </span>
          </span>
        </label>
      </div>
    @endforeach
  </div>
  @error('booking_theme')
    <div class="text-danger small mt-2">{{ $message }}</div>
  @enderror

  <div class="row g-3 mt-2">
    <div class="col-12 col-md-6 col-lg-4">
      <label for="{{ $idPrefix }}booking_width" class="form-label fw-semibold mb-1">Largura do Booking</label>
      <select id="{{ $idPrefix }}booking_width" name="booking_width" class="form-select @error('booking_width') is-invalid @enderror">
        @foreach(($bookingWidths ?? \App\Models\CrmSetting::bookingWidths()) as $widthId => $widthLabel)
          <option value="{{ $widthId }}" @selected(old('booking_width', $bookingWidth ?? \App\Models\CrmSetting::BOOKING_WIDTH_WIDE) === $widthId)>{{ $widthLabel }}</option>
        @endforeach
      </select>
      <div class="form-text">Aplica-se ao tema Minimal, em ecrãs grandes.</div>
      @error('booking_width')
        <div class="invalid-feedback">{{ $message }}</div>
      @enderror
    </div>
    <div class="col-12 col-md-6 col-lg-4">
      <label for="{{ $idPrefix }}booking_services_layout" class="form-label fw-semibold mb-1">Serviços no Booking</label>
      <select id="{{ $idPrefix }}booking_services_layout" name="booking_services_layout" class="form-select @error('booking_services_layout') is-invalid @enderror">
        @foreach(($bookingServicesLayouts ?? \App\Models\CrmSetting::bookingServicesLayouts()) as $layoutId => $layoutLabel)
          <option value="{{ $layoutId }}" @selected(old('booking_services_layout', $bookingServicesLayout ?? \App\Models\CrmSetting::BOOKING_SERVICES_LAYOUT_GRID) === $layoutId)>{{ $layoutLabel }}</option>
        @endforeach
      </select>
      <div class="form-text">Aplica-se ao tema Minimal, em ecrãs grandes.</div>
      @error('booking_services_layout')
        <div class="invalid-feedback">{{ $message }}</div>
      @enderror
    </div>
  </div>
</div>

<div class="uedit-section mb-4 mt-5">
  <div class="uedit-section-title">Marcações</div>

  <div class="row g-3 align-items-end">
    <div class="col-12 col-md-4 col-lg-3">
      <label for="{{ $idPrefix }}booking_slot_interval_minutes" class="form-label fw-semibold mb-1">Blocos de horários</label>
      <select id="{{ $idPrefix }}booking_slot_interval_minutes" name="booking_slot_interval_minutes" class="form-select @error('booking_slot_interval_minutes') is-invalid @enderror" required>
        @foreach(($bookingSlotIntervalOptions ?? \App\Models\CrmSetting::BOOKING_SLOT_INTERVAL_MINUTES_OPTIONS) as $minutes)
          <option value="{{ $minutes }}" @selected((int) old('booking_slot_interval_minutes', $bookingSlotIntervalMinutes ?? \App\Models\CrmSetting::BOOKING_SLOT_INTERVAL_MINUTES_DEFAULT) === (int) $minutes)>
            De {{ $minutes }} em {{ $minutes }} minutos
          </option>
        @endforeach
      </select>
      @error('booking_slot_interval_minutes')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    </div>
  </div>
  <p class="small text-muted mb-0 mt-2">
    Define os horários apresentados ao cliente no Booking (ex.: 10:00, 10:30…). A agenda interna e a duração dos serviços não são alteradas.
  </p>

  <div class="mt-4 py-3 border-top">
    <div class="d-flex align-items-center gap-2">
      <label class="fw-semibold mb-0" for="{{ $idPrefix }}booking_suggested_slots_enabled" style="cursor: pointer">Próximos horários sugeridos</label>
      <div class="form-check form-switch m-0">
        <input type="hidden" name="booking_suggested_slots_enabled" value="0">
        <input
          class="form-check-input"
          type="checkbox"
          name="booking_suggested_slots_enabled"
          value="1"
          id="{{ $idPrefix }}booking_suggested_slots_enabled"
          @checked((bool) old('booking_suggested_slots_enabled', $bookingSuggestedSlotsEnabled ?? true))
        >
      </div>
    </div>
    <p class="small text-muted mb-0 mt-2">
      Ligado: mostra primeiro alguns horários sugeridos. Desligado: todos os horários livres (manhã e tarde) de imediato.
    </p>
  </div>

  <div class="row g-3 align-items-end mt-3">
    <div class="col-12 col-md-4 col-lg-3">
      <label for="{{ $idPrefix }}booking_min_lead_minutes" class="form-label fw-semibold mb-1">Antecedência mínima para marcar</label>
      <div class="input-group">
        <input id="{{ $idPrefix }}booking_min_lead_minutes" name="booking_min_lead_minutes" type="number" min="0" max="1440" step="5"
          class="form-control @error('booking_min_lead_minutes') is-invalid @enderror"
          value="{{ old('booking_min_lead_minutes', $bookingMinLeadMinutes ?? \App\Models\CrmSetting::bookingMinLeadMinutes()) }}" required>
        <span class="input-group-text">min</span>
      </div>
      @error('booking_min_lead_minutes')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    </div>
  </div>
  <p class="small text-muted mb-0 mt-2">
    O booking só mostra horários a partir de agora + este tempo (ex.: 30 min às 10:00 → a partir das 10:30).
  </p>

  <div class="row g-3 align-items-end mt-3">
    <div class="col-12 col-md-4 col-lg-3">
      <label for="{{ $idPrefix }}booking_slot_hold_minutes" class="form-label fw-semibold mb-1">Reserva temporária do slot</label>
      <div class="input-group">
        <input id="{{ $idPrefix }}booking_slot_hold_minutes" name="booking_slot_hold_minutes" type="number" min="1" max="240" step="1"
          class="form-control @error('booking_slot_hold_minutes') is-invalid @enderror"
          value="{{ old('booking_slot_hold_minutes', $bookingSlotHoldMinutes) }}" required>
        <span class="input-group-text">min</span>
      </div>
      @error('booking_slot_hold_minutes')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    </div>
  </div>
  <p class="small text-muted mb-0 mt-2">
    Tempo usado no checkout para reservar o horário temporariamente.
  </p>

  <div class="row g-3 align-items-end mt-3">
    <div class="col-12 col-md-4 col-lg-3">
      <label for="{{ $idPrefix }}booking_cart_ttl_hours" class="form-label fw-semibold mb-1">Memória dos serviços escolhidos</label>
      <div class="input-group">
        <input id="{{ $idPrefix }}booking_cart_ttl_hours" name="booking_cart_ttl_hours" type="number"
          min="{{ \App\Models\CrmSetting::BOOKING_CART_TTL_HOURS_MIN }}"
          max="{{ \App\Models\CrmSetting::BOOKING_CART_TTL_HOURS_MAX }}"
          step="1"
          class="form-control @error('booking_cart_ttl_hours') is-invalid @enderror"
          value="{{ old('booking_cart_ttl_hours', $bookingCartTtlHours ?? \App\Models\CrmSetting::BOOKING_CART_TTL_HOURS_DEFAULT) }}"
          required>
        <span class="input-group-text">horas</span>
      </div>
      @error('booking_cart_ttl_hours')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    </div>
  </div>
  <p class="small text-muted mb-0 mt-2">
    Após este tempo, limpa serviços (e o resto da seleção) guardados no browser do cliente. Predefinido: 12 horas.
  </p>
</div>

<div class="uedit-section mb-4 mt-5">
  <div class="uedit-section-title">Regras de Qualquer Staff</div>
  <div class="d-flex flex-column gap-3">
    @foreach(($bookingAnyStaffRules ?? []) as $value => $rule)
      <label class="form-check d-flex align-items-start gap-2 mb-0">
        <input class="form-check-input mt-1 flex-shrink-0" type="radio" name="booking_any_staff_rule" value="{{ $value }}"
          @checked(old('booking_any_staff_rule', $bookingAnyStaffRule ?? '') === $value)>
        <span class="form-check-label">
          <span class="d-block fw-semibold text-body">{{ $rule['title'] }}</span>
          <span class="d-block small text-muted mt-1 lh-sm">{{ $rule['description'] }}</span>
        </span>
      </label>
    @endforeach
  </div>
  @error('booking_any_staff_rule')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
</div>

<div class="uedit-section mb-4 mt-5">
  <div class="uedit-section-title">Cancelamento</div>
  <div class="row g-3 align-items-end">
    <div class="col-12 col-md-5">
      <label for="{{ $idPrefix }}booking_cancellation_notice_hours" class="form-label fw-semibold mb-1">Aviso mínimo (horas)</label>
      <div class="input-group">
        <input id="{{ $idPrefix }}booking_cancellation_notice_hours" name="booking_cancellation_notice_hours" type="number"
          min="{{ \App\Models\CrmSetting::BOOKING_CANCELLATION_NOTICE_HOURS_MIN }}"
          max="{{ \App\Models\CrmSetting::BOOKING_CANCELLATION_NOTICE_HOURS_MAX }}" step="1"
          class="form-control @error('booking_cancellation_notice_hours') is-invalid @enderror"
          value="{{ old('booking_cancellation_notice_hours', $bookingCancellationNoticeHours) }}" required>
        <span class="input-group-text">h</span>
      </div>
      @error('booking_cancellation_notice_hours')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    </div>
  </div>
  <p class="small text-muted mb-0 mt-2">Prazo mínimo antes da marcação para cancelar sem perder o pré-pagamento.</p>
  <div class="mt-3">
    <label for="{{ $idPrefix }}booking_cancellation_policy_text" class="form-label fw-semibold mb-1">Texto da política de cancelamento</label>
    <textarea id="{{ $idPrefix }}booking_cancellation_policy_text" name="booking_cancellation_policy_text" rows="3"
      maxlength="{{ \App\Models\CrmSetting::BOOKING_CANCELLATION_POLICY_TEXT_MAX }}"
      class="form-control @error('booking_cancellation_policy_text') is-invalid @enderror"
      placeholder="Ex.: Pode cancelar ou reagendar sem custos até 3 horas antes da hora marcada…">{{ old('booking_cancellation_policy_text', $bookingCancellationPolicyText ?? '') }}</textarea>
    @error('booking_cancellation_policy_text')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    <p class="small text-muted mb-0 mt-2">Aparece no Booking, no passo de confirmação. Deixe vazio para não mostrar.</p>
  </div>
</div>

<div class="uedit-section mb-0">
  <div class="uedit-section-title">Domínio de marcação</div>
  <label class="form-label" for="{{ $idPrefix }}booking_domain">Domínio público</label>
  <input
    type="text"
    id="{{ $idPrefix }}booking_domain"
    name="booking_domain"
    class="form-control @error('booking_domain') is-invalid @enderror"
    value="{{ old('booking_domain', $store->booking_domain ?? '') }}"
    placeholder="booking.fadastudio.pt"
    maxlength="255"
    autocomplete="off"
    spellcheck="false"
  >
  @error('booking_domain')<div class="invalid-feedback">{{ $message }}</div>@enderror
  <p class="form-text mb-0">
    Só o domínio, sem https e sem caminho. Exemplo: booking.fadastudio.pt.
    A marcação desta loja fica https://esse-domínio/{{ $store->slug }} e cada técnica https://esse-domínio/{{ $store->slug }}/slug-da-tecnica.
    Vazio mantém o endereço do CRM, com /booking no caminho.
  </p>
</div>

<style>
  .booking-theme-card { cursor: pointer; transition: border-color 0.15s ease, box-shadow 0.15s ease; border: 2px solid transparent; }
  .booking-theme-card.is-selected, .booking-theme-radio:checked + .booking-theme-card { border-color: var(--accent-color, #0d6efd); box-shadow: 0 0 0 1px var(--accent-color, #0d6efd); }
  .booking-theme-card__preview { display: grid; gap: 0.45rem; min-height: 5.5rem; padding: 0.75rem; }
  .booking-theme-card__preview-bar { display: block; height: 0.45rem; width: 38%; border-radius: 999px; background: var(--preview-accent); opacity: 0.85; }
  .booking-theme-card__preview-chip { display: inline-block; width: 2.2rem; height: 0.65rem; border-radius: 999px; border: 1px solid #d8d8d8; background: #fff; margin-right: 0.25rem; }
  .booking-theme-card__preview-chip--active { background: var(--preview-accent); border-color: var(--preview-accent); }
  .booking-theme-card__preview-line { display: block; height: 0.35rem; width: 72%; border-radius: 999px; background: rgba(17, 17, 17, 0.08); }
  .booking-theme-card__preview-line--short { width: 48%; }
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('.booking-theme-radio').forEach(function (radio) {
    radio.addEventListener('change', function () {
      document.querySelectorAll('.booking-theme-card').forEach(function (card) { card.classList.remove('is-selected'); });
      if (radio.checked) radio.closest('label')?.querySelector('.booking-theme-card')?.classList.add('is-selected');
    });
  });
});
</script>
