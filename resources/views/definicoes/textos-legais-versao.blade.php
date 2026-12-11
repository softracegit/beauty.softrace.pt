@extends('definicoes.layout')

@section('definicoes_content')
  <div class="card mb-3">
    <div class="card-header d-flex align-items-center justify-content-between gap-2">
      <h5 class="card-title mb-0">{{ $document->typeLabel() }} · {{ $document->versionLabel() }}</h5>
      <a href="{{ route('definicoes.textos-legais', ['tipo' => $document->type]) }}" class="small">
        <i class="ph ph-arrow-left me-1"></i>Voltar
      </a>
    </div>
    <div class="card-body legal-preview">
      {!! $document->html() !!}
    </div>
  </div>
  <style>
    .legal-preview h1 { font-size: 1.35rem; font-weight: 700; }
    .legal-preview h2 { font-size: 1.05rem; font-weight: 600; margin-top: 1.5rem; }
    .legal-preview h3 { font-size: 0.975rem; font-weight: 600; margin-top: 1.1rem; }
    .legal-preview table { width: 100%; font-size: 0.875rem; border-collapse: collapse; margin: 1rem 0; }
    .legal-preview th, .legal-preview td { border: 1px solid var(--border-color, #dee2e6); padding: 0.35rem 0.55rem; }
  </style>
@endsection
