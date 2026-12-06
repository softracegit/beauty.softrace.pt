<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Variantes retiradas de um serviço mas que já têm marcações ficam arquivadas em vez de apagadas.
     */
    public function up(): void
    {
        Schema::table('service_options', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('type')
                ->comment('Variante retirada do serviço: fora do booking e de novas marcações; mantém-se nas marcações que já a têm');
        });
    }

    public function down(): void
    {
        Schema::table('service_options', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
