<ul class="ajuda-lista">
    @foreach ($artigos as $a)
        <li>
            <a href="{{ route('ajuda.artigo', [$a['modulo'], $a['slug']]) }}">
                <strong>{{ $a['titulo'] }}</strong>
                <small>{{ $a['resumo'] }}</small>
            </a>
        </li>
    @endforeach
</ul>
