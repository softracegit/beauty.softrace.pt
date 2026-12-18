<?php

use App\Models\TerminalReason;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Motivos de cancelamento e falta geridos nas Definições (por organização), com a regra de cada um.
     * A marcação guarda o texto da altura (`cancellation_reason`) e o motivo (`terminal_reason_id`).
     */
    public function up(): void
    {
        Schema::create('terminal_reasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16)->comment('cancelado, faltou');
            $table->string('name', 120);
            $table->boolean('never_counts_as_incident')->default(false)->comment('Cancelamento: nunca conta como falta e devolve o pré-pagamento');
            $table->boolean('is_correction')->default(false)->comment('Acerto da agenda: à parte nos dashboards');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['organization_id', 'status', 'name']);
        });

        Schema::table('calendar_events', function (Blueprint $table) {
            $table->foreignId('terminal_reason_id')->nullable()->after('cancellation_reason')
                ->constrained('terminal_reasons')->nullOnDelete();
        });

        // Motivos predefinidos em todas as organizações e ligação das marcações antigas com o mesmo texto.
        foreach (DB::table('organizations')->pluck('id') as $orgId) {
            TerminalReason::ensureDefaultsForOrganization((int) $orgId);
            $storeIds = DB::table('stores')->where('organization_id', $orgId)->pluck('id')->all();
            if ($storeIds === []) {
                continue;
            }
            foreach (TerminalReason::query()->where('organization_id', $orgId)->get() as $reason) {
                DB::table('calendar_events')
                    ->whereIn('store_id', $storeIds)
                    ->where('status', $reason->status)
                    ->where('cancellation_reason', $reason->name)
                    ->whereNull('terminal_reason_id')
                    ->update(['terminal_reason_id' => $reason->id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('terminal_reason_id');
        });
        Schema::dropIfExists('terminal_reasons');
    }
};
