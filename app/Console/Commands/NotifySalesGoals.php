<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\SalesGoal;
use App\Services\SalesGoals;
use App\Services\WhatsAppMessenger;
use Illuminate\Console\Command;

/**
 * Metas de vendas: quando a loja bate a meta de faturamento do mês, manda um aviso para o próprio WhatsApp
 * conectado (uma vez por mês; de novo só se a meta subir). Roda a cada 15 minutos, só lojas Pro com WhatsApp.
 */
class NotifySalesGoals extends Command
{
    protected $signature = 'goals:notify';

    protected $description = 'Avisa no WhatsApp da loja quando ela bate a meta de vendas do mês';

    public function handle(SalesGoals $goals, WhatsAppMessenger $messenger): int
    {
        $companies = Company::where('plan', Company::PLAN_PRO)->whereNotNull('whatsapp_session_name')
            ->whereHas('salesGoals')
            ->get();

        foreach ($companies as $company) {
            $month = SalesGoals::currentMonth($company);
            ['goal' => $goal] = $goals->goalFor($company, $month);
            if (! $goal || ($goal->month === $month && $goal->reached_notified_at)) {
                continue;
            }

            $tz = SalesGoals::timezone($company);
            $start = now($tz)->startOfMonth()->toImmutable();
            $revenue = $goals->totals($company, $start, $start->endOfMonth())['revenue'];
            if ($revenue < (float) $goal->revenue_goal) {
                continue;
            }
            // Meta herdada: o aviso fica guardado numa cópia da meta neste mês (só quando bateu)
            if ($goal->month !== $month) {
                $goal = SalesGoal::create([
                    'company_id' => $company->id, 'month' => $month,
                    'revenue_goal' => $goal->revenue_goal, 'profit_goal' => $goal->profit_goal, 'orders_goal' => $goal->orders_goal,
                ]);
            }

            $brl = fn (float $v) => 'R$ '.number_format($v, 2, ',', '.');
            $message = "🎯 Meta de vendas batida!\n"
                ."{$company->name} vendeu {$brl($revenue)} em ".SalesGoals::monthLabel($month)
                ." — a meta era {$brl((float) $goal->revenue_goal)}.\n\nParabéns pra equipe! (Meu Custo Total)";
            if ($messenger->notifyStore($company, $message)) {
                $goal->forceFill(['reached_notified_at' => now()])->save();
                $this->line("Loja #{$company->id}: meta batida");
            }
        }

        return self::SUCCESS;
    }
}
