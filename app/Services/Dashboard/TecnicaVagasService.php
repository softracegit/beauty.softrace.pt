<?php

namespace App\Services\Dashboard;

use App\Models\Agent;
use App\Models\BookingSlotHold;
use App\Models\CalendarEvent;
use App\Models\CrmSetting;
use App\Models\Store;
use App\Support\PortugueseNationalHolidays;
use App\Support\WeeklyScheduleWindow;
use Carbon\Carbon;

/**
 * "As minhas próximas vagas" (página da técnica): blocos livres no horário dela nos próximos dias,
 * para marcar a próxima com a cliente ainda na cadeira.
 * Mesmas regras do booking (BookingController::availability): horário da técnica dentro do da loja, feriados,
 * marcações e tempo pessoal (sem canceladas, anuladas e faltas) e reservas em curso do booking.
 */
final class TecnicaVagasService
{
    public const DIAS = 7;

    public const MAX_DIAS_COM_VAGAS = 5;

    public const MAX_BLOCOS_POR_DIA = 4;

    /** Blocos mais curtos do que isto não contam como vaga. */
    public const MIN_MINUTOS = 30;

    /**
     * @return list<array{data: string, label: string, blocos: list<array{inicio: string, fim: string, minutos: int, agenda_url: string}>}>
     */
    public function proximas(int $storeId, int $userId, Carbon $now): array
    {
        $agent = Agent::query()->where('store_id', $storeId)->where('user_id', $userId)->first(['id', 'user_id', 'weekly_schedule']);
        $store = Store::query()->find($storeId);
        if ($agent === null || $store === null) {
            return [];
        }
        $storeSchedule = $store->normalizedWeeklySchedule();
        $tz = $now->getTimezone();
        $step = max(5, min(60, CrmSetting::bookingSlotIntervalMinutes($storeId)));
        $today = $now->copy()->startOfDay();

        $from = $today->copy();
        $to = $today->copy()->addDays(self::DIAS);
        $busyByDay = $this->busyByDay($storeId, $userId, $from, $to, $tz);

        $out = [];
        for ($i = 0; $i < self::DIAS && count($out) < self::MAX_DIAS_COM_VAGAS; $i++) {
            $day = $today->copy()->addDays($i);
            if (PortugueseNationalHolidays::isHoliday($day)) {
                continue;
            }
            $window = WeeklyScheduleWindow::resolveMinutesWindow($agent->weekly_schedule, WeeklyScheduleWindow::carbonIsoToWeekdayKey($day->dayOfWeekIso), $storeSchedule);
            if ($window === null) {
                continue;
            }
            [$start, $end] = [(int) $window[0], (int) $window[1]];
            if ($i === 0) {
                // Hoje: só a partir de agora (arredondado ao intervalo dos slots).
                $nowMin = $now->hour * 60 + $now->minute;
                $start = max($start, (int) (ceil($nowMin / $step) * $step));
            }
            $blocos = $this->freeBlocks($start, $end, $busyByDay[$day->toDateString()] ?? []);
            if ($blocos === []) {
                continue;
            }
            $out[] = [
                'data' => $day->toDateString(),
                'label' => $this->label($day, $i),
                'blocos' => array_map(fn (array $b) => [
                    'inicio' => $this->hhmm($b[0]),
                    'fim' => $this->hhmm($b[1]),
                    'minutos' => $b[1] - $b[0],
                    'agenda_url' => route('agenda.index', ['date' => $day->toDateString(), 'time' => $this->hhmm($b[0])]),
                ], array_slice($blocos, 0, self::MAX_BLOCOS_POR_DIA)),
                'mais' => max(0, count($blocos) - self::MAX_BLOCOS_POR_DIA),
            ];
        }

        return $out;
    }

    /**
     * Intervalos ocupados (minutos desde a meia-noite, no fuso da loja), por dia.
     *
     * @return array<string, list<array{0: int, 1: int}>>
     */
    private function busyByDay(int $storeId, int $userId, Carbon $from, Carbon $to, \DateTimeZone $tz): array
    {
        $fromUtc = $from->copy()->utc();
        $toUtc = $to->copy()->utc();
        $intervals = [];

        CalendarEvent::query()
            ->where('store_id', $storeId)
            ->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [CalendarEvent::STATUS_CANCELADO, CalendarEvent::STATUS_ANULADO, CalendarEvent::STATUS_FALTOU]))
            ->where('start_at', '<', $toUtc)
            ->where('end_at', '>', $fromUtc)
            ->get(['start_at', 'end_at'])
            ->each(function (CalendarEvent $e) use (&$intervals) {
                if ($e->start_at && $e->end_at) {
                    $intervals[] = [$e->start_at, $e->end_at];
                }
            });

        BookingSlotHold::query()
            ->where('store_id', $storeId)
            ->active()
            ->where('selected_user_id', $userId)
            ->where('slot_start_at', '<', $toUtc)
            ->where('slot_end_at', '>', $fromUtc)
            ->get(['slot_start_at', 'slot_end_at'])
            ->each(function (BookingSlotHold $h) use (&$intervals) {
                if ($h->slot_start_at && $h->slot_end_at) {
                    $intervals[] = [$h->slot_start_at, $h->slot_end_at];
                }
            });

        $byDay = [];
        foreach ($intervals as [$s, $e]) {
            $s = $s->copy()->setTimezone($tz);
            $e = $e->copy()->setTimezone($tz);
            // Parte o intervalo pelos dias que atravessa.
            for ($d = $s->copy()->startOfDay(); $d->lt($e); $d->addDay()) {
                $dayStart = $d->copy();
                $dayEnd = $d->copy()->addDay();
                $a = max($s->timestamp, $dayStart->timestamp);
                $b = min($e->timestamp, $dayEnd->timestamp);
                if ($b > $a) {
                    $byDay[$d->toDateString()][] = [(int) floor(($a - $dayStart->timestamp) / 60), (int) ceil(($b - $dayStart->timestamp) / 60)];
                }
            }
        }

        return $byDay;
    }

    /**
     * Blocos livres dentro de [start, end) que não tocam nos ocupados (só os de MIN_MINUTOS ou mais).
     *
     * @param  list<array{0: int, 1: int}>  $busy
     * @return list<array{0: int, 1: int}>
     */
    private function freeBlocks(int $start, int $end, array $busy): array
    {
        if ($start >= $end) {
            return [];
        }
        usort($busy, fn ($a, $b) => $a[0] <=> $b[0]);
        $free = [];
        $cursor = $start;
        foreach ($busy as [$bs, $be]) {
            if ($be <= $cursor) {
                continue;
            }
            if ($bs >= $end) {
                break;
            }
            if ($bs > $cursor) {
                $free[] = [$cursor, min($bs, $end)];
            }
            $cursor = max($cursor, $be);
            if ($cursor >= $end) {
                break;
            }
        }
        if ($cursor < $end) {
            $free[] = [$cursor, $end];
        }

        return array_values(array_filter($free, fn (array $b) => $b[1] - $b[0] >= self::MIN_MINUTOS));
    }

    private function label(Carbon $day, int $offset): string
    {
        if ($offset === 0) {
            return 'Hoje';
        }
        if ($offset === 1) {
            return 'Amanhã';
        }
        $weekday = mb_convert_case($day->copy()->locale('pt_PT')->translatedFormat('l'), MB_CASE_TITLE, 'UTF-8');

        return $weekday.', '.$day->format('d/m');
    }

    private function hhmm(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
}
