@extends('definicoes.layout')

@section('definicoes_content')
  <div class="card mb-3">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
      <h5 class="card-title mb-0">Textos legais</h5>
      <ul class="nav nav-pills gap-1" role="tablist">
        @foreach($typeLabels as $key => $label)
          <li class="nav-item">
            <a class="nav-link py-1 px-3 {{ $type === $key ? 'active' : '' }}" href="{{ route('definicoes.textos-legais', ['tipo' => $key]) }}">{{ $label }}</a>
          </li>
        @endforeach
      </ul>
    </div>
    <div class="card-body">
      <p class="text-muted small mb-3">
        Textos da organização, iguais para todas as lojas. O booking mostra a versão publicada e cada marcação online
        guarda a versão dos Termos e da Política de Privacidade que a cliente aceitou. Publicar cria uma versão nova;
        as anteriores ficam guardadas.
      </p>

      <div class="d-flex flex-wrap align-items-center gap-2 mb-3 small">
        @if($current)
          <span class="badge text-bg-success fw-normal">Em vigor: {{ $current->versionLabel() }}</span>
        @else
          <span class="badge text-bg-warning fw-normal">Ainda não publicado: o booking mostra o texto genérico da plataforma</span>
        @endif
        @if($draft)
          <span class="badge text-bg-light fw-normal">Rascunho guardado {{ $draft->updated_at?->locale('pt')->diffForHumans() }}</span>
        @endif
        <a href="{{ $publicUrl }}" target="_blank" rel="noopener" class="ms-auto">
          <i class="ph ph-arrow-square-out me-1"></i>Ver página pública
        </a>
      </div>

      <form method="post" action="{{ route('definicoes.textos-legais.update') }}" id="legalDocumentForm">
        @csrf
        <input type="hidden" name="type" value="{{ $type }}">
        <input type="hidden" name="action" value="draft" id="legalDocumentAction">

        <label for="legalDocumentContent" class="form-label fw-semibold">{{ $typeLabels[$type] }}</label>
        <textarea name="content" id="legalDocumentContent" rows="24"
          class="form-control font-monospace small @error('content') is-invalid @enderror"
          placeholder="# {{ $typeLabels[$type] }}&#10;&#10;## 1. Quem somos&#10;&#10;Texto do parágrafo…">{{ $content }}</textarea>
        @error('content')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">
          Formatação simples: <code># Título</code>, <code>## Secção</code>, <code>**negrito**</code>,
          <code>- item de lista</code>, <code>[texto](https://…)</code>. Não é aceite HTML.
        </div>

        <div class="d-flex flex-wrap gap-2 mt-3">
          <button type="button" class="btn btn-light" id="legalDocumentPreviewBtn">
            <i class="ph ph-eye me-1"></i>Pré-visualizar
          </button>
          <button type="submit" class="btn btn-outline-secondary" data-legal-action="draft">
            Guardar rascunho
          </button>
          <button type="button" class="btn btn-primary ms-auto" data-bs-toggle="modal" data-bs-target="#legalPublishModal">
            <i class="ph ph-check me-1"></i>Publicar versão {{ ($versions->first()?->version ?? 0) + 1 }}
          </button>
        </div>
      </form>
    </div>
  </div>

  <div class="card mb-3">
    <div class="card-header">
      <h5 class="card-title mb-0">Versões publicadas</h5>
    </div>
    <div class="card-body p-0">
      @if($versions->isEmpty())
        <p class="text-muted small p-3 mb-0">Ainda não há versões publicadas.</p>
      @else
        <div class="table-responsive">
          <table class="table table-sm mb-0 align-middle">
            <thead>
              <tr>
                <th class="ps-3">Versão</th>
                <th>Publicada</th>
                <th>Por</th>
                <th class="text-end pe-3"></th>
              </tr>
            </thead>
            <tbody>
              @foreach($versions as $v)
                <tr>
                  <td class="ps-3">Versão {{ $v->version }} @if($current && $current->id === $v->id)<span class="text-success small ms-1">em vigor</span>@endif</td>
                  <td>{{ $v->published_at?->timezone(config('booking.business_timezone', 'Europe/Lisbon'))->format('d/m/Y H:i') }}</td>
                  <td>{{ $v->createdBy?->name ?? '—' }}</td>
                  <td class="text-end pe-3"><a href="{{ route('definicoes.textos-legais.versao', $v) }}">Ver</a></td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </div>
  </div>

  <div class="modal fade" id="legalPreviewModal" tabindex="-1" aria-labelledby="legalPreviewModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="legalPreviewModalLabel">Pré-visualização</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
        </div>
        <div class="modal-body legal-preview" id="legalPreviewBody"></div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="legalPublishModal" tabindex="-1" aria-labelledby="legalPublishModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="legalPublishModalLabel">Publicar {{ $typeLabels[$type] }}</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
        </div>
        <div class="modal-body">
          <p class="mb-0">O booking passa a mostrar este texto já, e as marcações online feitas a partir de agora registam esta versão. A versão anterior fica guardada.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button>
          <button type="button" class="btn btn-primary" id="legalPublishConfirmBtn">Publicar</button>
        </div>
      </div>
    </div>
  </div>

  <style>
    .legal-preview h1 { font-size: 1.35rem; font-weight: 700; }
    .legal-preview h2 { font-size: 1.05rem; font-weight: 600; margin-top: 1.5rem; }
    .legal-preview h3 { font-size: 0.975rem; font-weight: 600; margin-top: 1.1rem; }
    .legal-preview table { width: 100%; font-size: 0.875rem; border-collapse: collapse; margin: 1rem 0; }
    .legal-preview th, .legal-preview td { border: 1px solid var(--border-color, #dee2e6); padding: 0.35rem 0.55rem; }
  </style>

  <script>
    (function () {
      var form = document.getElementById('legalDocumentForm');
      var actionInput = document.getElementById('legalDocumentAction');
      var textarea = document.getElementById('legalDocumentContent');
      if (!form || !actionInput || !textarea) return;

      document.getElementById('legalPublishConfirmBtn')?.addEventListener('click', function () {
        actionInput.value = 'publish';
        form.submit();
      });
      form.querySelector('[data-legal-action="draft"]')?.addEventListener('click', function () {
        actionInput.value = 'draft';
      });

      document.getElementById('legalDocumentPreviewBtn')?.addEventListener('click', function () {
        var body = document.getElementById('legalPreviewBody');
        body.innerHTML = '<p class="text-muted small mb-0">A preparar…</p>';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('legalPreviewModal')).show();
        fetch(@json(route('definicoes.textos-legais.preview')), {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
          },
          body: JSON.stringify({ content: textarea.value }),
        })
          .then(function (r) { return r.json(); })
          .then(function (d) { body.innerHTML = d && d.html ? d.html : '<p class="text-muted mb-0">Sem conteúdo.</p>'; })
          .catch(function () { body.innerHTML = '<p class="text-danger mb-0">Não foi possível pré-visualizar.</p>'; });
      });
    })();
  </script>
@endsection
