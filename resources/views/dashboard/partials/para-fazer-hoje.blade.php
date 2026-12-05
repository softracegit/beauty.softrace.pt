{{--
    "Para fazer hoje" (ParaFazerHojeService). Vars: $hoje, $showAmounts (bool: valores em € — só admin).
    NÃO USADO de momento (retirado em dez. 2026; ideia guardada para o futuro — ver docs/dev/dashboards.md).
--}}
@php
    $showAmounts = $showAmounts ?? false;
    $canAgenda = (bool) (auth()->user()?->canAccessRoute('agenda.index'));
    $canClient = (bool) (auth()->user()?->canAccessRoute('clientes.show'));
    $canFinanceiro = $showAmounts && (bool) (auth()->user()?->canAccessRoute('dashboard.financeiro'));
    $pfhEur = fn ($v) => number_format((float) $v, 2, ',', ' ').' €';
    $more = fn (array $block) => max(0, $block['total'] - $block['rows']->count());
    $name = function (object $r) use ($canClient): string {
        return $canClient && $r->client_id
            ? '<a href="'.e(route('clientes.show', $r->client_id)).'" class="pfh-name">'.e($r->cliente).'</a>'
            : '<span class="pfh-name">'.e($r->cliente).'</span>';
    };
@endphp
<div class="card mb-4 pfh-card">
    <div class="card-header">
        <div>
            <h5 class="card-title mb-0">Para fazer hoje</h5>
            <div class="small text-muted">Confirmar, cobrar e dar os parabéns</div>
        </div>
    </div>
    <div class="card-body">
        <div class="pfh-grid">
            {{-- Confirmar amanhã --}}
            <section class="pfh-col">
                <h6 class="pfh-title"><i class="ph-duotone ph-calendar-check"></i> Confirmar amanhã <span class="pfh-count">{{ $hoje['confirmar']['total'] }}</span></h6>
                @forelse ($hoje['confirmar']['rows'] as $r)
                    <div class="pfh-row">
                        <div class="pfh-main">
                            <div><span class="pfh-time">{{ $r->hora }}</span> {!! $name($r) !!}</div>
                            <div class="pfh-meta">{{ $r->tecnica ?? '—' }} · {{ $r->estado }}</div>
                        </div>
                        <div class="pfh-actions">
                            @if ($r->whatsapp_url)
                                <a href="{{ $r->whatsapp_url }}" target="_blank" rel="noopener" class="pfh-btn pfh-btn--wa" title="Pedir confirmação por WhatsApp" aria-label="WhatsApp"><i class="ph ph-whatsapp-logo"></i></a>
                            @endif
                            @if ($r->tel_href)
                                <a href="{{ $r->tel_href }}" class="pfh-btn" title="Ligar" aria-label="Ligar"><i class="ph ph-phone"></i></a>
                            @endif
                            @if ($canAgenda)
                                <a href="{{ route('agenda.index', ['event' => $r->id]) }}" class="pfh-btn" title="Abrir na agenda" aria-label="Abrir na agenda"><i class="ph ph-calendar-blank"></i></a>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="pfh-empty"><i class="ph ph-check-circle"></i> Tudo confirmado para amanhã.</div>
                @endforelse
                @if ($canAgenda && $hoje['confirmar']['total'] > 0)
                    <a class="pfh-more" href="{{ route('agenda.index', ['date' => $hoje['amanha']->toDateString()]) }}">
                        {{ $more($hoje['confirmar']) > 0 ? '+ '.$more($hoje['confirmar']).' · ' : '' }}Ver amanhã na agenda
                    </a>
                @endif
            </section>

            {{-- Por pagar --}}
            <section class="pfh-col">
                <h6 class="pfh-title"><i class="ph-duotone ph-wallet"></i> Por pagar <span class="pfh-count">{{ $hoje['por_pagar']['total'] }}</span></h6>
                @forelse ($hoje['por_pagar']['rows'] as $r)
                    <div class="pfh-row">
                        <div class="pfh-main">
                            <div>{!! $name($r) !!}</div>
                            <div class="pfh-meta">{{ $r->quando }} · {{ $r->tecnica ?? '—' }}</div>
                        </div>
                        <div class="pfh-actions">
                            @if ($showAmounts)
                                <span class="pfh-amount">{{ $pfhEur($r->valor) }}</span>
                            @endif
                            @if ($canAgenda)
                                <a href="{{ route('agenda.index', ['event' => $r->id]) }}" class="pfh-btn" title="Abrir na agenda para cobrar" aria-label="Abrir na agenda"><i class="ph ph-calendar-blank"></i></a>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="pfh-empty"><i class="ph ph-check-circle"></i> Nada por pagar nos últimos {{ \App\Services\Dashboard\ParaFazerHojeService::UNPAID_DAYS }} dias.</div>
                @endforelse
                @if ($hoje['por_pagar']['total'] > 0)
                    <div class="pfh-more-text">
                        @if ($more($hoje['por_pagar']) > 0)+ {{ $more($hoje['por_pagar']) }} · @endif
                        Últimos {{ \App\Services\Dashboard\ParaFazerHojeService::UNPAID_DAYS }} dias
                        @if ($showAmounts) · <strong>{{ $pfhEur($hoje['por_pagar']['valor']) }}</strong> no total @endif
                        @if ($canFinanceiro) · <a href="{{ route('dashboard.financeiro') }}">Financeiro</a> @endif
                    </div>
                @endif
            </section>

            {{-- Aniversários --}}
            <section class="pfh-col">
                <h6 class="pfh-title"><i class="ph-duotone ph-cake"></i> Aniversários <span class="pfh-count">{{ $hoje['aniversarios']['total'] }}</span></h6>
                @forelse ($hoje['aniversarios']['rows'] as $r)
                    <div class="pfh-row">
                        <div class="pfh-main">
                            <div>{!! $name($r) !!}</div>
                            <div class="pfh-meta {{ $r->dias === 0 ? 'pfh-today' : '' }}">{{ $r->quando }}</div>
                        </div>
                        <div class="pfh-actions">
                            @if ($r->whatsapp_url)
                                <a href="{{ $r->whatsapp_url }}" target="_blank" rel="noopener" class="pfh-btn pfh-btn--wa" title="Dar os parabéns por WhatsApp" aria-label="WhatsApp"><i class="ph ph-whatsapp-logo"></i></a>
                            @endif
                            @if ($r->tel_href)
                                <a href="{{ $r->tel_href }}" class="pfh-btn" title="Ligar" aria-label="Ligar"><i class="ph ph-phone"></i></a>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="pfh-empty"><i class="ph ph-calendar-blank"></i> Sem aniversários nos próximos {{ \App\Services\Dashboard\ParaFazerHojeService::BIRTHDAY_DAYS }} dias.</div>
                @endforelse
                @if ($more($hoje['aniversarios']) > 0)
                    <div class="pfh-more-text">+ {{ $more($hoje['aniversarios']) }} nos próximos {{ \App\Services\Dashboard\ParaFazerHojeService::BIRTHDAY_DAYS }} dias</div>
                @endif
            </section>
        </div>
    </div>
</div>

<style>
    .pfh-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 1.5rem; }
    @media (max-width: 991px) { .pfh-grid { grid-template-columns: 1fr; gap: 1.25rem; } }
    .pfh-col + .pfh-col { border-left: 1px solid var(--border-color); padding-left: 1.5rem; }
    @media (max-width: 991px) { .pfh-col + .pfh-col { border-left: 0; padding-left: 0; border-top: 1px solid var(--border-color); padding-top: 1.25rem; } }
    .pfh-title { display: flex; align-items: center; gap: .4rem; font-size: .875rem; font-weight: 600; margin-bottom: .5rem; color: var(--heading-color); }
    .pfh-title i { font-size: 1.1rem; color: var(--accent-color); }
    .pfh-count { margin-left: auto; font-size: .75rem; font-weight: 600; padding: .1rem .5rem; border-radius: 999px; background: var(--background-color); color: var(--muted-color); }
    .pfh-row { display: flex; align-items: center; gap: .75rem; padding: .55rem 0; border-bottom: 1px solid var(--border-color); }
    .pfh-row:last-of-type { border-bottom: 0; }
    .pfh-main { flex: 1; min-width: 0; }
    .pfh-name { font-weight: 600; color: var(--heading-color); text-decoration: none; }
    a.pfh-name:hover { color: var(--accent-color); text-decoration: underline; }
    .pfh-time { font-weight: 600; font-variant-numeric: tabular-nums; color: var(--accent-color); margin-right: .25rem; }
    .pfh-meta { font-size: .8125rem; color: var(--muted-color); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .pfh-meta.pfh-today { color: #c2185b; font-weight: 600; }
    .pfh-actions { display: flex; align-items: center; gap: .35rem; flex-shrink: 0; }
    .pfh-amount { font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; margin-right: .25rem; }
    .pfh-btn {
        display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px;
        border-radius: 10px; border: 1px solid var(--border-color); background: var(--surface-color, #fff);
        color: var(--heading-color); font-size: 1rem; text-decoration: none;
    }
    .pfh-btn:hover { border-color: var(--accent-color); color: var(--accent-color); }
    .pfh-btn--wa:hover { border-color: #25d366; color: #1da851; }
    .pfh-empty { display: flex; align-items: center; gap: .4rem; font-size: .8125rem; color: var(--muted-color); padding: .75rem 0; }
    .pfh-empty i { color: #198754; font-size: 1rem; }
    .pfh-more, .pfh-more-text { display: inline-block; font-size: .8125rem; margin-top: .5rem; color: var(--muted-color); }
    a.pfh-more { color: var(--accent-color); }
</style>
