<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cupom não fiscal do Caixa: largura da bobina, rodapé, QR Code do catálogo e imprimir e enviar pelo WhatsApp sozinho ao vender. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedTinyInteger('slip_paper_width')->default(80)->after('receipt_signer_tax_id');
            $table->string('slip_footer', 200)->nullable()->after('slip_paper_width');
            $table->boolean('slip_show_qr')->default(false)->after('slip_footer');
            $table->boolean('slip_auto_print')->default(false)->after('slip_show_qr');
            $table->boolean('slip_auto_send')->default(false)->after('slip_auto_print');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['slip_paper_width', 'slip_footer', 'slip_show_qr', 'slip_auto_print', 'slip_auto_send']);
        });
    }
};
