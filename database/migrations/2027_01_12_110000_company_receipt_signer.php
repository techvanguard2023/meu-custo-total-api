<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Quem assina o recibo: a empresa (nome e CPF/CNPJ da loja) ou uma pessoa (nome, cargo e CPF dela). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('receipt_signer_type', 10)->default('company')->after('receipt_signature_enabled');
            $table->string('receipt_signer_name', 120)->nullable()->after('receipt_signer_type');
            $table->string('receipt_signer_role', 80)->nullable()->after('receipt_signer_name');
            $table->string('receipt_signer_tax_id', 11)->nullable()->after('receipt_signer_role');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['receipt_signer_type', 'receipt_signer_name', 'receipt_signer_role', 'receipt_signer_tax_id']);
        });
    }
};
