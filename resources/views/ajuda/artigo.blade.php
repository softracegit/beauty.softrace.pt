@extends('ajuda.layout', ['pageTitle' => $artigo['titulo']])

@section('ajuda_content')
@include('ajuda.partials.topo', [
    'voltar' => route('ajuda.modulo', $artigo['modulo']),
    'caminho' => ['Ajuda' => route('ajuda.index'), $modulo['titulo'] => route('ajuda.modulo', $artigo['modulo']), $artigo['titulo'] => null],
])

<div>
    <div class="ajuda-colunas">
        @include('ajuda.partials.artigo')
        @include('ajuda.partials.menu-artigos', ['atual' => $artigo['chave']])
    </div>
</div>
@endsection
