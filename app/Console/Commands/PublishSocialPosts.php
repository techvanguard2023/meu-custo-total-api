<?php

namespace App\Console\Commands;

use App\Services\Social\SocialPublisher;
use Illuminate\Console\Command;

/** Publica nas redes sociais os posts que chegaram no horário (a cada minuto). */
class PublishSocialPosts extends Command
{
    protected $signature = 'social:publish';

    protected $description = 'Publica no Instagram os posts agendados que chegaram no horário';

    public function handle(SocialPublisher $publisher): int
    {
        $count = $publisher->run();
        if ($count > 0) {
            $this->info("{$count} post(s) publicado(s).");
        }

        return self::SUCCESS;
    }
}
