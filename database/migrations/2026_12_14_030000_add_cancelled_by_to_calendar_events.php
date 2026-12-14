<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cancelamento na Agenda: quem cancelou (cliente / loja) e se a receção corrigiu o «avisou dentro do prazo»
     * (a cliente avisou a tempo, mas o cancelamento só foi registado depois). Quem corrigiu fica no histórico.
     */
    public function up(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->string('cancelled_by', 16)->nullable();
            $table->boolean('notice_overridden')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropColumn(['cancelled_by', 'notice_overridden']);
        });
    }
};
