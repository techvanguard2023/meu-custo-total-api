<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Como a opção cobra: "unit" = soma ao preço de cada unidade (como sempre foi); "order" = uma vez no pedido
     * (ex: criação da arte), que vira uma linha própria no pedido (QuoteItem::TYPE_FEE).
     */
    public function up(): void
    {
        Schema::table('product_options', function (Blueprint $table) {
            $table->string('charge', 10)->default('unit')->after('cost_delta');
        });
    }

    public function down(): void
    {
        Schema::table('product_options', function (Blueprint $table) {
            $table->dropColumn('charge');
        });
    }
};
