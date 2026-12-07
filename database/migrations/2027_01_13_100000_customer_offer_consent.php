<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aceite do cliente para entrar nos grupos de ofertas da loja (ver App\Services\OfferConsent): a situação atual fica no
 * cliente e cada mudança vira um registro em offer_consent_events (a prova: quando, por onde, quem e a resposta).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('offer_consent_status', 10)->nullable()->after('promo_opt_out');
            $table->string('offer_consent_source', 20)->nullable()->after('offer_consent_status');
            $table->timestamp('offer_consent_at')->nullable()->after('offer_consent_source');
        });

        Schema::create('offer_consent_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            // Sem chave estrangeira de propósito: o cliente (ou quem registrou) excluído não apaga a prova do aceite, e
            // um "set null" em cascata travava a exclusão da loja inteira. Sai junto só com a loja (company_id).
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('status', 10)->nullable();
            $table->string('source', 20);
            $table->text('evidence')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['company_id', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offer_consent_events');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['offer_consent_status', 'offer_consent_source', 'offer_consent_at']);
        });
    }
};
