<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carrinho abandonado: o carrinho do catálogo (que antes só vivia no navegador do cliente) é guardado enquanto o
 * cliente monta o pedido. Quem não envia vira "abandonado" e pode receber um lembrete pelo WhatsApp da loja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // Identificador aleatório gerado no navegador (também vai no link do lembrete pra abrir o mesmo carrinho)
            $table->string('cart_key', 40);
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 60)->nullable();
            $table->string('phone', 20)->nullable();
            $table->json('items');
            $table->unsignedInteger('item_count')->default(0);
            $table->decimal('total', 12, 2)->default(0);
            // active: ainda no carrinho | sent: o cliente enviou o pedido pelo WhatsApp
            $table->string('status', 10)->default('active');
            $table->timestamp('last_activity_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            // manual: a loja chamou pela tela | auto: lembrete automático
            $table->string('reminded_by', 10)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'cart_key']);
            $table->index(['company_id', 'status', 'last_activity_at']);
        });

        Schema::table('settings', function (Blueprint $table) {
            $table->boolean('abandoned_cart_reminder')->default(false);
            $table->unsignedSmallInteger('abandoned_cart_hours')->default(2);
            $table->text('abandoned_cart_message')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_carts');
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn(['abandoned_cart_reminder', 'abandoned_cart_hours', 'abandoned_cart_message']);
        });
    }
};
