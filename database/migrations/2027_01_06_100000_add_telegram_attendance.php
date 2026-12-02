<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telegram, fase 5: atendimento pelo bot da loja, com o mesmo fluxo do n8n do WhatsApp (ver TelegramAttendance).
 *  - companies: atendimento ligado + segredo do webhook do bot da loja (o Telegram manda no cabeçalho);
 *  - telegram_bot_contacts: quem conversa com o bot da loja e o telefone que compartilhou (é pelo telefone que o
 *    fluxo acha pedidos, cashback e atendimento humano, igual no WhatsApp).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('telegram_bot_attendance')->default(false);
            $table->string('telegram_webhook_secret', 64)->nullable();
        });

        Schema::create('telegram_bot_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('chat_id');
            $table->string('phone', 30);
            $table->string('name')->nullable();
            $table->string('username')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'chat_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bot_contacts');
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['telegram_bot_attendance', 'telegram_webhook_secret']);
        });
    }
};
