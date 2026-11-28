<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Quote;
use App\Models\SalesGoal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Metas de vendas: meta do mês (faturamento; lucro e número de vendas opcionais) e o andamento — quanto já vendeu,
 * o ritmo esperado até hoje, a previsão para o fim do mês e quanto falta por dia. Mês sem meta usa a do último mês
 * que tem (a meta "continua valendo" até a loja mudar). Mesmo critério de venda do Dashboard e dos Relatórios:
 * aprovada, pela data de aprovação, cortesia fora do dinheiro.
 */
class SalesGoals
{
    private const MONTHS_PT = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

    public static function timezone(Company $company): string
    {
        return $company->timezone ?: 'America/Sao_Paulo';
    }

    public static function currentMonth(Company $company): string
    {
        return CarbonImmutable::now(self::timezone($company))->format('Y-m');
    }

    public static function monthLabel(string $ym): string
    {
        [$y, $m] = array_map('intval', explode('-', $ym));

        return self::MONTHS_PT[$m].' de '.$y;
    }

    /** Meta do mês: a do próprio mês ou, sem ela, a do último mês anterior que tem (herdada). */
    public function goalFor(Company $company, string $ym): array
    {
        $goal = SalesGoal::where('company_id', $company->id)->where('month', '<=', $ym)->orderByDesc('month')->first();

        return [
            'goal' => $goal,
            'inherited' => $goal !== null && $goal->month !== $ym,
        ];
    }

    /** Totais das vendas aprovadas entre duas datas (no fuso da loja). */
    public function totals(Company $company, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $row = $this->salesQuery($company, $start, $end)
            ->toBase()
            ->selectRaw('COUNT(*) as n')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_courtesy THEN 0 ELSE final_price END), 0) as revenue')
            ->selectRaw('COALESCE(SUM(CASE WHEN is_courtesy THEN 0 ELSE profit_amount END), 0) as profit')
            ->first();

        return ['revenue' => round((float) $row->revenue, 2), 'profit' => round((float) $row->profit, 2), 'orders' => (int) $row->n];
    }

    public function progress(Company $company, string $ym): array
    {
        $tz = self::timezone($company);
        $start = CarbonImmutable::createFromFormat('Y-m-d', $ym.'-01', $tz)->startOfDay();
        $end = $start->endOfMonth();
        $today = CarbonImmutable::now($tz)->startOfDay();
        $daysInMonth = $start->daysInMonth;
        $isCurrent = $today->format('Y-m') === $ym;
        $isPast = $end->lt($today);
        // Dias que já contam (hoje inteiro); mês futuro = 0, mês passado = todos
        $elapsed = $isPast ? $daysInMonth : ($isCurrent ? $today->day : 0);
        $remainingDays = $isCurrent ? $daysInMonth - $today->day + 1 : ($isPast ? 0 : $daysInMonth);

        ['goal' => $goal, 'inherited' => $inherited] = $this->goalFor($company, $ym);

        $sales = $this->salesQuery($company, $start, $end)
            ->get(['id', 'final_price', 'profit_amount', 'is_courtesy', 'approved_at', 'created_at', 'sales_channel_id']);
        $billable = $sales->reject(fn (Quote $q) => $q->is_courtesy);
        $revenue = round((float) $billable->sum('final_price'), 2);
        $profit = round((float) $billable->sum('profit_amount'), 2);
        $orders = $sales->count();

        // Dia a dia: vendido no dia, acumulado e onde deveria estar pra bater a meta (linha reta)
        $byDay = $billable->groupBy(fn (Quote $q) => ($q->approved_at ?? $q->created_at)->copy()->timezone($tz)->day);
        $revenueGoal = $goal ? (float) $goal->revenue_goal : null;
        $series = [];
        $cumulative = 0.0;
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dayRevenue = round((float) ($byDay->get($d)?->sum('final_price') ?? 0), 2);
            $cumulative += $dayRevenue;
            $counted = $d <= $elapsed;
            $series[] = [
                'day' => $d,
                'date' => $start->addDays($d - 1)->toDateString(),
                'revenue' => $counted ? $dayRevenue : null,
                'cumulative' => $counted ? round($cumulative, 2) : null,
                'target' => $revenueGoal !== null ? round($revenueGoal * $d / $daysInMonth, 2) : null,
            ];
        }
        $bestDay = collect($series)->filter(fn ($s) => ($s['revenue'] ?? 0) > 0)->sortByDesc('revenue')->first();

        // Mês anterior até o mesmo dia (comparação justa no meio do mês)
        $prevStart = $start->subMonthNoOverflow();
        $prevSameDay = $isCurrent ? $prevStart->addDays(min($today->day, $prevStart->daysInMonth) - 1)->endOfDay() : $prevStart->endOfMonth();
        $previous = $this->totals($company, $prevStart, $prevSameDay);

        $metric = fn (?float $target, float $value) => $this->metric($target, $value, $elapsed, $daysInMonth, $remainingDays, $isCurrent);

        return [
            'month' => $ym,
            'label' => self::monthLabel($ym),
            'today' => $today->toDateString(),
            'is_current' => $isCurrent,
            'is_past' => $isPast,
            'days_in_month' => $daysInMonth,
            'days_elapsed' => $elapsed,
            'days_remaining' => $remainingDays,
            'goal' => $goal ? [
                'month' => $goal->month,
                'revenue_goal' => (float) $goal->revenue_goal,
                'profit_goal' => $goal->profit_goal !== null ? (float) $goal->profit_goal : null,
                'orders_goal' => $goal->orders_goal,
                'inherited' => $inherited,
                'inherited_from' => $inherited ? self::monthLabel($goal->month) : null,
            ] : null,
            'revenue' => $metric($revenueGoal, $revenue),
            'profit' => $metric($goal?->profit_goal !== null ? (float) $goal->profit_goal : null, $profit),
            'orders' => $metric($goal?->orders_goal !== null ? (float) $goal->orders_goal : null, $orders),
            'average_ticket' => $billable->count() > 0 ? round($revenue / $billable->count(), 2) : null,
            'previous' => $previous + ['label' => $isCurrent ? 'Mês passado até o dia '.$today->day : self::monthLabel($prevStart->format('Y-m'))],
            'best_day' => $bestDay ? ['date' => $bestDay['date'], 'revenue' => $bestDay['revenue']] : null,
            'series' => $series,
            'channels' => $this->channels($company, $billable),
            'history' => $this->history($company, $ym),
        ];
    }

    /**
     * Andamento de uma meta: percentual, onde deveria estar hoje, previsão no ritmo atual e quanto falta por dia.
     * status: none (sem meta) | reached | ahead | on_track | behind
     */
    private function metric(?float $target, float $value, int $elapsed, int $days, int $remainingDays, bool $isCurrent): array
    {
        $projected = $isCurrent && $elapsed > 0 ? round($value / $elapsed * $days, 2) : ($elapsed >= $days ? $value : null);
        if ($target === null || $target <= 0) {
            return ['value' => $value, 'target' => null, 'percent' => null, 'expected' => null, 'projected' => $projected, 'per_day_needed' => null, 'missing' => null, 'status' => 'none'];
        }

        $expected = round($target * $elapsed / $days, 2);
        $missing = max(0, round($target - $value, 2));
        $status = $value >= $target ? 'reached'
            : ($elapsed === 0 ? 'on_track'
                : ($value >= $expected * 1.05 ? 'ahead' : ($value >= $expected * 0.9 ? 'on_track' : 'behind')));

        return [
            'value' => $value,
            'target' => $target,
            'percent' => round($value / $target * 100, 1),
            'expected' => $expected,
            'projected' => $projected,
            'per_day_needed' => $missing > 0 && $remainingDays > 0 ? round($missing / $remainingDays, 2) : null,
            'missing' => $missing,
            'status' => $status,
        ];
    }

    /** Onde o faturamento do mês veio: por canal de venda (sem canal = venda direta). */
    private function channels(Company $company, Collection $billable): array
    {
        $names = $company->salesChannels()->pluck('name', 'id');
        $total = (float) $billable->sum('final_price');

        return $billable->groupBy(fn (Quote $q) => $q->sales_channel_id ?? 0)
            ->map(fn ($group, $id) => [
                'name' => $id ? ($names[$id] ?? 'Canal removido') : 'Venda direta',
                'revenue' => round((float) $group->sum('final_price'), 2),
                'orders' => $group->count(),
                'percent' => $total > 0 ? round($group->sum('final_price') / $total * 100, 1) : 0,
            ])
            ->sortByDesc('revenue')->values()->all();
    }

    /** Últimos 6 meses até o mês aberto: meta (a que valia) x vendido. */
    private function history(Company $company, string $ym): array
    {
        $tz = self::timezone($company);
        $base = CarbonImmutable::createFromFormat('Y-m-d', $ym.'-01', $tz)->startOfDay();
        $goals = SalesGoal::where('company_id', $company->id)->where('month', '<=', $ym)->orderBy('month')->get();
        $rows = [];
        for ($i = 5; $i >= 0; $i--) {
            $start = $base->subMonthsNoOverflow($i);
            $month = $start->format('Y-m');
            $goal = $goals->filter(fn (SalesGoal $g) => $g->month <= $month)->last();
            $revenue = $this->totals($company, $start, $start->endOfMonth())['revenue'];
            $target = $goal ? (float) $goal->revenue_goal : null;
            $rows[] = [
                'month' => $month,
                'label' => mb_substr(self::MONTHS_PT[(int) $start->format('n')], 0, 3).'/'.$start->format('y'),
                'revenue' => $revenue,
                'goal' => $target,
                'percent' => $target ? round($revenue / $target * 100, 1) : null,
            ];
        }

        return $rows;
    }

    private function salesQuery(Company $company, CarbonImmutable $start, CarbonImmutable $end)
    {
        $range = [$start->utc(), $end->utc()];

        return $company->quotes()
            ->where('status', Quote::STATUS_APPROVED)
            ->where(fn ($q) => $q->whereBetween('approved_at', $range)
                ->orWhere(fn ($q) => $q->whereNull('approved_at')->whereBetween('created_at', $range)));
    }
}
