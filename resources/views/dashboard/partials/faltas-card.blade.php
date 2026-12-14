{{-- Faltas e pré-pagamento: quem paga pré-pagamento ou a totalidade por faltas, e quem já passou por isso --}}
@php
    use App\Services\FaltasHistoricoService as FH;

    // Vars: $faltas (FaltasHistoricoService::clientsWithIncidents), $faltasRulesActive, $faltasTz.
    $fRows = $faltas;
    $fFmt = fn ($d) => $d ? \Carbon\Carbon::instance($d)->timezone($faltasTz)->format('d/m/Y') : '—';
    $fCount = fn (int $n) => $n === 1 ? '1 falta' : $n.' faltas';
    $byDate = fn ($key) => fn ($r) => $r[$key]?->getTimestamp() ?? 0;
    $fLists = [
        'full' => $fRows->where('level', FH::LEVEL_FULL)->sortByDesc($byDate('level_since'))->values(),
        'deposit' => $fRows->where('level', FH::LEVEL_DEPOSIT)->sortByDesc($byDate('level_since'))->values(),
        'warning' => $fRows->where('level', FH::LEVEL_WARNING)->sortByDesc($byDate('last_incident_at'))->values(),
        'passaram' => $fRows->filter(fn ($r) => in_array($r['level'], [FH::LEVEL_NONE, FH::LEVEL_WARNING], true)
            && in_array($r['max_level'], [FH::LEVEL_DEPOSIT, FH::LEVEL_FULL], true))->sortByDesc($byDate('exited_at'))->values(),
    ];
    $fTabs = [
        'full' => ['label' => 'Pagam tudo', 'rule' => 'Ao marcar online pagam a totalidade antecipadamente, por causa das faltas.'],
        'deposit' => ['label' => 'Pré-pagamento', 'rule' => 'Ao marcar online pagam pré-pagamento, por causa das faltas.'],
        'warning' => ['label' => 'Com faltas', 'rule' => 'Têm faltas a contar, ainda sem consequência no booking.'],
        'passaram' => ['label' => 'Já passaram', 'rule' => 'Pagaram pré-pagamento ou a totalidade por faltas e já voltaram ao normal.'],
    ];
    if ($fLists['warning']->isEmpty()) {
        unset($fTabs['warning']);
    }
    $fActive = collect(array_keys($fTabs))->first(fn ($k) => $fLists[$k]->isNotEmpty()) ?? 'full';
    $exitLabel = fn (?string $reason) => match ($reason) {
        'reset' => 'Pagou tudo e compareceu',
        'expired' => 'As faltas deixaram de contar',
        default => '—',
    };
@endphp
<div class="card mb-4" id="faltas">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <h5 class="card-title mb-0">Faltas e pré-pagamento</h5>
            <div class="small text-muted">Situação de hoje e histórico dos últimos {{ FH::HISTORY_MONTHS }} meses · não depende do período</div>
        </div>
        @if ($faltasRulesActive)
            <div class="rt-tabs" role="tablist">
                @foreach ($fTabs as $key => $tab)
                    <button type="button" role="tab" class="{{ $key === $fActive ? 'active' : '' }}" data-ft-tab="{{ $key }}" aria-selected="{{ $key === $fActive ? 'true' : 'false' }}">
                        {{ $tab['label'] }}<span class="rt-count">· {{ $fLists[$key]->count() }}</span>
                    </button>
                @endforeach
            </div>
        @endif
    </div>
    <div class="card-body pt-2">
        @if (! $faltasRulesActive)
            <div class="dm-empty">As regras de faltas estão desligadas nesta loja (Definições → pré-pagamento: «por regras»). Pode ver a situação de cada cliente na ficha.</div>
        @else
            @foreach ($fTabs as $key => $tab)
                <div data-ft-pane="{{ $key }}" @if ($key !== $fActive) hidden @endif>
                    <div class="rt-rule">{{ $tab['rule'] }}</div>
                    @if ($fLists[$key]->isEmpty())
                        <div class="dm-empty">Ninguém nesta lista.</div>
                    @else
                        <div class="table-responsive cr-table-wrap">
                            <table class="table dash-table dm-table mb-0">
                                <thead>
                                    <tr>
                                        <th>Cliente</th>
                                        @if ($key === 'passaram')
                                            <th>Chegou a</th>
                                            <th class="text-end">Voltou ao normal</th>
                                            <th>Porquê</th>
                                        @else
                                            <th class="text-end">A contar</th>
                                            <th class="text-end">Desde</th>
                                            <th class="text-end">Última falta</th>
                                            <th class="text-end">A mais antiga deixa de contar</th>
                                        @endif
                                        <th class="text-end"><span class="visually-hidden">Histórico</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($fLists[$key] as $row)
                                        <tr>
                                            <td><a href="{{ route('clientes.show', $row['client']) }}" class="fw-medium">{{ $row['client']->name }}</a></td>
                                            @if ($key === 'passaram')
                                                <td>{{ FH::levelLabel($row['max_level']) }}</td>
                                                <td class="text-end text-nowrap">{{ $fFmt($row['exited_at']) }}</td>
                                                <td>{{ $exitLabel($row['exit_reason']) }}</td>
                                            @else
                                                <td class="text-end">{{ $fCount($row['counted']) }}</td>
                                                <td class="text-end text-nowrap">{{ $fFmt($row['level_since']) }}</td>
                                                <td class="text-end text-nowrap">{{ $fFmt($row['last_incident_at']) }}</td>
                                                <td class="text-end text-nowrap">{{ $fFmt($row['next_expiry']) }}</td>
                                            @endif
                                            <td class="text-end">
                                                <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap"
                                                    data-faltas-historico-url="{{ route('clientes.faltas-historico', $row['client']) }}"
                                                    data-client-name="{{ $row['client']->name }}">
                                                    Histórico
                                                </button>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            @endforeach
        @endif
    </div>
</div>

<style>
    .cr-table-wrap { max-height: 460px; overflow-y: auto; }
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var card = document.getElementById('faltas');
    if (!card) return;
    card.querySelectorAll('[data-ft-tab]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var key = btn.getAttribute('data-ft-tab');
            card.querySelectorAll('[data-ft-tab]').forEach(function (b) {
                var on = b === btn;
                b.classList.toggle('active', on);
                b.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            card.querySelectorAll('[data-ft-pane]').forEach(function (p) {
                p.hidden = p.getAttribute('data-ft-pane') !== key;
            });
        });
    });
});
</script>
