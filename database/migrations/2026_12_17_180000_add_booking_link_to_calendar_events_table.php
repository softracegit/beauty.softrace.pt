<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link por onde a cliente chegou ao booking: `geral` ou `tecnica` (e de que técnica).
     * Null = sem registo: marcações anteriores a esta coluna e as que não vêm do booking. Não preencher as antigas.
     */
    public function up(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->string('booking_link', 10)->nullable()->after('marcacao_source');
            $table->foreignId('booking_link_agent_id')->nullable()->after('booking_link')
                ->constrained('agents')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('booking_link_agent_id');
        });
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropColumn('booking_link');
        });
    }
};
