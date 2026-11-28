<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fluxo de caixa: despesas e receitas lançadas pela loja (contas a pagar, compras, aluguel, aporte...). Os
 * recebimentos das vendas não ficam aqui — vêm de quote_payments. Recorrente e parcelado viram uma linha por mês,
 * ligadas pelo series_id. Em settings, o saldo inicial do caixa (e a data a partir da qual ele vale).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10); // expense | income
            $table->string('category', 30);
            $table->string('description', 120);
            $table->decimal('amount', 12, 2);
            $table->date('due_date');
            $table->date('paid_on')->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('supplier', 80)->nullable();
            $table->string('notes', 500)->nullable();
            $table->uuid('series_id')->nullable()->index();
            $table->unsignedSmallInteger('installment')->nullable();
            $table->unsignedSmallInteger('installments')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'due_date']);
            $table->index(['company_id', 'paid_on']);
        });

        Schema::table('settings', function (Blueprint $table) {
            $table->decimal('cash_opening_balance', 12, 2)->nullable();
            $table->date('cash_opening_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn(['cash_opening_balance', 'cash_opening_date']);
        });
        Schema::dropIfExists('cash_entries');
    }
};
