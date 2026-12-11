<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Prova da aceitação dos Termos e da Política em cada marcação online: versão aceite, data/hora e IP.
     * No pagamento, a aceitação fica primeiro no Booking (antes de a cliente pagar) e passa para a marcação ao concluir.
     */
    public function up(): void
    {
        foreach (['bookings', 'calendar_events'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->timestamp('legal_accepted_at')->nullable();
                $table->string('legal_accepted_ip', 45)->nullable();
                $table->foreignId('legal_terms_document_id')->nullable()->constrained('legal_documents')->nullOnDelete();
                $table->foreignId('legal_privacy_document_id')->nullable()->constrained('legal_documents')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['bookings', 'calendar_events'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('legal_terms_document_id');
                $table->dropConstrainedForeignId('legal_privacy_document_id');
                $table->dropColumn(['legal_accepted_at', 'legal_accepted_ip']);
            });
        }
    }
};
