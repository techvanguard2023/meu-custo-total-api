<?php

namespace App\Console\Commands;

use App\Services\Social\InstagramAccounts;
use Illuminate\Console\Command;

/** Renova os acessos do Instagram que vencem nos próximos dias (valem 60; renovar dá mais 60). */
class RefreshSocialTokens extends Command
{
    protected $signature = 'social:refresh-tokens';

    protected $description = 'Renova os tokens do Instagram perto de vencer';

    public function handle(InstagramAccounts $accounts): int
    {
        $this->info($accounts->refreshDue().' conta(s) verificada(s).');

        return self::SUCCESS;
    }
}
