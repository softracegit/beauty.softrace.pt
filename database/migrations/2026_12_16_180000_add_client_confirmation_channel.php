<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Canal (SMS ou email) por onde a cliente confirmou a marcação.
     * Links e confirmações anteriores ficam a null: «sem canal registado».
     */
    public function up(): void
    {
        Schema::table('booking_sms_action_links', function (Blueprint $table) {
            $table->string('channel', 10)->nullable()->after('calendar_event_id');
        });

        Schema::table('calendar_events', function (Blueprint $table) {
            $table->string('client_confirmed_channel', 10)->nullable()->after('booking_email_same_day_failed_at');
            $table->timestamp('client_confirmed_at')->nullable()->after('client_confirmed_channel');
        });
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropColumn(['client_confirmed_channel', 'client_confirmed_at']);
        });

        Schema::table('booking_sms_action_links', function (Blueprint $table) {
            $table->dropColumn('channel');
        });
    }
};
