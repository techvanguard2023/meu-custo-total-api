<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telegram, fase 3: avisos ao cliente. O cliente liga o Telegram dele ao telefone que usa na loja (pelo "Meus pedidos"
 * ou pelo convite da loja) e passa a receber lá, pelo bot da plataforma, os mesmos avisos que saem no WhatsApp.
 * A chave é o telefone normalizado (Customer::phoneKey), igual ao login do "Meus pedidos": vale para cadastros
 * duplicados do mesmo número e para o carrinho abandonado (que só tem o telefone).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_customer_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('phone_key', 20);
            $table->bigInteger('chat_id');
            // Nome da pessoa no Telegram (só pra loja reconhecer)
            $table->string('name')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'phone_key']);
            $table->index('chat_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_customer_links');
    }
};
