<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Momento em que a cliente carregou em pagar: a partir daqui a agenda não pode marcar por cima. */
    public function up(): void
    {
        Schema::table('booking_slot_holds', function (Blueprint $table) {
            $table->dateTime('payment_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_slot_holds', function (Blueprint $table) {
            $table->dropColumn('payment_started_at');
        });
    }
};
