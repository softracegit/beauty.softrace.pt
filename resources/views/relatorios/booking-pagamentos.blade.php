@extends('partials.layouts.main')

@section('title', ($pageTitle ?? 'Relatórios — Pagamentos Stripe').' — '.config('app.name'))

@section('css')
  @include('relatorios._styles')
  @include('relatorios.partials.vendas-table-styles', ['showClienteColumn' => true])
  <style>
    .bp-table { font-size: 0.8125rem; }
    .bp-table th { font-size: 0.75rem; white-space: nowrap; }
    .bp-table tbody tr[data-bp-detail-url] { cursor: pointer; }
    /* Cartões clicáveis como nos dashboards: sem mexer, só a borda em destaque. */
    a.dash-kpi.dash-kpi--link.bp-kpi-card:hover,
    a.dash-kpi.dash-kpi--link.bp-kpi-card:focus-visible { border-color: var(--accent-color); box-shadow: 0 2px 10px rgba(0, 0, 0, .06); outline: none; }
    .bp-offcanvas { --bs-offcanvas-width: 480px; border-radius: 20px 0 0 20px; overflow: hidden; }
    .bp-offcanvas:focus, .bp-offcanvas:focus-visible { outline: none; box-shadow: none; }
    @media (max-width: 575.98px) { .bp-offcanvas { --bs-offcanvas-width: 100%; border-radius: 0; } }
    .bp-offcanvas .offcanvas-header { padding: 1rem 1.5rem; gap: .75rem; }
    .bp-offcanvas .offcanvas-header .btn-close { margin: 0; order: -1; }
    .bp-offcanvas .offcanvas-body { padding: 1.25rem 1.5rem 1.75rem; }
    .bpd { font-size: .875rem; }
    .bpd-head { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; }
    .bpd-amount { font-size: 1.5rem; font-weight: 700; color: var(--heading-color); line-height: 1.2; }
    .bpd-muted { color: var(--muted-color, #6b7280); font-size: .8125rem; }
    .bpd-note { margin-top: .6rem; padding: .55rem .75rem; border-radius: .5rem; background: var(--background-color, #f6f7f9); font-size: .8125rem; }
    .bpd-h { font-size: .75rem; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; color: var(--muted-color, #6b7280); margin: 1.4rem 0 .5rem; }
    .bpd-row { display: flex; justify-content: space-between; gap: 1rem; padding: .3rem 0; border-bottom: 1px solid var(--border-color, rgba(0,0,0,.06)); }
    .bpd-row > span:first-child { color: var(--muted-color, #6b7280); flex-shrink: 0; }
    .bpd-attempts { list-style: none; margin: 0; padding: 0; }
    .bpd-attempts li { display: flex; flex-wrap: wrap; gap: .25rem .75rem; padding: .35rem 0; border-bottom: 1px solid var(--border-color, rgba(0,0,0,.06)); }
    .bpd-attempts li > div { flex-basis: 100%; }
    .bp-badge { display: inline-flex; align-items: center; gap: .25rem; padding: 1px 8px; border-radius: 999px; font-size: .75rem; font-weight: 600; }
    .bp-badge--pago { background: #dcfce7; color: #15803d; }
    .bp-badge--falhado { background: #fee2e2; color: #b91c1c; }
    .bp-badge--incompleto { background: #eef0f4; color: #4b5563; }
    .bp-badge--atencao { background: #fef3c7; color: #b45309; }
    .bp-sub { font-size: .75rem; color: var(--muted-color, #6b7280); }
    .bp-pi { font-family: var(--bs-font-monospace); font-size: .75rem; }
  </style>
@endsection

@section('content')
  @php
    $eur = fn ($v) => number_format((float) $v, 2, ',', ' ').' €';
    $t = $totals;
  @endphp
  <div class="dash-welcome mb-4">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 w-100">
      <div class="dash-welcome-content mb-0 flex-grow-1 min-w-0">
        <h2 class="dash-welcome-title mb-0">Pagamentos Stripe</h2>
      </div>
      <div class="relatorio-header-actions">
        @include('relatorios.partials.store-context')
        <a href="{{ route('relatorios.booking-pagamentos.export', request()->query()) }}" class="btn btn-outline-primary btn-sm">
          <i class="ph ph-download-simple me-1"></i> Exportar
        </a>
      </div>
    </div>
  </div>

  @if (session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
      {{ session('success') }}
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
    </div>
  @endif
  @if (($attentionCount ?? 0) > 0)
    <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2" role="alert">
      <span>
        <i class="ph ph-warning-circle me-1" aria-hidden="true"></i>
        {{ $attentionCount === 1 ? '1 pagamento recebido não tem marcação criada' : $attentionCount.' pagamentos recebidos não têm marcação criada' }}: o sistema tentou 5 vezes e desistiu. Crie a marcação na Agenda (ou devolva o valor) e marque como resolvido.
      </span>
      <a class="btn btn-sm btn-warning" href="{{ route('relatorios.booking-pagamentos', array_merge(request()->query(), ['bp_estado' => 'atencao', 'bp_desde' => '2020-01-01', 'bp_ate' => now()->toDateString()])) }}">Ver</a>
    </div>
  @endif

  <form method="GET" action="{{ route('relatorios.booking-pagamentos') }}" class="uview-cliente-tab-filters relatorio-tab-filters mb-3">
    @include('relatorios.partials.store-context-hidden')
    <div class="uview-filter-field uview-filter-date">
      <label class="form-label small text-muted mb-0">Desde</label>
      <input type="text" name="bp_desde" class="form-control form-control-sm" value="{{ $filters['desde'] }}">
    </div>
    <div class="uview-filter-field uview-filter-date">
      <label class="form-label small text-muted mb-0">Até</label>
      <input type="text" name="bp_ate" class="form-control form-control-sm" value="{{ $filters['ate'] }}">
    </div>
    <div class="uview-filter-field uview-filter-select">
      <label class="form-label small text-muted mb-0">Estado</label>
      <select name="bp_estado" class="form-select form-select-sm">
        <option value="todos" {{ $filters['estado'] === null ? 'selected' : '' }}>Todos</option>
        @foreach($estados as $key => $label)
          <option value="{{ $key }}" {{ $filters['estado'] === $key ? 'selected' : '' }}>{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="uview-filter-field uview-filter-select">
      <label class="form-label small text-muted mb-0">Tipo</label>
      <select name="bp_tipo" class="form-select form-select-sm">
        <option value="">Todos</option>
        @foreach($tipos as $key => $label)
          <option value="{{ $key }}" {{ $filters['tipo'] === $key ? 'selected' : '' }}>{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="uview-filter-field uview-filter-select">
      <label class="form-label small text-muted mb-0">Origem</label>
      <select name="bp_origem" class="form-select form-select-sm">
        <option value="">Todas</option>
        @foreach($origens as $key => $label)
          <option value="{{ $key }}" {{ ($filters['origem'] ?? null) === $key ? 'selected' : '' }}>{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="uview-filter-field">
      <label class="form-label small text-muted mb-0">Cliente ou ID Stripe</label>
      <input type="text" name="bp_pesquisa" class="form-control form-control-sm" value="{{ $filters['pesquisa'] ?? '' }}" placeholder="Nome, telemóvel, email ou pi_…" autocomplete="off">
    </div>
    <div class="uview-filter-submit">
      <button type="submit" class="btn btn-primary">
        <i class="ph ph-magnifying-glass"></i>
      </button>
    </div>
  </form>

  <div class="dash-kpi-strip mb-4">
    <a class="dash-kpi dash-kpi--link bp-kpi-card" href="{{ route('relatorios.booking-pagamentos', array_merge(request()->except(['page', 'bp_estado', 'bp_tipo']), ['bp_estado' => 'pago'])) }}" title="Ver todos os pagamentos pagos">
      <div class="dash-kpi-icon success"><i class="ph-duotone ph-currency-eur"></i></div>
      <div class="dash-kpi-body">
        <div class="dash-kpi-value">{{ $eur($t['recebido']) }}</div>
        <div class="dash-kpi-label">Recebido no Stripe · {{ $t['pagos'] }} {{ $t['pagos'] === 1 ? 'pagamento' : 'pagamentos' }}@if($t['carteira'] > 0) · + {{ $eur($t['carteira']) }} em créditos @endif</div>
      </div>
    </a>
    <a class="dash-kpi dash-kpi--link bp-kpi-card" href="{{ route('relatorios.booking-pagamentos', array_merge(request()->except(['page', 'bp_estado', 'bp_tipo']), ['bp_estado' => 'pago', 'bp_tipo' => 'pre'])) }}" title="Ver só os pré-pagamentos">
      <div class="dash-kpi-icon primary"><i class="ph-duotone ph-hand-coins"></i></div>
      <div class="dash-kpi-body">
        <div class="dash-kpi-value">{{ $eur($t['pre_valor']) }}</div>
        <div class="dash-kpi-label">Pré-pagamentos · {{ $t['pre_n'] }}</div>
      </div>
    </a>
    <a class="dash-kpi dash-kpi--link bp-kpi-card" href="{{ route('relatorios.booking-pagamentos', array_merge(request()->except(['page', 'bp_estado', 'bp_tipo']), ['bp_estado' => 'pago', 'bp_tipo' => 'total'])) }}" title="Ver só os pagamentos totais">
      <div class="dash-kpi-icon info"><i class="ph-duotone ph-check-circle"></i></div>
      <div class="dash-kpi-body">
        <div class="dash-kpi-value">{{ $eur($t['total_valor']) }}</div>
        <div class="dash-kpi-label">Pagamentos totais · {{ $t['total_n'] }}</div>
      </div>
    </a>
    @if($t['caixa_n'] > 0)
      <a class="dash-kpi dash-kpi--link bp-kpi-card" href="{{ route('relatorios.booking-pagamentos', array_merge(request()->except(['page', 'bp_estado', 'bp_tipo']), ['bp_estado' => 'pago', 'bp_tipo' => 'caixa'])) }}" title="Ver só os pagamentos MB WAY na caixa da Agenda">
        <div class="dash-kpi-icon warning"><i class="ph-duotone ph-cash-register"></i></div>
        <div class="dash-kpi-body">
          <div class="dash-kpi-value">{{ $eur($t['caixa_valor']) }}</div>
          <div class="dash-kpi-label">Na caixa da Agenda · {{ $t['caixa_n'] }}</div>
        </div>
      </a>
    @endif
    <div class="dash-kpi">
      <div class="dash-kpi-icon danger"><i class="ph-duotone ph-receipt"></i></div>
      <div class="dash-kpi-body">
        <div class="dash-kpi-value">{{ $eur($t['comissao']) }}</div>
        <div class="dash-kpi-label">Comissões Stripe · líquido {{ $eur($t['liquido']) }}@if($t['comissao_por_obter'] > 0) · {{ $t['comissao_por_obter'] }} por obter @endif</div>
      </div>
    </div>
  </div>

  @if($rows->isNotEmpty())
    @php
      $fmtDia = fn ($d) => \App\Support\DateTimeDisplay::formatInstant($d, $displayStoreId, 'Y-m-d H:i');
      $dia = fn ($d) => \Carbon\Carbon::parse($fmtDia($d))->locale('pt')->translatedFormat('j M Y');
      $hora = fn ($d) => \Carbon\Carbon::parse($fmtDia($d))->format('H:i');
      $estadoBadge = [
        'pago' => 'bg-success-subtle text-success',
        'falhado' => 'bg-danger-subtle text-danger',
        'incompleto' => 'bg-secondary-subtle text-secondary',
        'atencao' => 'bg-warning-subtle text-warning',
      ];
    @endphp
    <div class="table-responsive">
      <table class="table table-sm table-hover table-striped vendas-report-table bp-table">
        <thead>
          <tr>
            <th>Data</th>
            <th>Origem</th>
            <th>Cliente</th>
            <th>Marcação</th>
            <th>Tipo</th>
            <th class="text-end">Valor</th>
            <th class="text-end">Comissão</th>
            <th>Método</th>
            <th>Estado</th>
            <th>Fatura</th>
            <th>Stripe</th>
          </tr>
        </thead>
        <tbody>
          @foreach($rows as $r)
            <tr data-bp-detail-url="{{ $r->detail_url.(request()->filled('loja') ? '?'.http_build_query(request()->only(['loja'])) : '') }}" title="Ver detalhe">
              <td class="vendas-two-line text-nowrap">
                <div>{{ $dia($r->created_at) }}</div>
                <small>{{ $hora($r->created_at) }}</small>
              </td>
              <td class="vendas-two-line text-nowrap">
                <div>{{ $r->origem_label }}</div>
                @if($r->staff)<small>{{ $r->staff }}</small>@endif
              </td>
              <td class="vendas-two-line">
                @if($r->client)
                  <div><a href="{{ route('clientes.show', $r->client) }}" class="text-decoration-none">{{ $r->client->name }}</a></div>
                  <small>{{ $r->client->phone ? (\App\Support\PhoneDisplay::formatInternational($r->client->phone) ?? $r->client->phone) : '-' }}</small>
                @else
                  —
                @endif
              </td>
              <td class="vendas-two-line">
                @if($r->event?->start_at)
                  <div class="text-nowrap">{{ $dia($r->event->start_at) }} · {{ $hora($r->event->start_at) }}</div>
                  <small @if(strlen($r->servicos) > 40) title="{{ $r->servicos }}" @endif>{{ $r->servicos !== '' ? \Illuminate\Support\Str::limit($r->servicos, 40) : '—' }}</small>
                @else
                  <span class="text-muted">—</span>
                @endif
              </td>
              <td class="vendas-two-line text-nowrap">
                <div>{{ $tipos[$r->tipo] ?? $r->tipo }}</div>
                @if($r->percent)
                  <small>{{ $r->percent }}% do total</small>
                @endif
              </td>
              <td class="vendas-two-line text-end text-nowrap">
                <div class="fw-semibold">{{ $eur($r->valor) }}</div>
                <small>de {{ $eur($r->total) }}@if($r->carteira > 0) · {{ $eur($r->carteira) }} créditos @endif</small>
              </td>
              <td class="vendas-two-line text-end text-nowrap">
                @if($r->comissao !== null)
                  <div>− {{ $eur($r->comissao) }}</div>
                  @if($r->liquido !== null)<small>líquido {{ $eur($r->liquido) }}</small>@endif
                @elseif($r->comissao_pendente)
                  <small title="O valor é obtido no Stripe uns minutos depois do pagamento">por obter</small>
                @elseif($r->comissao_falhou)
                  <small title="Não foi possível obter o valor no Stripe ao fim de várias tentativas: veja no Stripe">não obtida</small>
                @else
                  -
                @endif
              </td>
              <td class="text-nowrap">{{ $r->metodo }}</td>
              <td class="vendas-two-line">
                <span class="badge {{ $estadoBadge[$r->estado] ?? 'bg-secondary-subtle text-secondary' }}">{{ $r->estado_label }}</span>
                @if($r->estado_nota)
                  <small class="d-block mt-1">{{ $r->estado_nota }}</small>
                @endif
                @if($r->estado === 'atencao')
                  <form method="POST" action="{{ route('relatorios.booking-pagamentos.resolver', ['booking' => $r->booking->id]) }}" class="mt-1"
                    onsubmit="return confirm('Marcar como resolvido? Confirme que criou a marcação na Agenda ou devolveu o valor à cliente.');">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-secondary py-0">Marcar como resolvido</button>
                  </form>
                @endif
              </td>
              <td class="text-nowrap">{{ $r->fatura ?? '-' }}</td>
              <td class="text-nowrap">
                @if($r->stripe_url)
                  <a href="{{ $r->stripe_url }}" target="_blank" rel="noopener noreferrer" class="bp-pi" title="Abrir no Stripe · {{ $r->payment_intent }}">{{ \Illuminate\Support\Str::limit($r->payment_intent, 12, '…') }} <i class="ph ph-arrow-square-out" aria-hidden="true"></i></a>
                @else
                  -
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
    @include('relatorios.partials.pagination', ['paginator' => $paginator])
  @else
    <div class="alert alert-light border mb-0" role="status">
      <i class="ph ph-credit-card me-1"></i>
      Nenhum pagamento encontrado com os filtros seleccionados.
    </div>
  @endif

  <div class="offcanvas offcanvas-end bp-offcanvas" tabindex="-1" id="bpDetalhe" aria-labelledby="bpDetalheTitle">
    <div class="offcanvas-header border-bottom">
      <h5 class="offcanvas-title mb-0 fw-semibold" id="bpDetalheTitle">Pagamento</h5>
      <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Fechar"></button>
    </div>
    <div class="offcanvas-body" data-bp-detail-body></div>
  </div>
  @include('clientes.partials.faltas-historico-modal')
@endsection

@section('js')
<script>
document.addEventListener('DOMContentLoaded', function () {
  var el = document.getElementById('bpDetalhe');
  if (!el || !window.bootstrap) return;
  var body = el.querySelector('[data-bp-detail-body]');
  var panel = bootstrap.Offcanvas.getOrCreateInstance(el);
  var seq = 0;
  document.addEventListener('click', function (ev) {
    var tr = ev.target.closest('tr[data-bp-detail-url]');
    // Links, botões e formulários da linha mantêm o seu comportamento.
    if (!tr || ev.target.closest('a, button, form, input, select, label')) return;
    var mySeq = ++seq;
    body.innerHTML = '<div class="text-muted small">A carregar…</div>';
    panel.show();
    fetch(tr.getAttribute('data-bp-detail-url'), { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' }, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.text(); })
      .then(function (html) { if (mySeq === seq) body.innerHTML = html; })
      .catch(function () { if (mySeq === seq) body.innerHTML = '<div class="alert alert-danger small mb-0">Não foi possível carregar o pagamento. Tente novamente.</div>'; });
  });
});
</script>
@endsection

