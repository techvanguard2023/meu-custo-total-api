<?php

namespace App\Console\Commands;

use App\Services\Social\SocialMetrics;
use Illuminate\Console\Command;

/** Atualiza os números (alcance, curtidas, comentários...) dos posts publicados nas redes sociais. */
class RefreshSocialMetrics extends Command
{
    protected $signature = 'social:metrics';

    protected $description = 'Atualiza os números dos posts publicados no Instagram e no Facebook';

    public function handle(SocialMetrics $metrics): int
    {
        $total = $metrics->run();
        if ($total > 0) {
            $this->info("{$total} post(s) atualizado(s).");
        }

        return self::SUCCESS;
    }
}
