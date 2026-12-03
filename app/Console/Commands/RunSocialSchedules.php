<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\SocialSchedule;
use App\Services\Social\SocialScheduler;
use Illuminate\Console\Command;
use Throwable;

/** Postagem automática nas redes sociais: põe na fila o produto da vez nas lojas cujo horário chegou. */
class RunSocialSchedules extends Command
{
    protected $signature = 'social:schedule';

    protected $description = 'Cria os posts da postagem automática nas lojas cujo horário chegou';

    public function handle(SocialScheduler $scheduler): int
    {
        $total = 0;
        $companyIds = SocialSchedule::where('enabled', true)->pluck('company_id');
        Company::whereIn('id', $companyIds)->where('plan', Company::PLAN_PRO)->get()->each(function (Company $company) use ($scheduler, &$total) {
            try {
                $total += $scheduler->run($company);
            } catch (Throwable $e) {
                report($e);
            }
        });
        if ($total > 0) {
            $this->info("{$total} post(s) na fila.");
        }

        return self::SUCCESS;
    }
}
