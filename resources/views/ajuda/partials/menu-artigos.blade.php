{{-- Artigos do tema, ao lado do conteúdo. $atual: chave do artigo aberto --}}
<nav class="ajuda-menu" aria-label="Artigos de {{ $modulo['titulo'] }}">
    <h2>{{ $modulo['titulo'] }}</h2>
    @foreach ($modulo['grupos'] as $grupo)
        @if ($grupo['titulo'] !== '' && count($modulo['grupos']) > 1)
            <h3>{{ $grupo['titulo'] }}</h3>
        @endif
        <ul>
            @foreach ($grupo['artigos'] as $a)
                <li>
                    <a href="{{ route('ajuda.artigo', [$a['modulo'], $a['slug']]) }}" @if($a['chave'] === $atual) aria-current="page" @endif>
                        <i class="ph ph-file-text" aria-hidden="true"></i>
                        <span>{{ $a['titulo'] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endforeach
</nav>
