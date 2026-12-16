<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Variantes que uma técnica NÃO faz, dentro dos serviços que faz.
     * Sem linhas = faz todas (incluindo as que forem criadas mais tarde), por isso não há dados a preencher.
     */
    public function up(): void
    {
        Schema::create('agent_service_option_exclusions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            $table->foreignId('service_option_id')->constrained('service_options')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['agent_id', 'service_option_id'], 'agent_option_exclusions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_service_option_exclusions');
    }
};
