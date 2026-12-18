@extends('definicoes.layout')

@php
  use App\Models\CalendarEvent;
  $tabs = [
    CalendarEvent::STATUS_CANCELADO => ['titulo' => 'Cancelamento', 'icone' => 'ph-calendar-x'],
    CalendarEvent::STATUS_FALTOU => ['titulo' => 'Falta', 'icone' => 'ph-user-minus'],
  ];
@endphp

@section('definicoes_content')
<style>
  .motivos-table th { font-size: .75rem; text-transform: uppercase; letter-spacing: .02em; color: var(--bs-secondary-color); font-weight: 600; }
  .motivos-table .motivo-inativo td > *:not(.text-end) { opacity: .55; }
  .motivos-table .motivo-fixo td { background: var(--bs-tertiary-bg); }
</style>
  @if ($errors->any())
    <div class="alert alert-danger">{{ $errors->first() }}</div>
  @endif

  <div class="card mb-4">
    <div class="card-body">
      <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-1">
        <div class="uedit-section-title mb-0">Motivos de cancelamento e falta</div>
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#motivoModal" data-modo="novo">
          <i class="ph ph-plus me-1" aria-hidden="true"></i>Novo motivo
        </button>
      </div>
      <p class="small text-muted mb-3">
        Aparecem na agenda ao cancelar ou registar uma falta, por esta ordem, em todas as lojas.
        Num cancelamento, «Nunca conta» faz com que não conte como falta e o pré-pagamento volte em créditos, mesmo fora do prazo.
      </p>

      <ul class="nav nav-tabs nav-tabs-bordered" role="tablist">
        @foreach ($tabs as $status => $t)
          <li class="nav-item" role="presentation">
            <button class="nav-link {{ $tab === $status ? 'active' : '' }}" id="motivos-tab-{{ $status }}" data-bs-toggle="tab"
              data-bs-target="#motivos-{{ $status }}" data-status="{{ $status }}" type="button" role="tab"
              aria-controls="motivos-{{ $status }}" aria-selected="{{ $tab === $status ? 'true' : 'false' }}">
              <i class="ph {{ $t['icone'] }} me-1" aria-hidden="true"></i>{{ $t['titulo'] }}
            </button>
          </li>
        @endforeach
      </ul>

      <div class="tab-content pt-2">
        @foreach ($tabs as $status => $t)
          @php $lista = $reasons->get($status, collect())->values(); $cancel = $status === CalendarEvent::STATUS_CANCELADO; @endphp
          <div class="tab-pane fade {{ $tab === $status ? 'show active' : '' }}" id="motivos-{{ $status }}" role="tabpanel" aria-labelledby="motivos-tab-{{ $status }}">
            <div class="table-responsive">
              <table class="table align-middle mb-0 motivos-table">
                <thead>
                  <tr>
                    <th>Motivo</th>
                    @if ($cancel)<th>Conta como falta?</th>@endif
                    <th class="text-end"><span class="visually-hidden">Ações</span></th>
                  </tr>
                </thead>
                <tbody>
                  @foreach ($lista as $r)
                    <tr class="{{ $r->is_active ? '' : 'motivo-inativo' }}">
                      <td>
                        <span class="fw-semibold">{{ $r->name }}</span>
                        @if ($r->is_correction)<span class="badge bg-info-light text-info ms-1">Correção da agenda</span>@endif
                        @unless ($r->is_active)<span class="badge bg-secondary-light text-secondary ms-1">Inativo</span>@endunless
                        @if ($r->calendar_events_count > 0)
                          <div class="small text-muted">Usado em {{ number_format($r->calendar_events_count, 0, ',', ' ') }} {{ $r->calendar_events_count === 1 ? 'marcação' : 'marcações' }}</div>
                        @endif
                      </td>
                      @if ($cancel)
                        <td>
                          @if ($r->waivesIncident())
                            <span class="text-success"><i class="ph ph-check-circle me-1" aria-hidden="true"></i>Nunca conta</span>
                          @else
                            <span class="text-muted">Segue o prazo</span>
                          @endif
                        </td>
                      @endif
                      <td class="text-end text-nowrap">
                        <form method="post" action="{{ route('definicoes.motivos.move', $r) }}" class="d-inline">
                          @csrf
                          <button type="submit" name="direcao" value="cima" class="btn btn-sm btn-light" title="Subir" aria-label="Subir {{ $r->name }}" @disabled($loop->first)><i class="ph ph-arrow-up"></i></button>
                          <button type="submit" name="direcao" value="baixo" class="btn btn-sm btn-light" title="Descer" aria-label="Descer {{ $r->name }}" @disabled($loop->last)><i class="ph ph-arrow-down"></i></button>
                        </form>
                        <button type="button" class="btn btn-sm btn-light" title="Editar" aria-label="Editar {{ $r->name }}"
                          data-bs-toggle="modal" data-bs-target="#motivoModal" data-modo="editar"
                          data-action="{{ route('definicoes.motivos.update', $r) }}" data-status="{{ $r->status }}"
                          data-name="{{ $r->name }}" data-conta="{{ $r->never_counts_as_incident ? 'nunca' : 'prazo' }}"
                          data-correcao="{{ $r->is_correction ? '1' : '0' }}" data-ativo="{{ $r->is_active ? '1' : '0' }}">
                          <i class="ph ph-pencil-simple"></i>
                        </button>
                        <form method="post" action="{{ route('definicoes.motivos.destroy', $r) }}" class="d-inline"
                          onsubmit="return confirm('{{ $r->calendar_events_count > 0 ? 'Este motivo já foi usado: fica desativado. Continuar?' : 'Eliminar este motivo?' }}');">
                          @csrf
                          @method('DELETE')
                          <button type="submit" class="btn btn-sm btn-light text-danger" title="{{ $r->calendar_events_count > 0 ? 'Desativar' : 'Eliminar' }}" aria-label="Eliminar {{ $r->name }}" @disabled(! $r->is_active && $r->calendar_events_count > 0)><i class="ph ph-trash"></i></button>
                        </form>
                      </td>
                    </tr>
                  @endforeach
                  <tr class="motivo-fixo">
                    <td>
                      <span class="fw-semibold">Outra razão</span>
                      <div class="small text-muted">Fixa, sempre no fim: pede que se escreva a razão.</div>
                    </td>
                    @if ($cancel)<td><span class="text-muted">Segue o prazo</span></td>@endif
                    <td></td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        @endforeach
      </div>
    </div>
  </div>

  {{-- Novo / editar motivo --}}
  <div class="modal fade" id="motivoModal" tabindex="-1" aria-labelledby="motivoModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <form method="post" action="{{ route('definicoes.motivos.store') }}" class="modal-content" id="motivoForm" data-store="{{ route('definicoes.motivos.store') }}">
        @csrf
        <input type="hidden" name="_method" value="POST" id="motivoMethod">
        <input type="hidden" name="status" value="{{ $tab }}" id="motivoStatus">
        <div class="modal-header">
          <h5 class="modal-title" id="motivoModalLabel">Novo motivo</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="form-label fw-semibold" for="motivoNome">Nome</label>
            <input type="text" class="form-control" id="motivoNome" name="name" maxlength="120" required>
            <div class="form-text" id="motivoTipoTexto"></div>
          </div>
          <div id="motivoRegras">
            <div class="mb-3">
              <span class="form-label fw-semibold d-block">Conta como falta?</span>
              <div class="form-check">
                <input class="form-check-input" type="radio" name="conta_falta" id="motivoContaPrazo" value="prazo" checked>
                <label class="form-check-label" for="motivoContaPrazo">Segue o prazo</label>
                <div class="form-text mt-0">Conta como falta se a cliente cancelar fora do prazo, como hoje.</div>
              </div>
              <div class="form-check mt-2">
                <input class="form-check-input" type="radio" name="conta_falta" id="motivoContaNunca" value="nunca">
                <label class="form-check-label" for="motivoContaNunca">Nunca conta</label>
                <div class="form-text mt-0">Não conta como falta e o pré-pagamento volta em créditos, seja quem for que cancele.</div>
              </div>
            </div>
            <div class="form-check form-switch mb-3">
              <input type="hidden" name="is_correction" value="0">
              <input class="form-check-input" type="checkbox" role="switch" name="is_correction" value="1" id="motivoCorrecao">
              <label class="form-check-label fw-semibold" for="motivoCorrecao">Correção da agenda</label>
              <div class="form-text mt-0">Para enganos, testes e duplicados: fica à parte nos números do dashboard, não pergunta quem cancelou e nunca conta como falta.</div>
            </div>
          </div>
          <div class="form-check form-switch d-none" id="motivoAtivoWrap">
            <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="motivoAtivo" checked>
            <label class="form-check-label fw-semibold" for="motivoAtivo">Ativo</label>
            <div class="form-text mt-0">Um motivo inativo deixa de aparecer na agenda; as marcações antigas mantêm-no.</div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button>
          <button type="submit" class="btn btn-primary" id="motivoSubmit">Criar</button>
        </div>
      </form>
    </div>
  </div>
@endsection


@push('scripts')
<script>
(function () {
  var modal = document.getElementById('motivoModal');
  var form = document.getElementById('motivoForm');
  if (!modal || !form) return;
  var $ = function (id) { return document.getElementById(id); };
  var activeTab = function () {
    var t = document.querySelector('.nav-tabs .nav-link.active[data-status]');
    return t ? t.getAttribute('data-status') : 'cancelado';
  };
  function syncCorrecao() {
    var on = $('motivoCorrecao').checked;
    if (on) $('motivoContaNunca').checked = true;
    $('motivoContaPrazo').disabled = on;
  }
  $('motivoCorrecao').addEventListener('change', syncCorrecao);
  modal.addEventListener('show.bs.modal', function (event) {
    var btn = event.relatedTarget;
    var editar = btn && btn.getAttribute('data-modo') === 'editar';
    var status = editar ? btn.getAttribute('data-status') : activeTab();
    var cancel = status === 'cancelado';
    form.action = editar ? btn.getAttribute('data-action') : form.getAttribute('data-store');
    $('motivoMethod').value = editar ? 'PUT' : 'POST';
    $('motivoStatus').value = status;
    $('motivoModalLabel').textContent = editar ? 'Editar motivo' : 'Novo motivo';
    $('motivoSubmit').textContent = editar ? 'Guardar' : 'Criar';
    $('motivoTipoTexto').textContent = cancel ? 'Motivo de cancelamento.' : 'Motivo de falta: uma falta conta sempre como falta.';
    $('motivoNome').value = editar ? (btn.getAttribute('data-name') || '') : '';
    $('motivoRegras').classList.toggle('d-none', !cancel);
    $('motivoCorrecao').checked = editar && btn.getAttribute('data-correcao') === '1';
    (editar && btn.getAttribute('data-conta') === 'nunca' ? $('motivoContaNunca') : $('motivoContaPrazo')).checked = true;
    syncCorrecao();
    $('motivoAtivoWrap').classList.toggle('d-none', !editar);
    $('motivoAtivo').checked = !editar || btn.getAttribute('data-ativo') === '1';
  });
  modal.addEventListener('shown.bs.modal', function () { $('motivoNome').focus(); });
})();
</script>
@endpush
