<?php

namespace App\Support;

use App\Models\Activity;
use App\Models\CalendarEvent;
use App\Models\LegalDocument;
use App\Models\ZappyImportRef;
use Illuminate\Support\Collection;

class ActivityLogSyntheticMarcacao
{
    /**
     * Marcações importadas do Zappy (sem evento `created` no activity log) recebem entrada sintética.
     *
     * @param  Collection<int, Activity>  $activities
     * @return Collection<int, Activity>
     */
    public static function injectMissingZappyCreation(Collection $activities, CalendarEvent $event): Collection
    {
        $synthetic = self::missingZappyCreationEntry($event, $activities);
        if ($synthetic === null) {
            return $activities;
        }

        return $activities
            ->push($synthetic)
            ->sortByDesc(fn (Activity $activity) => sprintf(
                '%s-%010d',
                $activity->created_at?->format('Y-m-d H:i:s.u') ?? '',
                (int) $activity->id,
            ))
            ->values();
    }

    /**
     * Aceitação dos Termos e da Política de Privacidade no checkout do booking (data, versões e IP),
     * guardada na marcação: aparece no histórico como uma entrada própria.
     *
     * @param  Collection<int, Activity>  $activities
     * @return Collection<int, Activity>
     */
    public static function injectLegalAcceptance(Collection $activities, CalendarEvent $event): Collection
    {
        $entry = self::legalAcceptanceEntry($event);
        if ($entry === null) {
            return $activities;
        }

        return $activities
            ->push($entry)
            ->sortByDesc(fn (Activity $activity) => sprintf(
                '%s-%010d',
                $activity->created_at?->format('Y-m-d H:i:s.u') ?? '',
                (int) $activity->id,
            ))
            ->values();
    }

    public static function legalAcceptanceEntry(CalendarEvent $event): ?Activity
    {
        if (($event->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO || $event->legal_accepted_at === null) {
            return null;
        }

        $docIds = array_values(array_filter([
            (int) ($event->legal_terms_document_id ?? 0),
            (int) ($event->legal_privacy_document_id ?? 0),
        ]));
        $docs = $docIds === []
            ? collect()
            : LegalDocument::query()->whereIn('id', $docIds)->get()->keyBy('id');

        $lines = [];
        foreach ([
            (int) ($event->legal_terms_document_id ?? 0) => LegalDocument::TYPE_TERMS,
            (int) ($event->legal_privacy_document_id ?? 0) => LegalDocument::TYPE_PRIVACY,
        ] as $docId => $type) {
            $label = LegalDocument::TYPE_LABELS[$type];
            $doc = $docId > 0 ? $docs->get($docId) : null;
            if ($doc instanceof LegalDocument) {
                $published = $doc->published_at
                    ? ' (publicada a '.$doc->published_at->copy()->timezone(StoreBusinessTime::timezoneForStore((int) $event->store_id))->format('d/m/Y').')'
                    : '';
                $lines[] = $label.': versão '.$doc->version.$published;
            } else {
                $lines[] = $label.': sem versão registada';
            }
        }
        $ip = trim((string) ($event->legal_accepted_ip ?? ''));
        if ($ip !== '') {
            $lines[] = 'IP: '.$ip;
        }

        $clientName = trim((string) ($event->client?->name ?? ''));
        $activity = new Activity([
            'event' => 'termos_aceites',
            'description' => 'Termos e Política de Privacidade aceites no booking',
            'subject_type' => $event->getMorphClass(),
            'subject_id' => (int) $event->getKey(),
            'store_id' => $event->store_id,
            'created_at' => $event->legal_accepted_at,
        ]);
        $activity->id = 0;
        $activity->properties = [
            'synthetic' => true,
            'synthetic_causer_label' => $clientName !== '' ? $clientName.' (cliente)' : 'Cliente (booking online)',
            'alteracoes' => $lines,
        ];
        $activity->setRelation('subject', $event);
        $activity->setRelation('causer', null);

        return $activity;
    }

    public static function missingZappyCreationEntry(CalendarEvent $event, Collection $activities): ?Activity
    {
        if (($event->event_type ?? '') !== CalendarEvent::TYPE_MARCACAO) {
            return null;
        }

        if (self::hasCreationLog($activities)) {
            return null;
        }

        if (! self::isZappyImport($event)) {
            return null;
        }

        return self::buildZappyCreationEntry($event);
    }

    /**
     * @param  Collection<int, Activity>  $activities
     */
    public static function hasCreationLog(Collection $activities): bool
    {
        return $activities->contains(function (Activity $activity): bool {
            if (($activity->event ?? '') !== 'created') {
                return false;
            }

            $description = trim((string) ($activity->description ?? ''));

            return preg_match('/^Marcação criada(\s*\(|$)/u', $description) === 1;
        });
    }

    public static function isZappyImport(CalendarEvent $event): bool
    {
        if (str_contains(trim((string) $event->description), '[Importado Zappy]')) {
            return true;
        }

        if ((int) $event->getKey() <= 0) {
            return false;
        }

        return ZappyImportRef::query()
            ->where('store_id', (int) $event->store_id)
            ->where('local_id', (int) $event->getKey())
            ->whereIn('entity_type', [
                ZappyImportRef::TYPE_APPOINTMENT,
                ZappyImportRef::TYPE_APPOINTMENT_ZAPPY,
            ])
            ->exists();
    }

    public static function zappyCauserLabel(): string
    {
        $crmName = trim((string) config('app.name'));

        if ($crmName === '') {
            return 'Importação do Zappy';
        }

        return 'Importação do Zappy para '.$crmName;
    }

    private static function buildZappyCreationEntry(CalendarEvent $event): Activity
    {
        $contextLine = ActivityLogContext::marcacaoLine($event);

        $properties = [
            'synthetic' => true,
            'origem' => ActivityLogMarcacaoOrigin::IMPORT,
            'synthetic_causer_label' => self::zappyCauserLabel(),
        ];

        if ($contextLine !== null) {
            $properties['contexto'] = $contextLine;
        }

        $activity = new Activity([
            'event' => 'created',
            'description' => 'Marcação criada (importação)',
            'subject_type' => $event->getMorphClass(),
            'subject_id' => (int) $event->getKey(),
            'store_id' => $event->store_id,
            'created_at' => $event->created_at,
        ]);
        $activity->id = 0;
        $activity->properties = $properties;
        $activity->setRelation('subject', $event);
        $activity->setRelation('causer', null);

        return $activity;
    }
}
