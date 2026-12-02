<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telegram, fase 2: avisos da loja para o dono pelo bot da plataforma (pedido novo, estoque baixo, meta, arte,
 * atendimento humano). O dono toca no link, aperta "Iniciar" no Telegram e a conversa fica ligada à loja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->bigInteger('telegram_alerts_chat_id')->nullable();
            $table->string('telegram_alerts_name')->nullable();
            $table->timestamp('telegram_alerts_linked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['telegram_alerts_chat_id', 'telegram_alerts_name', 'telegram_alerts_linked_at']);
        });
    }
};
