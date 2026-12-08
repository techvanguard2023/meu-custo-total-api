<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quem viu cada comunicado (área admin → Comunicados): uma linha por loja. seen_at = o aviso apareceu pela 1ª vez
     * na tela de alguém da loja; dismissed_at = fechou; clicked_at = clicou no link. "Entrar como" não grava.
     */
    public function up(): void
    {
        Schema::create('platform_announcement_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained('platform_announcements')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // Quem viu primeiro na loja
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('seen_at');
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('clicked_at')->nullable();
            $table->unique(['announcement_id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_announcement_views');
    }
};
