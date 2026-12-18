@extends('ajuda.layout', ['pageTitle' => 'Ajuda: '.$modulo['titulo']])

@section('ajuda_content')
@include('ajuda.partials.topo', [
    'voltar' => route('ajuda.index'),
    'caminho' => ['Ajuda' => route('ajuda.index'), $modulo['titulo'] => null],
])

<div style="--ajuda-cor: {{ $modulo['cor'] }}">
    <header class="ajuda-tema">
        <span class="ajuda-icone" aria-hidden="true"><i class="ph-duotone {{ $modulo['icone'] }}"></i></span>
        <h1>{{ $modulo['titulo'] }}</h1>
        <p>{{ $modulo['descricao'] }}</p>
    </header>

    @if ($modulo['grupos'] === [])
        <p class="ajuda-sem-artigos">
            Os artigos deste tema ainda estão a ser escritos.
            <a href="{{ route('ajuda.index') }}">Ver os outros temas</a>
        </p>
    @else
        @php($comMenu = count($modulo['grupos']) > 1)
        <div class="{{ $comMenu ? 'ajuda-colunas ajuda-colunas--menu-esquerda' : '' }}">
            @if ($comMenu)
                <nav class="ajuda-menu" aria-label="Assuntos de {{ $modulo['titulo'] }}" data-ajuda-seccoes>
                    <ul>
                        @foreach ($modulo['grupos'] as $grupo)
                            <li><a href="#{{ $grupo['id'] ?: 'outros' }}"><span>{{ $grupo['titulo'] ?: 'Outros' }}</span></a></li>
                        @endforeach
                    </ul>
                </nav>
            @endif
            <div>
                @foreach ($modulo['grupos'] as $grupo)
                    <section class="ajuda-grupo" id="{{ $grupo['id'] ?: 'outros' }}">
                        @if ($comMenu)
                            <h2>{{ $grupo['titulo'] ?: 'Outros' }}</h2>
                        @endif
                        @include('ajuda.partials.lista-ilustrada', ['artigos' => $grupo['artigos'], 'icone' => $modulo['icone']])
                    </section>
                @endforeach
            </div>
        </div>
    @endif
</div>
@endsection
