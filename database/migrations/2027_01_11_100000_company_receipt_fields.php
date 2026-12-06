<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dados do emitente no recibo de pagamento (Configurações → Recibo de pagamento). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('receipt_tax_id', 20)->nullable()->after('phone');
            $table->string('receipt_address', 255)->nullable()->after('receipt_tax_id');
            $table->string('receipt_city', 120)->nullable()->after('receipt_address');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['receipt_tax_id', 'receipt_address', 'receipt_city']);
        });
    }
};
