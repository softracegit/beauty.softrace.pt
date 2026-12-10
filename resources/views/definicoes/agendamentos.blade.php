@extends('definicoes.layout')

@section('definicoes_content')
  <form method="post" action="{{ route('definicoes.marcacoes.update') }}" id="definicoes-booking-form">
    @csrf

    <div class="card">
      <div class="card-header">
        <h5 class="card-title mb-0">Aparência do Booking</h5>
      </div>
      <div class="card-body">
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
                    <span
                      class="booking-theme-card__preview rounded-3 border"
                      style="background: {{ $previewBg }}; --preview-accent: {{ $previewAccent }};"
                      aria-hidden="true"
                    >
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
            <label for="booking_width" class="form-label fw-semibold mb-1">Largura do Booking</label>
            <select id="booking_width" name="booking_width" class="form-select @error('booking_width') is-invalid @enderror">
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
            <label for="booking_services_layout" class="form-label fw-semibold mb-1">Serviços no Booking</label>
            <select id="booking_services_layout" name="booking_services_layout" class="form-select @error('booking_services_layout') is-invalid @enderror">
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
    </div>

    <div class="card mt-3">
      <div class="card-header">
        <h5 class="card-title mb-0">Horários e checkout</h5>
      </div>
      <div class="card-body">
        <p class="text-muted small mb-4">
          Define o intervalo dos horários oferecidos no Booking público e o tempo de bloqueio temporário durante o checkout.
        </p>

        <div class="row g-3 align-items-end">
          <div class="col-12 col-md-4 col-lg-3">
            <label for="booking_slot_interval_minutes" class="form-label fw-semibold mb-1">Blocos de horários</label>
            <select
              id="booking_slot_interval_minutes"
              name="booking_slot_interval_minutes"
              class="form-select @error('booking_slot_interval_minutes') is-invalid @enderror"
              required
            >
              @foreach(($bookingSlotIntervalOptions ?? \App\Models\CrmSetting::BOOKING_SLOT_INTERVAL_MINUTES_OPTIONS) as $minutes)
                <option
                  value="{{ $minutes }}"
                  @selected((int) old('booking_slot_interval_minutes', $bookingSlotIntervalMinutes ?? \App\Models\CrmSetting::BOOKING_SLOT_INTERVAL_MINUTES_DEFAULT) === (int) $minutes)
                >
                  De {{ $minutes }} em {{ $minutes }} minutos
                </option>
              @endforeach
            </select>
            @error('booking_slot_interval_minutes')
              <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
          </div>
        </div>
        <p class="small text-muted mb-0 mt-2 w-100">
          Define os horários apresentados ao cliente no Booking (ex.: 10:00, 10:30…). A agenda interna e a duração dos serviços não são alteradas; continua a mostrar os horários livres mais próximos dentro deste intervalo.
        </p>

        <div class="mt-4 py-3 border-top">
          <div class="d-flex align-items-center gap-2">
            <label class="fw-semibold mb-0" for="booking_suggested_slots_enabled" style="cursor: pointer">Próximos horários sugeridos</label>
            <div class="form-check form-switch m-0">
              <input type="hidden" name="booking_suggested_slots_enabled" value="0">
              <input
                class="form-check-input"
                type="checkbox"
                name="booking_suggested_slots_enabled"
                value="1"
                id="booking_suggested_slots_enabled"
                @checked((bool) old('booking_suggested_slots_enabled', $bookingSuggestedSlotsEnabled ?? true))
              >
            </div>
          </div>
          <p class="small text-muted mb-0 mt-2">
            Ligado: mostra primeiro alguns horários sugeridos (manhã e tarde), com opção de ver mais.
            Desligado: apresenta de imediato todos os horários livres, agrupados em manhã e tarde.
          </p>
        </div>

        <div class="row g-3 align-items-end mt-3">
          <div class="col-12 col-md-4 col-lg-3">
            <label for="booking_min_lead_minutes" class="form-label fw-semibold mb-1">Antecedência mínima para marcar</label>
            <div class="input-group">
              <input
                id="booking_min_lead_minutes"
                name="booking_min_lead_minutes"
                type="number"
                min="0"
                max="1440"
                step="5"
                class="form-control @error('booking_min_lead_minutes') is-invalid @enderror"
                value="{{ old('booking_min_lead_minutes', $bookingMinLeadMinutes ?? \App\Models\CrmSetting::bookingMinLeadMinutes()) }}"
                required
              >
              <span class="input-group-text">min</span>
              @error('booking_min_lead_minutes')
                <div class="invalid-feedback d-block">{{ $message }}</div>
              @enderror
            </div>
          </div>
        </div>
        <p class="small text-muted mb-0 mt-2 w-100">
          O booking só mostra horários a partir de agora + este tempo (ex.: 30 min às 10:00 → a partir das 10:30).
        </p>

        <div class="row g-3 align-items-end mt-3">
          <div class="col-12 col-md-4 col-lg-3">
            <label for="booking_slot_hold_minutes" class="form-label fw-semibold mb-1">Reserva temporária do slot</label>
            <div class="input-group">
              <input
                id="booking_slot_hold_minutes"
                name="booking_slot_hold_minutes"
                type="number"
                min="1"
                max="240"
                step="1"
                class="form-control @error('booking_slot_hold_minutes') is-invalid @enderror"
                value="{{ old('booking_slot_hold_minutes', $bookingSlotHoldMinutes) }}"
                required
              >
              <span class="input-group-text">min</span>
              @error('booking_slot_hold_minutes')
                <div class="invalid-feedback d-block">{{ $message }}</div>
              @enderror
            </div>
          </div>
        </div>
        <p class="small text-muted mb-0 mt-2 w-100">
          Este tempo é usado no checkout público da marcação para reservar o horário temporariamente.
        </p>

        <div class="row g-3 align-items-end mt-3">
          <div class="col-12 col-md-4 col-lg-3">
            <label for="booking_cart_ttl_hours" class="form-label fw-semibold mb-1">Memória dos serviços escolhidos</label>
            <div class="input-group">
              <input
                id="booking_cart_ttl_hours"
                name="booking_cart_ttl_hours"
                type="number"
                min="{{ \App\Models\CrmSetting::BOOKING_CART_TTL_HOURS_MIN }}"
                max="{{ \App\Models\CrmSetting::BOOKING_CART_TTL_HOURS_MAX }}"
                step="1"
                class="form-control @error('booking_cart_ttl_hours') is-invalid @enderror"
                value="{{ old('booking_cart_ttl_hours', $bookingCartTtlHours ?? \App\Models\CrmSetting::BOOKING_CART_TTL_HOURS_DEFAULT) }}"
                required
              >
              <span class="input-group-text">horas</span>
              @error('booking_cart_ttl_hours')
                <div class="invalid-feedback d-block">{{ $message }}</div>
              @enderror
            </div>
          </div>
        </div>
        <p class="small text-muted mb-0 mt-2 w-100">
          Se o cliente voltar ao Booking depois deste tempo, os serviços (e o resto da seleção) guardados no browser são limpos automaticamente. Evita marcações com serviços esquecidos de visitas anteriores. Predefinido: 12 horas.
        </p>
      </div>
    </div>

    <div class="card mt-3">
      <div class="card-header">
        <h5 class="card-title mb-0">Regras de Qualquer Staff</h5>
      </div>
      <div class="card-body">
        <p class="text-muted small mb-3">
          Define como o Booking escolhe automaticamente o técnico quando o cliente seleciona “Qualquer staff”.
        </p>

        <div class="mb-2">
          <label class="form-label fw-semibold d-block">Regra de atribuição</label>
          <div id="bookingAnyStaffRuleGroup" class="d-flex flex-column gap-3">
            @foreach(($bookingAnyStaffRules ?? []) as $value => $rule)
              <label class="form-check d-flex align-items-start gap-2 mb-0">
                <input
                  class="form-check-input mt-1 flex-shrink-0"
                  type="radio"
                  name="booking_any_staff_rule"
                  value="{{ $value }}"
                  @checked(old('booking_any_staff_rule', $bookingAnyStaffRule ?? '') === $value)
                >
                <span class="form-check-label">
                  <span class="d-block fw-semibold text-body">{{ $rule['title'] }}</span>
                  <span class="d-block small text-muted mt-1 lh-sm">{{ $rule['description'] }}</span>
                </span>
              </label>
            @endforeach
          </div>
          @error('booking_any_staff_rule')
            <div class="text-danger small mt-1">{{ $message }}</div>
          @enderror
        </div>
      </div>
    </div>

    <div class="card mt-3">
      <div class="card-header">
        <h5 class="card-title mb-0">Cancelamento</h5>
      </div>
      <div class="card-body">
        <p class="text-muted small mb-4">
          Define o aviso mínimo para cancelamento sem perda do pré-pagamento. Fora deste prazo, o pré-pagamento online não é devolvido
          (nem em dinheiro nem em créditos na carteira).
        </p>

        <div class="row g-3 align-items-end">
          <div class="col-12 col-md-4 col-lg-3">
            <label for="booking_cancellation_notice_hours" class="form-label fw-semibold mb-1">Aviso mínimo para cancelamento sem penalização</label>
            <div class="input-group">
              <input
                id="booking_cancellation_notice_hours"
                name="booking_cancellation_notice_hours"
                type="number"
                min="{{ \App\Models\CrmSetting::BOOKING_CANCELLATION_NOTICE_HOURS_MIN }}"
                max="{{ \App\Models\CrmSetting::BOOKING_CANCELLATION_NOTICE_HOURS_MAX }}"
                step="1"
                class="form-control @error('booking_cancellation_notice_hours') is-invalid @enderror"
                value="{{ old('booking_cancellation_notice_hours', $bookingCancellationNoticeHours) }}"
                required
              >
              <span class="input-group-text">h</span>
              @error('booking_cancellation_notice_hours')
                <div class="invalid-feedback d-block">{{ $message }}</div>
              @enderror
            </div>
          </div>
        </div>
        <p class="small text-muted mb-0 mt-2 w-100">
          O cliente pode cancelar sem perder o pré-pagamento se o pedido for feito pelo menos este número de horas antes da marcação
          (fuso horário da loja). Com 0 horas, o prazo é até ao início da marcação.
        </p>

        <div class="mt-4">
          <label for="booking_cancellation_policy_text" class="form-label fw-semibold mb-1">Texto da política de cancelamento</label>
          <textarea
            id="booking_cancellation_policy_text"
            name="booking_cancellation_policy_text"
            rows="3"
            maxlength="{{ \App\Models\CrmSetting::BOOKING_CANCELLATION_POLICY_TEXT_MAX }}"
            class="form-control @error('booking_cancellation_policy_text') is-invalid @enderror"
            placeholder="Ex.: Pode cancelar ou reagendar sem custos até 3 horas antes da hora marcada…"
          >{{ old('booking_cancellation_policy_text', $bookingCancellationPolicyText ?? '') }}</textarea>
          @error('booking_cancellation_policy_text')
            <div class="invalid-feedback d-block">{{ $message }}</div>
          @enderror
          <p class="small text-muted mb-0 mt-2">
            Aparece no Booking, no passo de confirmação, na secção da política de cancelamento. Deixe vazio para não mostrar.
            Máximo {{ \App\Models\CrmSetting::BOOKING_CANCELLATION_POLICY_TEXT_MAX }} caracteres.
          </p>
        </div>
      </div>
    </div>

    <div class="card mt-3">
      <div class="card-header">
        <h5 class="card-title mb-0">Domínio de marcação</h5>
      </div>
      <div class="card-body">
        <label for="booking_domain" class="form-label fw-semibold">Domínio público</label>
        <input
          type="text"
          id="booking_domain"
          name="booking_domain"
          class="form-control @error('booking_domain') is-invalid @enderror"
          value="{{ old('booking_domain', $bookingDomain ?? '') }}"
          placeholder="booking.fadastudio.pt"
          maxlength="255"
          autocomplete="off"
          spellcheck="false"
        >
        @error('booking_domain')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <p class="form-text mb-0">
          Só o domínio, sem https e sem caminho. Exemplo: booking.fadastudio.pt.
          A marcação abre em https://esse-domínio/slug-da-loja e cada técnica em https://esse-domínio/slug-da-loja/slug-da-tecnica.
          Vazio mantém o endereço do CRM, com /booking no caminho.
        </p>
      </div>
    </div>

    @include('definicoes.partials.org-save-actions', [
      'storesWithSpecificSettings' => $storesWithSpecificSettings ?? [],
      'storesWithSpecificSettingsTab' => $storesWithSpecificSettingsTab ?? 'booking',
      'formId' => 'definicoes-booking-form',
    ])
  </form>

  <style>
    .booking-theme-card {
      cursor: pointer;
      transition: border-color 0.15s ease, box-shadow 0.15s ease;
      border: 2px solid transparent;
    }

    .booking-theme-card.is-selected,
    .booking-theme-radio:checked + .booking-theme-card {
      border-color: var(--accent-color, #0d6efd);
      box-shadow: 0 0 0 1px var(--accent-color, #0d6efd);
    }

    .booking-theme-card__preview {
      display: grid;
      gap: 0.45rem;
      min-height: 5.5rem;
      padding: 0.75rem;
    }

    .booking-theme-card__preview-bar {
      display: block;
      height: 0.45rem;
      width: 38%;
      border-radius: 999px;
      background: var(--preview-accent);
      opacity: 0.85;
    }

    .booking-theme-card__preview-chip {
      display: inline-block;
      width: 2.2rem;
      height: 0.65rem;
      border-radius: 999px;
      border: 1px solid #d8d8d8;
      background: #fff;
      margin-right: 0.25rem;
    }

    .booking-theme-card__preview-chip--active {
      background: var(--preview-accent);
      border-color: var(--preview-accent);
    }

    .booking-theme-card__preview-line {
      display: block;
      height: 0.35rem;
      width: 72%;
      border-radius: 999px;
      background: rgba(17, 17, 17, 0.08);
    }

    .booking-theme-card__preview-line--short {
      width: 48%;
    }
  </style>

  <script>
    document.addEventListener('DOMContentLoaded', function () {
      document.querySelectorAll('.booking-theme-radio').forEach(function (radio) {
        radio.addEventListener('change', function () {
          document.querySelectorAll('.booking-theme-card').forEach(function (card) {
            card.classList.remove('is-selected');
          });
          if (radio.checked) {
            radio.closest('label')?.querySelector('.booking-theme-card')?.classList.add('is-selected');
          }
        });
      });
    });
  </script>
@endsection
