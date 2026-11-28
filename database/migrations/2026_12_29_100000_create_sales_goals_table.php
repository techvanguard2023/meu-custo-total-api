<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Metas de vendas: uma por mês (faturamento obrigatório; lucro e número de vendas opcionais). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->char('month', 7); // YYYY-MM
            $table->decimal('revenue_goal', 12, 2);
            $table->decimal('profit_goal', 12, 2)->nullable();
            $table->unsignedInteger('orders_goal')->nullable();
            // Aviso no WhatsApp da loja quando bate a meta (uma vez por mês)
            $table->timestamp('reached_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_goals');
    }
};
