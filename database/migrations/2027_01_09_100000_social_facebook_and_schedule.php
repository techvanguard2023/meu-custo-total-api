<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Redes sociais, fase 3: Página do Facebook (o id de quem conectou, para o aviso de "acesso retirado" da Meta),
 * de onde veio cada post (manual ou postagem automática) e a agenda da postagem automática.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_accounts', function (Blueprint $table) {
            // Facebook: a conta é a Página; aqui fica o id da pessoa que conectou (o aviso da Meta vem com ele)
            $table->string('owner_external_id', 64)->nullable()->after('external_id');
            $table->index(['network', 'owner_external_id']);
        });

        Schema::table('social_posts', function (Blueprint $table) {
            $table->string('origin', 20)->default('manual')->after('product_id'); // manual | auto
        });

        Schema::create('social_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->json('days');
            $table->json('times');
            $table->string('type', 10)->default('feed'); // feed | story | both
            $table->json('networks');
            $table->boolean('only_in_stock')->default(true);
            $table->boolean('ai_caption')->default(false);
            $table->string('last_slot', 20)->nullable();
            // Quem salvou: os posts automáticos saem em nome dessa pessoa
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_schedules');
        Schema::table('social_posts', fn (Blueprint $table) => $table->dropColumn('origin'));
        Schema::table('social_accounts', function (Blueprint $table) {
            $table->dropIndex(['network', 'owner_external_id']);
            $table->dropColumn('owner_external_id');
        });
    }
};
