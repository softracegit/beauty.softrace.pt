<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** «Este artigo foi útil?»: um voto por pessoa e artigo (votar outra vez substitui o anterior). */
    public function up(): void
    {
        Schema::create('help_article_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('article', 120); // chave do índice: <tema>/<artigo>
            $table->boolean('useful');
            $table->string('comment', 500)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'article']);
            $table->index('article');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_article_votes');
    }
};
