<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registo de contactos feitos a clientes (ex.: "Clientes a recuperar" no dashboard Clientes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 20); // telefone, whatsapp, sms, presencial, email
            $table->string('reason', 30)->nullable(); // em_risco, sem_proxima
            $table->string('note', 500)->nullable();
            $table->timestamp('contacted_at');
            $table->timestamps();

            $table->index(['client_id', 'contacted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_contacts');
    }
};
