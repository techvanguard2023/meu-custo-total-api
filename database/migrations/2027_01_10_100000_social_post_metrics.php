<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Números dos posts publicados (alcance, curtidas, comentários...), atualizados pelo social:metrics. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_posts', function (Blueprint $table) {
            $table->json('metrics')->nullable()->after('permalink');
            $table->timestamp('metrics_at')->nullable()->after('metrics');
            $table->index(['status', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::table('social_posts', function (Blueprint $table) {
            $table->dropIndex(['status', 'published_at']);
            $table->dropColumn(['metrics', 'metrics_at']);
        });
    }
};
