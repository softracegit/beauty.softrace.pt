{{-- Situação da cliente nas regras de pré-pagamento e histórico de faltas (conteúdo do modal; FaltasHistoricoService::forClient) --}}
@php
    use App\Services\FaltasHistoricoService as FH;

    $tz = $h['tz'];
    $fmt = fn ($d, string $f = 'd/m/Y') => $d ? \Carbon\Carbon::instance($d)->timezone($tz)->format($f) : '—';
    $eur = fn ($v) => number_format((float) $v, 2, ',', ' ').' €';
    $policy = $h['policy'];
    $window = (int) $policy['rules_window_months'];
    $depositAfter = (int) $policy['rules_deposit_after'];
    $fullAfter = (int) $policy['rules_full_after'];
    $faltas = fn (int $n) => $n === 1 ? '1 falta' : $n.' faltas';
    $eventLine = function ($e) use ($fmt) {
        if (! $e) {
            return '';
        }
        $services = $e->relationLoaded('eventServiceItems')
            ? $e->eventServiceItems->map(fn ($i) => $i->service?->name)->filter()->unique()->implode(', ')
            : '';
        $parts = array_filter(['marcação de '.$fmt($e->start_at, 'd/m/Y H:i'), $services, $e->relationLoaded('store') ? $e->store?->name : null]);

        return implode(' · ', $parts);
    };
    $bookingNow = match ($h['booking_now']['reason'] ?? 'disabled') {
        'incidents_full' => ['full', 'Ao marcar online, paga a totalidade antecipadamente por causa das faltas.'],
        'incidents' => ['deposit', 'Ao marcar online, paga pré-pagamento por causa das faltas.'],
        'new_client' => ['deposit', 'Ao marcar online, paga pré-pagamento porque ainda não tem nenhuma visita concluída.'],
        'all' => ['deposit', 'Ao marcar online, paga pré-pagamento (a loja pede a todas as clientes).'],
        'regular_client' => ['none', 'Ao marcar online, não paga nada antecipadamente (cliente habitual sem faltas a contar).'],
        default => ['none', 'O booking não pede pré-pagamento nesta loja.'],
    };
    $levelClass = fn (string $l) => match ($l) {
        FH::LEVEL_FULL => 'fh-level fh-level--full',
        FH::LEVEL_DEPOSIT => 'fh-level fh-level--deposit',
        FH::LEVEL_WARNING => 'fh-level fh-level--warning',
        default => 'fh-level fh-level--none',
    };
    $entries = array_reverse($h['entries']);
@endphp

<div class="fh">
    <div class="fh-now">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="fw-semibold">Agora</span>
            <span class="{{ $levelClass($h['level']) }}">{{ FH::levelLabel($h['level']) }}</span>
            @if ($h['counted'] > 0)
                <span class="small text-muted">{{ $faltas($h['counted']) }} a contar</span>
            @endif
        </div>
        <p class="mb-1"><span class="{{ $levelClass($bookingNow[0]) }} fh-level--dot"></span>{{ $bookingNow[1] }}</p>
        @if (! empty($h['standing']['detail']))
            <p class="small text-muted mb-0">{{ $h['standing']['detail'] }}</p>
        @endif
    </div>

    @if ($h['rules_active'])
        @php
            $rulesText = 'Regras atuais da loja: com '.$faltas($depositAfter).' paga pré-pagamento'
                .($fullAfter > 0 ? '; com '.$faltas($fullAfter).' paga a totalidade' : '').'. '
                .'Contam as faltas e os cancelamentos fora do prazo dos últimos '.$window.' '.($window === 1 ? 'mês' : 'meses')
                .((bool) ($policy['rules_reset_after_full_paid'] ?? true) ? '; uma marcação paga a 100% antecipadamente e concluída anula as faltas anteriores' : '')
                .(! empty($policy['rules_count_from']) ? '; só contam as faltas desde '.\Carbon\Carbon::parse($policy['rules_count_from'])->format('d/m/Y') : '').'.';
        @endphp
        <p class="small text-muted mt-3 mb-2">{{ $rulesText }}</p>
    @else
        <p class="small text-muted mt-3 mb-2">As regras de faltas estão desligadas nesta loja: as faltas não mudam o que a cliente paga no booking.</p>
    @endif

    <h6 class="fh-heading">Histórico desde {{ $fmt($h['history_from']) }}</h6>
    @if ($entries === [])
        <div class="text-muted small">Sem faltas nem cancelamentos fora do prazo neste período.</div>
    @else
        <ol class="fh-timeline">
            @foreach ($entries as $entry)
                @php
                    $e = $entry['event'];
                    $changed = $entry['level_after'] !== $entry['level_before'];
                    [$icon, $title] = match ($entry['kind']) {
                        'incident' => [$e->status === \App\Models\CalendarEvent::STATUS_FALTOU ? 'ph-user-minus' : 'ph-calendar-x',
                            $e->status === \App\Models\CalendarEvent::STATUS_FALTOU ? 'Faltou' : 'Cancelou fora do prazo'],
                        'waived' => ['ph-prohibit', ($e->status === \App\Models\CalendarEvent::STATUS_FALTOU ? 'Falta' : 'Cancelamento fora do prazo').' marcado como «não conta»'],
                        'before_count' => ['ph-prohibit', ($e->status === \App\Models\CalendarEvent::STATUS_FALTOU ? 'Falta' : 'Cancelamento fora do prazo').' antes do início da contagem (não conta)'],
                        'expired' => ['ph-hourglass-low', 'A falta da marcação de '.$fmt($e->start_at).' deixou de contar (passaram '.$window.' '.($window === 1 ? 'mês' : 'meses').')'],
                        'reset' => ['ph-check-circle', 'Compareceu e pagou tudo antecipadamente: '.($entry['cleared'] === 1 ? 'anulou 1 falta' : 'anulou '.$entry['cleared'].' faltas')],
                        default => ['ph-dot', ''],
                    };
                @endphp
                <li class="fh-item fh-item--{{ $entry['kind'] }}">
                    <i class="ph {{ $icon }} fh-icon" aria-hidden="true"></i>
                    <div class="fh-body">
                        <div class="fh-date">{{ $fmt($entry['at'], 'd/m/Y') }}</div>
                        <div class="fh-title">{{ $title }}</div>
                        @if (in_array($entry['kind'], ['incident', 'waived', 'before_count', 'reset'], true) && $e)
                            <div class="fh-meta">{{ $eventLine($e) }}</div>
                        @endif
                        @if ($entry['kind'] === 'waived' && ($e->incident_waived_reason || $e->incidentWaivedBy))
                            <div class="fh-meta">
                                {{ $e->incident_waived_reason ? '«'.$e->incident_waived_reason.'»' : '' }}
                                @if ($e->incidentWaivedBy) · por {{ $e->incidentWaivedBy->name }} @endif
                            </div>
                        @endif
                        @if (in_array($entry['kind'], ['incident', 'expired', 'reset'], true))
                            <div class="fh-meta">
                                {{ $entry['counted'] === 0 ? 'Sem faltas a contar' : $faltas($entry['counted']).' a contar' }}
                                @if ($changed)
                                    · <span class="{{ $levelClass($entry['level_after']) }}">{{ $entry['level_after'] === FH::LEVEL_NONE ? 'Volta ao normal' : 'Passa a: '.FH::levelLabel($entry['level_after']) }}</span>
                                @endif
                            </div>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    @endif

    @if ($h['bookings']->isNotEmpty())
        <h6 class="fh-heading mt-3">Marcações online pagas</h6>
        <div class="table-responsive">
            <table class="table table-sm mb-0 fh-bookings">
                <thead><tr><th>Marcado a</th><th>Marcação</th><th class="text-end">Total</th><th class="text-end">Pago no booking</th></tr></thead>
                <tbody>
                    @foreach ($h['bookings']->reverse() as $b)
                        @php
                            $paid = (float) $b->paid_amount;
                            $total = (float) $b->total_price;
                            $isFull = $total > 0 && $paid >= $total - 0.009;
                        @endphp
                        <tr>
                            <td class="text-nowrap">{{ $fmt($b->created_at, 'd/m/Y H:i') }}</td>
                            <td class="text-nowrap">{{ $b->calendarEvent ? $fmt($b->calendarEvent->start_at, 'd/m/Y H:i') : '—' }}</td>
                            <td class="text-end text-nowrap">{{ $eur($total) }}</td>
                            <td class="text-end text-nowrap">
                                {{ $eur($paid) }}
                                <div class="small text-muted">{{ $isFull ? 'pagamento total' : 'pré-pagamento'.((int) $b->deposit_percent_used > 0 ? ' · '.(int) $b->deposit_percent_used.'%' : '') }}</div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <p class="small text-muted mt-3 mb-0">
        O histórico é reconstruído a partir das marcações com as regras atuais da loja: se as regras mudaram, o passado pode ter sido diferente.
    </p>
</div>
