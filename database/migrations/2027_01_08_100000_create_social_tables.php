<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Redes sociais (fase 1: Instagram): a conta conectada de cada loja e os posts que o sistema publica nela,
 * na hora ou agendados (o comando social:publish publica os que chegaram no horário).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('network', 20); // instagram | facebook
            $table->string('external_id', 64); // id da conta na Meta
            $table->string('username')->nullable();
            $table->string('name')->nullable();
            $table->text('picture_url')->nullable();
            $table->text('access_token'); // criptografado (cast encrypted)
            $table->timestamp('token_expires_at')->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('connected_at')->nullable();
            // Acesso perdido (token vencido ou retirado no Instagram): a loja precisa conectar de novo
            $table->timestamp('revoked_at')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'network']);
            $table->index(['network', 'external_id']);
        });

        Schema::create('social_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('network', 20);
            $table->string('type', 20)->default('feed'); // feed (fase 1) | story | carousel
            $table->text('caption')->nullable();
            $table->json('media'); // caminhos no disco public (JPEG já no formato aceito)
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('scheduled_at');
            $table->string('status', 20)->default('scheduled'); // scheduled | publishing | published | failed
            $table->string('container_id', 64)->nullable();
            $table->string('external_id', 64)->nullable();
            $table->text('permalink')->nullable();
            $table->string('error', 300)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
            $table->index(['company_id', 'status', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
        Schema::dropIfExists('social_accounts');
    }
};
