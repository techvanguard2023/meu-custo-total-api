<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Assinatura do lojista no recibo de pagamento (desenhada na tela ou enviada como imagem). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('receipt_signature_path')->nullable()->after('receipt_city');
            $table->boolean('receipt_signature_enabled')->default(true)->after('receipt_signature_path');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['receipt_signature_path', 'receipt_signature_enabled']);
        });
    }
};
