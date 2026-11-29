<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Histórico da loja (Ajustes → Histórico, só o dono): quem mudou preço, cancelou venda, mexeu no estoque... Nome e perfil
 * de quem fez ficam gravados na hora (o registro continua legível se a pessoa sair da equipe).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name', 120)->nullable();
            $table->string('user_role', 20)->nullable();
            // Ação feita pelo suporte no "Entrar como" (id do admin da plataforma)
            $table->unsignedBigInteger('impersonated_by')->nullable();
            $table->string('action', 50);
            $table->string('subject_type', 30)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label', 160)->nullable();
            // {"campo": [antes, depois]}
            $table->json('changes')->nullable();
            // detalhes extras (motivo, valor, quantidade...)
            $table->json('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'created_at']);
            $table->index(['company_id', 'subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
