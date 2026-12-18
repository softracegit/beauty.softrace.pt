<?php

use App\Support\MarcacaoTerminalReasons;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Onde foi feito o cancelamento: `agenda` (receção), `conta` (área de cliente do booking) ou `sms` (link do SMS/email).
     * Nas antigas só se preenche quando não há dúvida; o resto fica null («Sem registo»).
     */
    public function up(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->string('cancellation_channel', 12)->nullable()->after('cancelled_by');
        });

        $canceladas = fn () => DB::table('calendar_events')->where('status', 'cancelado')->whereNull('cancellation_channel');
        // Textos automáticos do booking (cancelou sem escrever motivo).
        foreach (MarcacaoTerminalReasons::ONLINE_SEM_MOTIVO as $texto) {
            $canal = str_contains(mb_strtolower($texto), 'sms') ? 'sms' : 'conta';
            $canceladas()->where('cancellation_reason', $texto)->update(['cancellation_channel' => $canal]);
        }
        // Agenda: motivo da lista das Definições, «loja» ou prazo corrigido pela receção (só a agenda grava estes).
        $canceladas()->where(fn ($q) => $q->whereNotNull('terminal_reason_id')
            ->orWhere('cancelled_by', 'loja')
            ->orWhere('notice_overridden', true))
            ->update(['cancellation_channel' => 'agenda']);
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropColumn('cancellation_channel');
        });
    }
};
