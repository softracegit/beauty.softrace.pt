{{-- Voltar, caminho e pesquisa. $voltar: endereço; $caminho: [texto => endereço|null] --}}
<div class="ajuda-topo">
    <nav class="ajuda-trilho" aria-label="Está em">
        <a class="ajuda-voltar" href="{{ $voltar }}"><i class="ph ph-arrow-left" aria-hidden="true"></i> Voltar</a>
        <ol>
            @foreach ($caminho as $texto => $url)
                <li>
                    @if ($url)
                        <a href="{{ $url }}">{{ $texto }}</a>
                    @else
                        <span aria-current="page">{{ $texto }}</span>
                    @endif
                </li>
            @endforeach
        </ol>
    </nav>
    @include('ajuda.partials.pesquisa')
</div>
