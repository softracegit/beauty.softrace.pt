<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Apaga tudo o que o DashboardTestDataSeeder criou (em todas as lojas):
 *
 *   php artisan db:seed --class=DashboardTestDataCleanupSeeder
 *
 * Identifica os dados pelas marcas do seeder: emails @seed.local, faturas "SEED/…"
 * e marcações com a descrição "[seed-dashboard]". Nunca corre em produção.
 */
class DashboardTestDataCleanupSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('DashboardTestDataCleanupSeeder não corre em produção.');

            return;
        }

        $domain = '%@'.DashboardTestDataSeeder::EMAIL_DOMAIN;

        DB::transaction(function () use ($domain): void {
            $saleIds = DB::table('sales')->where('numero_fatura', 'like', DashboardTestDataSeeder::INVOICE_PREFIX.'%')->pluck('id');
            foreach ($saleIds->chunk(1000) as $chunk) {
                DB::table('sale_items')->whereIn('sale_id', $chunk)->delete();
                DB::table('sales')->whereIn('id', $chunk)->delete();
            }

            $eventIds = DB::table('calendar_events')->where('description', DashboardTestDataSeeder::MARKER)->pluck('id');
            foreach ($eventIds->chunk(1000) as $chunk) {
                DB::table('calendar_event_services')->whereIn('calendar_event_id', $chunk)->delete();
                DB::table('calendar_events')->whereIn('id', $chunk)->delete();
            }

            DB::table('clients')->where('email', 'like', $domain)->delete();

            $userIds = DB::table('users')->where('email', 'like', $domain)->pluck('id');
            $agentIds = DB::table('agents')->whereIn('user_id', $userIds)->pluck('id');
            DB::table('agent_commission_periods')->whereIn('agent_id', $agentIds)->delete();
            DB::table('agents')->whereIn('id', $agentIds)->delete();
            DB::table('store_user')->whereIn('user_id', $userIds)->delete();
            DB::table('users')->whereIn('id', $userIds)->delete();

            $this->command?->info(sprintf(
                'Apagados: %d marcações, %d faturas, %d técnicas e os clientes de teste.',
                $eventIds->count(), $saleIds->count(), $userIds->count()
            ));
        });
    }
}
