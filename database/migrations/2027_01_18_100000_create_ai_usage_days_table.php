<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Uso da IA por loja e por dia (respostas do bot, conversas e textos gerados). Ver App\Services\AiUsage. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->date('date')->index();
            $table->unsignedInteger('bot_replies')->default(0);
            $table->unsignedInteger('bot_conversations')->default(0);
            $table->unsignedInteger('texts')->default(0);
            $table->unique(['company_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_days');
    }
};
