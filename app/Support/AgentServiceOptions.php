<?php

namespace App\Support;

use App\Models\Agent;
use App\Models\Service;
use App\Models\ServiceOption;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Variantes que cada técnica faz dentro dos serviços que lhe estão atribuídos.
 *
 * Guardam-se só as exceções (agent_service_option_exclusions = variantes que a técnica NÃO faz):
 * quem recebe um serviço faz todas as variantes, incluindo as criadas depois, até serem desmarcadas.
 */
final class AgentServiceOptions
{
    private const TABLE = 'agent_service_option_exclusions';

    /**
     * @param  list<int>  $agentIds
     * @return array<int, list<int>> agent_id → variantes que não faz
     */
    public static function excludedByAgent(array $agentIds): array
    {
        $agentIds = self::intList($agentIds);
        if ($agentIds === []) {
            return [];
        }

        $out = [];
        foreach (DB::table(self::TABLE)->whereIn('agent_id', $agentIds)->orderBy('service_option_id')->get(['agent_id', 'service_option_id']) as $row) {
            $out[(int) $row->agent_id][] = (int) $row->service_option_id;
        }

        return $out;
    }

    /**
     * Técnicas que fazem todas as variantes pedidas (os serviços são verificados à parte).
     *
     * @param  Collection<int, Agent>  $agents
     * @param  list<int>  $optionIds
     * @return Collection<int, Agent>
     */
    public static function filterAgents(Collection $agents, array $optionIds): Collection
    {
        $optionIds = self::intList($optionIds);
        if ($optionIds === [] || $agents->isEmpty()) {
            return $agents;
        }

        $excluded = self::excludedByAgent($agents->pluck('id')->all());

        return $agents
            ->filter(fn (Agent $agent): bool => array_intersect($optionIds, $excluded[(int) $agent->id] ?? []) === [])
            ->values();
    }

    /**
     * @param  list<array{option?: ?ServiceOption}>  $bookingLines
     * @return list<int>
     */
    public static function optionIdsFromBookingLines(array $bookingLines): array
    {
        return self::intList(array_map(
            fn (array $line): int => (int) (($line['option'] ?? null)?->id ?? 0),
            $bookingLines,
        ));
    }

    /**
     * @return list<int>
     */
    public static function parseIdQuery(string $raw): array
    {
        return self::intList(explode(',', $raw));
    }

    /**
     * Variantes que definem o serviço (escolha única). Se só houver adicionais, contam todas.
     *
     * @param  Collection<int, ServiceOption>  $options
     * @return Collection<int, ServiceOption>
     */
    public static function baseOptions(Collection $options): Collection
    {
        $base = $options->reject(fn (ServiceOption $option): bool => $option->isAddon())->values();

        return $base->isNotEmpty() ? $base : $options->values();
    }

    /**
     * Variantes disponíveis depois de retirar as excluídas. Null = sem variante base, o serviço não se pode marcar.
     *
     * @param  Collection<int, ServiceOption>  $options
     * @param  list<int>  $excludedIds
     * @return Collection<int, ServiceOption>|null
     */
    public static function availableOptions(Collection $options, array $excludedIds): ?Collection
    {
        if ($options->isEmpty() || $excludedIds === []) {
            return $options;
        }

        $isAvailable = fn (ServiceOption $option): bool => ! in_array((int) $option->id, $excludedIds, true);
        if (! self::baseOptions($options)->contains($isAvailable)) {
            return null;
        }

        return $options->filter($isAvailable)->values();
    }

    /**
     * Variantes a esconder no booking: nenhuma técnica visível que faça o serviço as faz.
     * Com $onlyAgentId, só conta essa técnica.
     *
     * @return list<int>
     */
    public static function hiddenInBooking(int $storeId, ?int $onlyAgentId = null): array
    {
        $agentIds = Agent::query()
            ->where('store_id', $storeId)
            ->where('status', Agent::STATUS_ACTIVE)
            ->where('visible_in_booking', true)
            ->when($onlyAgentId !== null && $onlyAgentId > 0, fn ($q) => $q->whereKey($onlyAgentId))
            ->whereHas('user', fn ($q) => $q->eligibleForPublicBooking())
            ->pluck('id')
            ->all();

        $excluders = [];
        foreach (self::excludedByAgent($agentIds) as $agentId => $optionIds) {
            foreach ($optionIds as $optionId) {
                $excluders[$optionId][$agentId] = true;
            }
        }
        if ($excluders === []) {
            return [];
        }

        $serviceByOption = DB::table('service_options')->whereIn('id', array_keys($excluders))->pluck('service_id', 'id');
        $agentsByService = DB::table('agent_service')
            ->whereIn('agent_id', $agentIds)
            ->whereIn('service_id', $serviceByOption->unique()->values())
            ->get(['agent_id', 'service_id'])
            ->groupBy('service_id');

        $hidden = [];
        foreach ($excluders as $optionId => $agents) {
            $serviceAgents = $agentsByService->get($serviceByOption[$optionId] ?? 0);
            if ($serviceAgents !== null && $serviceAgents->every(fn ($row): bool => isset($agents[(int) $row->agent_id]))) {
                $hidden[] = (int) $optionId;
            }
        }

        return $hidden;
    }

    /**
     * Retira do catálogo do booking as variantes escondidas, os serviços que ficam sem variante base
     * e as categorias que ficam vazias.
     *
     * @param  Collection<int, \App\Models\Category>  $categories  com services.options carregados
     * @return Collection<int, \App\Models\Category>
     */
    public static function applyToBookingCatalog(Collection $categories, int $storeId, ?int $onlyAgentId = null): Collection
    {
        $hidden = self::hiddenInBooking($storeId, $onlyAgentId);
        if ($hidden === []) {
            return $categories;
        }

        return $categories
            ->each(function ($category) use ($hidden): void {
                $category->setRelation('services', $category->services
                    ->filter(function (Service $service) use ($hidden): bool {
                        $available = self::availableOptions($service->options, $hidden);
                        if ($available === null) {
                            return false;
                        }
                        $service->setRelation('options', $available);

                        return true;
                    })
                    ->values());
            })
            ->filter(fn ($category): bool => $category->services->isNotEmpty())
            ->values();
    }

    /**
     * Guarda as variantes marcadas para as técnicas indicadas. Só mexe nas variantes e técnicas recebidas.
     *
     * @param  array<int, list<int>>  $selectedAgentsByOption  service_option_id → técnicas que a fazem
     * @param  list<int>  $agentIds
     */
    public static function replaceSelections(array $selectedAgentsByOption, array $agentIds): void
    {
        $agentIds = self::intList($agentIds);
        $optionIds = self::intList(array_keys($selectedAgentsByOption));
        if ($agentIds === [] || $optionIds === []) {
            return;
        }

        $now = now();
        $rows = [];
        foreach ($selectedAgentsByOption as $optionId => $selected) {
            foreach (array_diff($agentIds, self::intList($selected)) as $agentId) {
                $rows[] = [
                    'agent_id' => $agentId,
                    'service_option_id' => (int) $optionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table(self::TABLE)->whereIn('agent_id', $agentIds)->whereIn('service_option_id', $optionIds)->delete();
        foreach (array_chunk($rows, 400) as $chunk) {
            DB::table(self::TABLE)->insertOrIgnore($chunk);
        }
    }

    /**
     * A técnica deixou de fazer estes serviços: se os voltar a receber, começa com todas as variantes.
     *
     * @param  list<int>  $agentIds
     * @param  list<int>  $serviceIds
     */
    public static function forget(array $agentIds, array $serviceIds): void
    {
        $agentIds = self::intList($agentIds);
        $serviceIds = self::intList($serviceIds);
        if ($agentIds === [] || $serviceIds === []) {
            return;
        }

        DB::table(self::TABLE)
            ->whereIn('agent_id', $agentIds)
            ->whereIn('service_option_id', DB::table('service_options')->whereIn('service_id', $serviceIds)->select('id'))
            ->delete();
    }

    /**
     * @param  array<int|string, mixed>  $ids
     * @return list<int>
     */
    private static function intList(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            fn (int $id): bool => $id > 0,
        )));
    }
}
