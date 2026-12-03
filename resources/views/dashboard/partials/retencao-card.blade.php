{{-- Clientes a recuperar (situação de hoje; não depende do período) --}}
@php
    // Vars: $retencao (DashboardController::clientesRetencaoResumo), $canExport (CSV — não para a receção).
    $rt = $retencao;
    $num = fn ($n) => number_format((float) $n, 0, ',', ' ');
    $res = $rt['resultados'] ?? null;
    $channelLabels = \App\Models\ClientContact::channels();
    $rtTabs = [
        'em_risco' => ['label' => 'Em risco', 'rule' => 'Passaram 1,5× o seu intervalo habitual sem nada marcado (mín. 3 visitas, até 12 meses).'],
        'sem_proxima' => ['label' => 'Sem próxima marcação', 'rule' => 'Vieram nos últimos 60 dias e não têm nada marcado.'],
    ];
    $rtActive = $rt['totais']['em_risco'] > 0 || $rt['totais']['sem_proxima'] === 0 ? 'em_risco' : 'sem_proxima';
@endphp
<div class="card mb-4" id="clientesRecuperar">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <h5 class="card-title mb-0">Clientes a recuperar</h5>
            <div class="small text-muted">Situação de hoje · não depende do período</div>
        </div>
        <div class="rt-tabs" role="tablist">
            @foreach ($rtTabs as $key => $tab)
                <button type="button" role="tab" class="{{ $key === $rtActive ? 'active' : '' }}" data-rt-tab="{{ $key }}" aria-selected="{{ $key === $rtActive ? 'true' : 'false' }}">
                    {{ $tab['label'] }}<span class="rt-count">· {{ $num($rt['totais'][$key]) }}</span>
                </button>
            @endforeach
        </div>
    </div>
    <div class="card-body pt-2">
        @foreach ($rtTabs as $key => $tab)
            <div class="rt-pane" data-rt-pane="{{ $key }}" @if ($key !== $rtActive) hidden @endif>
                <div class="rt-rule">{{ $tab['rule'] }}</div>
                @if ($rt[$key]->isEmpty())
                    <div class="dm-empty">
                        Ninguém nesta lista{{ $rt['contactados'][$key] > 0 ? ' por contactar' : '' }}.
                    </div>
                @else
                    @include('dashboard.partials.retencao-rows', ['rows' => $rt[$key], 'lista' => $key])
                @endif
                @php $hidden = $rt['contactados'][$key]; @endphp
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3">
                    <div class="small text-muted">
                        @if ($hidden > 0)
                            {{ $hidden }} já {{ $hidden === 1 ? 'contactado' : 'contactados' }} nos últimos {{ \App\Services\Dashboard\ClientesRetencaoService::CONTACT_SNOOZE_DAYS }} dias não {{ $hidden === 1 ? 'aparece' : 'aparecem' }}.
                        @endif
                    </div>
                    @if ($rt['totais'][$key] > 0 || $hidden > 0)
                        <button type="button" class="btn btn-sm btn-outline-primary"
                            data-dd-url="{{ route('dashboard.clientes.recuperar', ['lista' => $key]) }}"
                            data-dd-title="{{ $key === 'em_risco' ? 'Clientes em risco' : 'Sem próxima marcação' }}">
                            Ver todos ({{ $num($rt['totais'][$key]) }})
                        </button>
                    @endif
                </div>
            </div>
        @endforeach
        @if ($res && $res['contactados'] > 0)
            @php
                // Barra empilhada: marcaram · a aguardar · sem marcação (proporção dos contactados).
                $rtSeg = function (array $b): array {
                    $total = max(1, (int) $b['contactados']);
                    $nao = max(0, $b['contactados'] - $b['marcaram'] - $b['aguardar']);

                    return [
                        'marcaram' => round($b['marcaram'] / $total * 100, 1),
                        'aguardar' => round($b['aguardar'] / $total * 100, 1),
                        'nao' => round($nao / $total * 100, 1),
                        'nao_qtd' => $nao,
                    ];
                };
                $resSeg = $rtSeg($res);
            @endphp
            <div class="rt-results">
                <div class="rt-results-head">
                    <div>
                        <div class="rt-results-title">Resultado dos contactos</div>
                        <div class="rt-results-sub">
                            Últimos {{ \App\Services\Dashboard\ClientesRetencaoService::RESULT_LOOKBACK_DAYS }} dias ·
                            {{ $res['contactados'] }} {{ $res['contactados'] === 1 ? 'cliente contactado' : 'clientes contactados' }}
                        </div>
                    </div>
                    <div class="rt-results-rate {{ (int) $res['taxa'] === 0 ? 'is-empty' : '' }}">
                        <strong>{{ $res['taxa'] !== null ? $res['taxa'].'%' : '—' }}</strong>
                        <span>marcaram até agora</span>
                    </div>
                </div>
                <div class="rt-stack" role="img" aria-label="{{ $res['marcaram'] }} marcaram, {{ $res['aguardar'] }} a aguardar, {{ $resSeg['nao_qtd'] }} sem marcação">
                    @if ($resSeg['marcaram'] > 0)<span class="rt-stack-ok" style="width: {{ $resSeg['marcaram'] }}%"></span>@endif
                    @if ($resSeg['aguardar'] > 0)<span class="rt-stack-wait" style="width: {{ $resSeg['aguardar'] }}%"></span>@endif
                    @if ($resSeg['nao'] > 0)<span class="rt-stack-no" style="width: {{ $resSeg['nao'] }}%"></span>@endif
                </div>
                <div class="rt-legend">
                    <span><i class="rt-dot rt-stack-ok"></i>{{ $res['marcaram'] }} {{ $res['marcaram'] === 1 ? 'marcou' : 'marcaram' }}</span>
                    <span><i class="rt-dot rt-stack-wait"></i>{{ $res['aguardar'] }} a aguardar</span>
                    <span><i class="rt-dot rt-stack-no"></i>{{ $resSeg['nao_qtd'] }} sem marcação</span>
                </div>
                @if (count($res['canais']) > 0)
                    <div class="rt-channels">
                        @foreach ($res['canais'] as $canal => $c)
                            @php $cs = $rtSeg($c); @endphp
                            <div class="rt-channel">
                                <span class="rt-channel-name">{{ $channelLabels[$canal] ?? $canal }}</span>
                                <div class="rt-stack rt-stack--sm">
                                    @if ($cs['marcaram'] > 0)<span class="rt-stack-ok" style="width: {{ $cs['marcaram'] }}%"></span>@endif
                                    @if ($cs['aguardar'] > 0)<span class="rt-stack-wait" style="width: {{ $cs['aguardar'] }}%"></span>@endif
                                    @if ($cs['nao'] > 0)<span class="rt-stack-no" style="width: {{ $cs['nao'] }}%"></span>@endif
                                </div>
                                <span class="rt-channel-val">{{ $c['marcaram'] }} de {{ $c['contactados'] }}{{ $c['taxa'] !== null ? ' · '.$c['taxa'].'%' : '' }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
                <div class="rt-results-note">Conta como "marcou" quem fez uma marcação até {{ \App\Services\Dashboard\ClientesRetencaoService::RESULT_WINDOW_DAYS }} dias depois do contacto. Os "a aguardar" ainda podem marcar, por isso a percentagem pode subir.</div>
            </div>
        @endif
    </div>
</div>
<script>
    document.querySelectorAll('#clientesRecuperar [data-rt-tab]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var key = btn.getAttribute('data-rt-tab');
            document.querySelectorAll('#clientesRecuperar [data-rt-tab]').forEach(function (b) {
                b.classList.toggle('active', b === btn);
                b.setAttribute('aria-selected', b === btn ? 'true' : 'false');
            });
            document.querySelectorAll('#clientesRecuperar [data-rt-pane]').forEach(function (p) {
                p.hidden = p.getAttribute('data-rt-pane') !== key;
            });
        });
    });
</script>
