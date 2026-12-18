<ul class="ajuda-lista">
    @foreach ($duvidas as $d)
        <li><a href="{{ $d['url'] }}"><strong>{{ $d['pergunta'] }}</strong></a></li>
    @endforeach
</ul>
