{{-- Artigos na página do tema, com ilustração. Sem 'ilustracao' no índice, aparece o ícone do tema. --}}
<ul class="ajuda-ilustrados">
    @foreach ($artigos as $a)
        <li>
            <a href="{{ route('ajuda.artigo', [$a['modulo'], $a['slug']]) }}">
                <span class="ajuda-ilustracao" aria-hidden="true">
                    @if ($a['ilustracao'])
                        @include('ajuda.ilustracoes.'.$a['ilustracao'])
                    @else
                        <i class="ph-duotone {{ $icone }}"></i>
                    @endif
                </span>
                <span>
                    <strong>{{ $a['titulo'] }}</strong>
                    <small>{{ $a['resumo'] }}</small>
                </span>
            </a>
        </li>
    @endforeach
</ul>
