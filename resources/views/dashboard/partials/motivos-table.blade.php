{{-- Tabela por motivo. Espera: $tipo (métrica da lista), $motivos, $cor, $coluna, $vazio, $abre, $num, $canDrill. --}}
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
                    <tr class="{{ $canDrill ? 'dd-clickable-row' : '' }}" {!! $abre($m['total'], $tipo, $coluna.' · '.$m['label'], ['motivo' => $m['key']]) !!}>
                        <td>{{ $m['label'] }}</td>
                        <td class="num">{{ $num($m['total']) }}</td>
                        <td class="num">{{ number_format($m['pct'], 1, ',', ' ') }}%</td>
                        <td class="dm-motivos-bar"><div class="progress"><div class="progress-bar {{ $cor }}" style="width: {{ $m['pct'] }}%"></div></div></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@else
    <div class="dm-empty">{{ $vazio }}</div>
@endif
