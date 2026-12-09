<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Onde a coleção aparece: 'all' (catálogo e Caixa, como sempre foi), 'catalog'
 * (só no catálogo público) ou 'cashier' (só como filtro no Caixa, ex: "Balcão",
 * "Mais vendidos da feira"). O interruptor `active` continua valendo para os dois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_collections', function (Blueprint $table) {
            $table->string('channel', 10)->default('all')->after('active');
        });
    }

    public function down(): void
    {
        Schema::table('product_collections', function (Blueprint $table) {
            $table->dropColumn('channel');
        });
    }
};
