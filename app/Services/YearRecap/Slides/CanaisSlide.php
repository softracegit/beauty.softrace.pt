<?php

namespace App\Services\YearRecap\Slides;

use App\Services\YearRecap\RecapContext;
use App\Services\YearRecap\RecapData;
use App\Services\YearRecap\RecapFormat as F;

/** Agenda vs booking online. */
class CanaisSlide implements RecapSlide
{
    public function key(): string
    {
        return 'canais';
    }

    public function allows(RecapContext $ctx): bool
    {
        return $ctx->audience === RecapContext::AUDIENCE_ADMIN;
    }

    public function build(RecapContext $ctx, RecapData $data): ?array
    {
        // Antes do CRM (dados importados do Zappy) não se sabe a origem das marcações:
        // tudo entrou como "agenda". Os canais contam só a partir de year-recap.canais_desde.
        $events = $data->events();
        $since = null;
        $sinceConfig = (string) config('year-recap.canais_desde', '');
        if ($sinceConfig !== '') {
            $sinceDate = \Carbon\Carbon::parse($sinceConfig, $ctx->timezone)->startOfDay();
            if ($sinceDate->gt($ctx->start)) {
                $since = $sinceDate;
                $events = $events->filter(fn ($e) => $e->start->gte($sinceDate));
            }
        }
        $total = $events->count();
        if ($total < 20) {
            return null;
        }

        $online = $events->where('online', true)->count();
        $agenda = $total - $online;
        $ratio = $online / $total;
        $agendaPct = (int) round(($agenda / $total) * 100);
        $onlinePct = 100 - $agendaPct;

        return [
            'type' => 'split',
            'kicker' => 'Canais',
            'label' => 'Como chegaram até vocês',
            'split' => [
                ['label' => 'Agenda / balcão · '.F::int($agenda), 'pct' => $agendaPct, 'value' => $agendaPct.'%'],
                ['label' => 'Booking online · '.F::int($online), 'pct' => $onlinePct, 'value' => $onlinePct.'%'],
            ],
            'body' => ($since !== null ? 'Desde '.mb_strtolower(F::month($since->month)).', o' : 'O')
                .($online === 0
                    ? ' booking online ainda não trouxe marcações. Tem espaço para crescer.'
                    : ' booking online já traz '.($ratio < 0.1 ? 'quase 1' : F::inTen($ratio)).' em cada 10 marcações.'),
        ];
    }
}
