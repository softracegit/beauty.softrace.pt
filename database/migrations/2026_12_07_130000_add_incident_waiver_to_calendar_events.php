<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Revisão humana (Política de Privacidade, sec. 10): uma falta ou cancelamento tardio marcado como
     * «não conta» deixa de contar para as regras do pré-pagamento.
     */
    public function up(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->timestamp('incident_waived_at')->nullable();
            $table->string('incident_waived_reason', 255)->nullable();
            $table->foreignId('incident_waived_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('incident_waived_by_user_id');
            $table->dropColumn(['incident_waived_at', 'incident_waived_reason']);
        });
    }
};
