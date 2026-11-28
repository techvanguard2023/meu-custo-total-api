<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estoque mínimo dos produtos (e de cada variação): chegou no mínimo, o produto entra em "Repor estoque" e a loja
 * recebe um aviso no WhatsApp (uma vez, até repor). Em branco = sem alerta.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['products', 'product_variations'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->unsignedInteger('min_stock')->nullable();
                $table->timestamp('low_stock_notified_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['products', 'product_variations'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn(['min_stock', 'low_stock_notified_at']);
            });
        }
    }
};
