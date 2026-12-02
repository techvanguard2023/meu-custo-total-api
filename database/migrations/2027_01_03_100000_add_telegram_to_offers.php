<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telegram como segunda opção ao WhatsApp (Fase 1: ofertas). A loja cria o bot dela no @BotFather e cola a chave;
 * os grupos e canais onde o bot é administrador viram destino das ofertas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->text('telegram_bot_token')->nullable();
            $table->unsignedBigInteger('telegram_bot_id')->nullable();
            $table->string('telegram_bot_username')->nullable();
            $table->string('telegram_bot_name')->nullable();
            // getUpdates: até onde já lemos (o Telegram guarda as atualizações por 24h)
            $table->bigInteger('telegram_updates_offset')->nullable();
        });

        // Grupos e canais em que o bot da loja está (ou esteve): de onde a loja escolhe o destino das ofertas
        Schema::create('telegram_chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('chat_id');
            $table->string('type', 20); // group, supergroup, channel
            $table->string('title')->nullable();
            $table->string('username')->nullable();
            // administrator, member, left, kicked
            $table->string('bot_status', 20)->default('member');
            $table->boolean('can_post')->default(false);
            $table->timestamps();
            $table->unique(['company_id', 'chat_id']);
        });

        Schema::table('offer_series', function (Blueprint $table) {
            $table->string('platform', 20)->default('whatsapp')->after('company_id');
        });
    }

    public function down(): void
    {
        Schema::table('offer_series', fn (Blueprint $table) => $table->dropColumn('platform'));
        Schema::dropIfExists('telegram_chats');
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['telegram_bot_token', 'telegram_bot_id', 'telegram_bot_username', 'telegram_bot_name', 'telegram_updates_offset']);
        });
    }
};
