<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StoreDataSqlExporter
{
    private int $storeId;

    private string $mode;

    /** @var array<string, list<int>> */
    private array $idSets = [];

    public function __construct(int $storeId = 1, string $mode = StoreDataSqlPurger::MODE_DATA)
    {
        $this->storeId = $storeId;
        $this->mode = $mode;
    }

    public function export(bool $withoutOrgStore = false): string
    {
        $this->collectIdSets();

        $lines = [];
        $lines[] = '-- Export loja store_id='.$this->storeId.' gerado em '.now()->toDateTimeString();
        $lines[] = '-- Modo: '.$this->mode;
        $lines[] = 'SET @store_id := '.$this->storeId.';';
        $lines[] = 'SET NAMES utf8mb4;';
        $lines[] = 'SET FOREIGN_KEY_CHECKS=0;';
        $lines[] = '';

        $order = $this->exportOrder();
        if ($withoutOrgStore) {
            $order = array_values(array_filter($order, fn (string $t) => ! in_array($t, ['organizations', 'stores'], true)));
        }

        foreach ($order as $table) {
            $chunk = match ($table) {
                'agents' => $this->dumpAgentsTable(),
                'client_client_tag' => $this->dumpClientClientTagTable(),
                default => $this->dumpTable($table),
            };
            if ($chunk !== '') {
                $lines[] = $chunk;
                $lines[] = '';
            }
        }

        if ($this->mode === StoreDataSqlPurger::MODE_DATA) {
            $serviceRemap = $this->dumpServiceIdRemapSql();
            if ($serviceRemap !== '') {
                $lines[] = $serviceRemap;
                $lines[] = '';
            }
        }

        $userRemap = $this->dumpCalendarUserIdRemapSql();
        if ($userRemap !== '') {
            $lines[] = $userRemap;
            $lines[] = '';
        }

        $lines[] = 'SET FOREIGN_KEY_CHECKS=1;';

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function exportOrder(): array
    {
        // Catálogo (categories/services/fees/extras) é da organização — não exportar com a loja.
        $data = [
            'clients',
            'client_client_tag',
            'calendar_events',
            'calendar_event_services',
            'calendar_event_service_extras',
            'sales',
            'sale_items',
            'sale_calendar_events',
            'client_wallet_transactions',
            'bookings',
            'zappy_import_refs',
            'cash_register_sessions',
        ];

        $storeTeam = [
            'organizations',
            'stores',
            'agents',
            'agent_service',
            'agent_service_extra',
            'agent_service_option_exclusions',
            'personal_time_types',
            'crm_settings',
        ];

        return match ($this->mode) {
            StoreDataSqlPurger::MODE_FULL => array_merge($storeTeam, $data),
            // MODE_CATALOG: dados + pivots agent_service (sem entidades de catálogo)
            StoreDataSqlPurger::MODE_CATALOG => array_merge(['agent_service', 'agent_service_extra', 'agent_service_option_exclusions'], $data),
            default => $data,
        };
    }

    private function collectIdSets(): void
    {
        $storeId = $this->storeId;

        $orgId = (int) (DB::table('stores')->where('id', $storeId)->value('organization_id') ?? 0);
        $this->idSets['organizations'] = $orgId > 0 ? [$orgId] : [];
        $this->idSets['stores'] = [$storeId];

        $this->idSets['agents'] = $this->pluckIds('agents', 'store_id', $storeId);
        $this->idSets['personal_time_types'] = $orgId > 0
            ? $this->pluckIds('personal_time_types', 'organization_id', $orgId)
            : [];
        $this->idSets['clients'] = $this->pluckIds('clients', 'store_id', $storeId);
        $this->idSets['calendar_events'] = $this->pluckIds('calendar_events', 'store_id', $storeId);
        $this->idSets['sales'] = $this->pluckIds('sales', 'store_id', $storeId);
        $this->idSets['bookings'] = $this->pluckIds('bookings', 'store_id', $storeId);
        $this->idSets['crm_settings'] = $this->pluckIds('crm_settings', 'store_id', $storeId);
        $this->idSets['zappy_import_refs'] = $this->pluckIds('zappy_import_refs', 'store_id', $storeId);
        $this->idSets['cash_register_sessions'] = $this->pluckIds('cash_register_sessions', 'store_id', $storeId);

        // Serviços usados em marcações/vendas desta loja (para remap por nome no catálogo da org)
        $serviceIdsFromEvents = [];
        if ($this->idSets['calendar_events'] !== [] && Schema::hasTable('calendar_event_services')) {
            $serviceIdsFromEvents = DB::table('calendar_event_services')
                ->whereIn('calendar_event_id', $this->idSets['calendar_events'])
                ->whereNotNull('service_id')
                ->pluck('service_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        $serviceIdsFromSales = [];
        if ($this->idSets['sales'] !== [] && Schema::hasTable('sale_items')) {
            $serviceIdsFromSales = DB::table('sale_items')
                ->whereIn('sale_id', $this->idSets['sales'])
                ->whereNotNull('service_id')
                ->pluck('service_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        $legacyEventServiceIds = [];
        if ($this->idSets['calendar_events'] !== [] && Schema::hasColumn('calendar_events', 'service_id')) {
            $legacyEventServiceIds = DB::table('calendar_events')
                ->whereIn('id', $this->idSets['calendar_events'])
                ->whereNotNull('service_id')
                ->pluck('service_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        $this->idSets['services'] = array_values(array_unique(array_filter(
            array_merge($serviceIdsFromEvents, $serviceIdsFromSales, $legacyEventServiceIds)
        )));

        $this->idSets['agent_service'] = DB::table('agent_service')
            ->whereIn('agent_id', $this->idSets['agents'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->idSets['agent_service_extra'] = Schema::hasTable('agent_service_extra')
            ? DB::table('agent_service_extra')
                ->whereIn('agent_id', $this->idSets['agents'])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $this->idSets['agent_service_option_exclusions'] = Schema::hasTable('agent_service_option_exclusions')
            ? DB::table('agent_service_option_exclusions')
                ->whereIn('agent_id', $this->idSets['agents'])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $this->idSets['calendar_event_services'] = DB::table('calendar_event_services')
            ->whereIn('calendar_event_id', $this->idSets['calendar_events'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->idSets['calendar_event_service_extras'] = DB::table('calendar_event_service_extras')
            ->whereIn('calendar_event_service_id', $this->idSets['calendar_event_services'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->idSets['sale_items'] = DB::table('sale_items')
            ->whereIn('sale_id', $this->idSets['sales'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->idSets['sale_calendar_events'] = DB::table('sale_calendar_events')
            ->whereIn('sale_id', $this->idSets['sales'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->idSets['client_wallet_transactions'] = DB::table('client_wallet_transactions')
            ->where('store_id', $storeId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (Schema::hasTable('client_client_tag') && $this->idSets['clients'] !== []) {
            $this->idSets['client_client_tag'] = DB::table('client_client_tag')
                ->whereIn('client_id', $this->idSets['clients'])
                ->get()
                ->map(fn ($row) => (int) $row->client_id.'-'.(int) $row->client_tag_id)
                ->all();
        } else {
            $this->idSets['client_client_tag'] = [];
        }
    }

    /**
     * @return list<int>
     */
    private function pluckIds(string $table, string $column, int $value): array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return [];
        }

        return DB::table($table)
            ->where($column, $value)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function dumpTable(string $table): string
    {
        if (! Schema::hasTable($table)) {
            return '';
        }

        $ids = $this->idSets[$table] ?? null;
        if ($ids !== null && $ids === []) {
            return '';
        }

        $query = DB::table($table);
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }

        $rows = $query->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return '';
        }

        $columns = Schema::getColumnListing($table);
        $lines = [];
        $lines[] = '-- '.$table.' ('.$rows->count().' linhas)';
        $lines[] = "DELETE FROM `{$table}` WHERE `id` IN (".$rows->pluck('id')->map(fn ($id) => (int) $id)->join(',').');';

        foreach ($rows->chunk(50) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $rowArr = (array) $row;
                $escaped = [];
                foreach ($columns as $col) {
                    $escaped[] = $this->sqlValue($rowArr[$col] ?? null);
                }
                $values[] = '('.implode(', ', $escaped).')';
            }

            $colList = implode(', ', array_map(fn (string $c) => '`'.$c.'`', $columns));
            $lines[] = "INSERT INTO `{$table}` ({$colList}) VALUES\n".implode(",\n", $values).';';
        }

        return implode("\n", $lines);
    }

    private function dumpClientClientTagTable(): string
    {
        if (! Schema::hasTable('client_client_tag')) {
            return '';
        }

        $clientIds = $this->idSets['clients'] ?? [];
        if ($clientIds === []) {
            return '';
        }

        $rows = DB::table('client_client_tag')->whereIn('client_id', $clientIds)->orderBy('client_id')->get();
        if ($rows->isEmpty()) {
            return '';
        }

        $lines = [];
        $lines[] = '-- client_client_tag ('.$rows->count().' linhas)';
        $lines[] = 'DELETE cct FROM `client_client_tag` cct INNER JOIN `clients` c ON c.id = cct.client_id WHERE c.store_id = '.$this->storeId.';';

        foreach ($rows->chunk(100) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $values[] = '('.(int) $row->client_id.', '.(int) $row->client_tag_id.')';
            }
            $lines[] = "INSERT INTO `client_client_tag` (`client_id`, `client_tag_id`) VALUES\n".implode(",\n", $values).';';
        }

        return implode("\n", $lines);
    }

    /**
     * Liga agentes ao user_id do servidor pelo email (evita IDs diferentes entre ambientes).
     */
    private function dumpAgentsTable(): string
    {
        if (! Schema::hasTable('agents')) {
            return '';
        }

        $ids = $this->idSets['agents'] ?? [];
        if ($ids === []) {
            return '';
        }

        $rows = DB::table('agents')->whereIn('id', $ids)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return '';
        }

        $userEmails = DB::table('users')
            ->whereIn('id', $rows->pluck('user_id')->filter()->unique()->all())
            ->pluck('email', 'id');

        $columns = Schema::getColumnListing('agents');
        $lines = [];
        $lines[] = '-- agents ('.$rows->count().' linhas; user_id resolvido por email)';
        $lines[] = "DELETE FROM `agents` WHERE `id` IN (".$rows->pluck('id')->map(fn ($id) => (int) $id)->join(',').');';

        foreach ($rows as $row) {
            $rowArr = (array) $row;
            $email = trim((string) ($userEmails[$rowArr['user_id']] ?? ''));
            if ($email === '') {
                continue;
            }

            $selectParts = [];
            foreach ($columns as $col) {
                if ($col === 'user_id') {
                    $selectParts[] = "(SELECT u.id FROM users u WHERE u.email = ".$this->sqlValue($email)." LIMIT 1)";

                    continue;
                }
                $selectParts[] = $this->sqlValue($rowArr[$col] ?? null);
            }

            $colList = implode(', ', array_map(fn (string $c) => '`'.$c.'`', $columns));
            $lines[] = 'INSERT INTO `agents` ('.$colList.') SELECT '.implode(', ', $selectParts).';';
        }

        return implode("\n", $lines);
    }

    /**
     * Ajusta service_id nas marcações/vendas para o catálogo da organização no servidor (match por nome).
     */
    private function dumpServiceIdRemapSql(): string
    {
        if (! Schema::hasTable('services')) {
            return '';
        }

        $serviceIds = $this->idSets['services'] ?? [];
        if ($serviceIds === []) {
            return '';
        }

        $services = DB::table('services')
            ->whereIn('id', $serviceIds)
            ->orderBy('id')
            ->get(['id', 'name']);

        if ($services->isEmpty()) {
            return '';
        }

        $lines = [
            '-- Remapear service_id local → catálogo da organização no servidor (por nome)',
            'DROP TEMPORARY TABLE IF EXISTS `_zappy_service_id_map`;',
            'CREATE TEMPORARY TABLE `_zappy_service_id_map` (`old_id` INT NOT NULL, `name` VARCHAR(255) NOT NULL, PRIMARY KEY (`old_id`));',
        ];

        $mapValues = [];
        foreach ($services as $service) {
            $mapValues[] = '('.(int) $service->id.', '.$this->sqlValue((string) $service->name).')';
        }

        foreach (array_chunk($mapValues, 50) as $chunk) {
            $lines[] = 'INSERT INTO `_zappy_service_id_map` (`old_id`, `name`) VALUES '.implode(', ', $chunk).';';
        }

        // Match no catálogo da org da loja destino (@store_id), não por services.store_id.
        if (Schema::hasTable('calendar_event_services')) {
            $lines[] = <<<'SQL'
UPDATE calendar_event_services ces
INNER JOIN `_zappy_service_id_map` m ON m.old_id = ces.service_id
INNER JOIN calendar_events ce ON ce.id = ces.calendar_event_id
SET ces.service_id = COALESCE(
    (SELECT s.id FROM services s
     INNER JOIN stores st ON st.organization_id = s.organization_id AND st.id = @store_id
     WHERE s.name = m.name LIMIT 1),
    ces.service_id
)
WHERE ce.store_id = @store_id;
SQL;
        }

        if (Schema::hasTable('sale_items')) {
            $lines[] = <<<'SQL'
UPDATE sale_items si
INNER JOIN `_zappy_service_id_map` m ON m.old_id = si.service_id
INNER JOIN sales sa ON sa.id = si.sale_id
SET si.service_id = COALESCE(
    (SELECT s.id FROM services s
     INNER JOIN stores st ON st.organization_id = s.organization_id AND st.id = @store_id
     WHERE s.name = m.name LIMIT 1),
    si.service_id
)
WHERE sa.store_id = @store_id AND si.service_id IS NOT NULL;
SQL;
        }

        if (Schema::hasTable('calendar_events') && Schema::hasColumn('calendar_events', 'service_id')) {
            $lines[] = <<<'SQL'
UPDATE calendar_events ce
INNER JOIN `_zappy_service_id_map` m ON m.old_id = ce.service_id
SET ce.service_id = COALESCE(
    (SELECT s.id FROM services s
     INNER JOIN stores st ON st.organization_id = s.organization_id AND st.id = @store_id
     WHERE s.name = m.name LIMIT 1),
    ce.service_id
)
WHERE ce.store_id = @store_id AND ce.service_id IS NOT NULL;
SQL;
        }

        $lines[] = 'DROP TEMPORARY TABLE IF EXISTS `_zappy_service_id_map`;';

        return implode("\n", $lines);
    }

    /**
     * Corrige calendar_events.user_id quando os IDs de users diferem entre local e servidor.
     */
    private function dumpCalendarUserIdRemapSql(): string
    {
        if (! Schema::hasTable('calendar_events') || ! Schema::hasTable('agents')) {
            return '';
        }

        $agents = DB::table('agents')
            ->where('store_id', $this->storeId)
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->get();

        if ($agents->isEmpty()) {
            return '';
        }

        $emails = DB::table('users')
            ->whereIn('id', $agents->pluck('user_id')->map(fn ($id) => (int) $id)->all())
            ->pluck('email', 'id');

        $lines = ['-- Remapear colunas da agenda (user_id local → user do servidor por email)'];
        foreach ($agents as $agent) {
            $localUserId = (int) $agent->user_id;
            $email = trim((string) ($emails[$localUserId] ?? ''));
            if ($email === '') {
                continue;
            }

            $lines[] = 'UPDATE calendar_events SET user_id = (SELECT u.id FROM users u WHERE u.email = '
                .$this->sqlValue($email).' LIMIT 1) WHERE store_id = '.$this->storeId.' AND user_id = '.$localUserId.';';
        }

        return implode("\n", $lines);
    }

    public function exportAgentsOnlySql(): string
    {
        $this->collectIdSets();

        $lines = [];
        $lines[] = '-- Agentes da loja store_id='.$this->storeId.' (user_id por email)';
        $lines[] = '-- Gerado em '.now()->toDateTimeString();
        $lines[] = 'SET @store_id := '.$this->storeId.';';
        $lines[] = 'SET NAMES utf8mb4;';
        $lines[] = 'SET FOREIGN_KEY_CHECKS=0;';
        $lines[] = '';

        $agentsSql = $this->dumpAgentsTable();
        if ($agentsSql !== '') {
            $lines[] = $agentsSql;
            $lines[] = '';
        }

        $agentServiceSql = $this->dumpTable('agent_service');
        if ($agentServiceSql !== '') {
            $lines[] = $agentServiceSql;
            $lines[] = '';
        }

        $remapSql = $this->dumpCalendarUserIdRemapSql();
        if ($remapSql !== '') {
            $lines[] = $remapSql;
            $lines[] = '';
        }

        $lines[] = 'SET FOREIGN_KEY_CHECKS=1;';

        return implode("\n", $lines);
    }

    private function sqlValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return "'".$value->format('Y-m-d H:i:s')."'";
        }

        $string = (string) $value;
        $string = str_replace(["\\", "'", "\0", "\n", "\r", "\x1a"], ["\\\\", "\\'", "\\0", "\\n", "\\r", "\\Z"], $string);

        return "'".$string."'";
    }
}
