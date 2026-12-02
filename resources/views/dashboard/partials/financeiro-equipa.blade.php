{{-- Equipa do Financeiro (carregada à parte): receita, comissão e margem por técnica. --}}
@php
    $eur = fn ($v, int $dec = 0) => number_format((float) $v, $dec, ',', ' ').' €';
    $num = fn ($n) => number_format((float) $n, 0, ',', ' ');
@endphp
@php
    $teamRow = function (array $t) use ($eur, $num) {
        return '<tr>'
            .'<td>'.e($t['nome']).'</td>'
            .'<td class="num">'.$num($t['num_faturas']).'</td>'
            .'<td class="num">'.$eur($t['receita']).'</td>'
            .'<td class="num muted">'.($t['ticket_medio'] !== null ? $eur($t['ticket_medio'], 2) : '—').'</td>'
            .'<td class="num muted">'.e($t['taxa'] ?? '—').'</td>'
            .'<td class="num">'.($t['comissao'] > 0 ? $eur($t['comissao'], 2) : '—').'</td>'
            .'</tr>';
    };
@endphp
@if (count($team['ativas']) > 0)
    <div class="table-responsive">
        <table class="table dm-table">
            <thead>
                <tr>
                    <th>Técnica</th>
                    <th class="num">Faturas</th>
                    <th class="num">Receita</th>
                    <th class="num">Ticket médio</th>
                    <th class="num">Taxa</th>
                    <th class="num">Comissão</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($team['ativas'] as $t)
                    {!! $teamRow($t) !!}
                @endforeach
                <tr class="df-team-total">
                    <td colspan="5">Total de comissões (c/ IVA) · margem estimada {{ $eur($team['margem']) }}</td>
                    <td class="num">{{ $eur($team['comissoes'], 2) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
    @if ($team['historico'])
        <div class="dm-kpi-sub px-3 pb-2">Parte do período usa os valores históricos de comissões (Zappy).</div>
    @endif
@else
    <div class="dm-empty">Sem vendas da equipa ativa neste período.</div>
@endif
@if (count($team['inativas']) > 0)
    <details class="dm-inactive">
        <summary>Mostrar membros inativos ({{ count($team['inativas']) }})</summary>
        <div class="table-responsive">
            <table class="table dm-table">
                <tbody>
                    @foreach ($team['inativas'] as $t)
                        {!! $teamRow($t) !!}
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
@endif
