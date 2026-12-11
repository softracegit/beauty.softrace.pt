<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Termos, Política de Privacidade e Política de Cookies de cada organização (Markdown, com versões).
     * Uma linha por versão publicada; o rascunho é a linha sem `published_at`.
     */
    public function up(): void
    {
        Schema::create('legal_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('type', 20)->comment('terms | privacy | cookies');
            $table->unsignedInteger('version')->nullable()->comment('1, 2, 3… ao publicar; null no rascunho');
            $table->longText('content')->comment('Markdown');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'type', 'published_at']);
            $table->unique(['organization_id', 'type', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_documents');
    }
};
