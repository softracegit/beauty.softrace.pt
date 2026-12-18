{{-- Tabela por motivo. Espera: $tipo (métrica da lista), $motivos, $cor, $coluna, $vazio, $abre, $num, $canDrill.
     Com grupos (cancelamentos: Booking / Agenda / Sem registo), cada item de $motivos traz os seus `motivos`. --}}
@if (count($motivos) > 0)
    <div class="table-responsive">
        <table class="table dm-table dm-motivos">
            <thead>
                <tr>
                    <th>Motivo</th>
                    <th class="num">{{ $coluna }}</th>
                    <th class="num">%</th>
                    <th class="dm-motivos-bar"><span class="visually-hidden">Peso</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($motivos as $m)
                    @php $grupo = array_key_exists('motivos', $m); @endphp
                    <tr class="{{ $canDrill ? 'dd-clickable-row' : '' }} {{ $grupo ? 'dm-motivo-grupo' : '' }}"
                        {!! $abre($m['total'], $tipo, $coluna.' · '.$m['label'], $grupo ? ['canal' => $m['key']] : ['motivo' => $m['key']]) !!}>
                        <td>{{ $m['label'] }}</td>
                        <td class="num">{{ $num($m['total']) }}</td>
                        <td class="num">{{ number_format($m['pct'], 1, ',', ' ') }}%</td>
                        <td class="dm-motivos-bar"><div class="progress"><div class="progress-bar {{ $cor }}" style="width: {{ $m['pct'] }}%"></div></div></td>
                    </tr>
                    @foreach ($grupo ? $m['motivos'] : [] as $sub)
                        <tr class="{{ $canDrill ? 'dd-clickable-row' : '' }} dm-motivo-sub"
                            {!! $abre($sub['total'], $tipo, $coluna.' · '.$m['label'].' · '.$sub['label'], ['canal' => $m['key'], 'motivo' => $sub['key']]) !!}>
                            <td>{{ $sub['label'] }}</td>
                            <td class="num">{{ $num($sub['total']) }}</td>
                            <td class="num">{{ number_format($sub['pct'], 1, ',', ' ') }}%</td>
                            <td class="dm-motivos-bar"><div class="progress"><div class="progress-bar {{ $cor }} opacity-75" style="width: {{ $sub['pct'] }}%"></div></div></td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>
@else
    <div class="dm-empty">{{ $vazio }}</div>
@endif
