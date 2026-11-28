<?php

namespace App\Services;

use App\Models\CashEntry;
use App\Models\Company;
use App\Models\Quote;
use App\Models\QuotePayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Fluxo de caixa da loja, mês a mês.
 *
 * Entradas realizadas = recebimentos das vendas (quote_payments, pela data em que o dinheiro entrou) + receitas
 * lançadas e pagas. Saídas realizadas = despesas lançadas e pagas. Em aberto = lançamentos sem paid_on (pelo
 * vencimento) e o que falta receber das vendas aprovadas (pela data de entrega, ou da venda se não houver).
 *
 * Resultado do mês (DRE simples, por competência): vendas aprovadas no mês − taxas, impostos e custo dessas vendas
 * (o mesmo cálculo do lucro da venda) + outras receitas − despesas lançadas com vencimento no mês. O rateio de
 * custos fixos embutido no preço não entra: no lugar dele vão as despesas de verdade.
 *
 * Datas no fuso da loja.
 */
class CashFlow
{
    public const MONTHS_PT = [
        1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
        'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro',
    ];

    public static function timezone(Company $company): string
    {
        return $company->timezone ?: 'America/Sao_Paulo';
    }

    public static function today(Company $company): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone($company))->startOfDay();
    }

    /** Resumo do mês (YYYY-MM): totais, saldo dia a dia, contas do mês, recebimentos das vendas e resultado. */
    public function month(Company $company, string $ym): array
    {
        $tz = self::timezone($company);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $ym.'-01', $tz);
        $end = $start->endOfMonth();
        $today = self::today($company);
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();
        $todayDate = $today->toDateString();

        $entries = $company->cashEntries()
            ->where(fn ($q) => $q->whereBetween('due_date', [$startDate, $endDate])->orWhereBetween('paid_on', [$startDate, $endDate]))
            ->orderBy('due_date')->orderBy('id')
            ->get();

        $payments = QuotePayment::where('company_id', $company->id)
            ->whereBetween('paid_at', [$start->utc(), $end->utc()])
            ->with(['quote:id,name,customer_id', 'quote.customer:id,name'])
            ->orderBy('paid_at')->orderBy('id')
            ->get();

        $receivables = $this->openSales($company);

        // ---- Dia a dia ----
        $days = [];
        for ($d = $start; $d->lte($end); $d = $d->addDay()) {
            $days[$d->toDateString()] = ['date' => $d->toDateString(), 'income' => 0.0, 'expense' => 0.0, 'pending_income' => 0.0, 'pending_expense' => 0.0];
        }

        foreach ($payments as $p) {
            $key = $p->paid_at->copy()->timezone($tz)->toDateString();
            if (isset($days[$key])) {
                $days[$key]['income'] += (float) $p->amount;
            }
        }
        foreach ($entries as $e) {
            $paid = $e->paid_on?->toDateString();
            if ($paid !== null) {
                if (isset($days[$paid])) {
                    $days[$paid][$e->type === CashEntry::TYPE_INCOME ? 'income' : 'expense'] += (float) $e->amount;
                }
            } elseif (isset($days[$e->due_date->toDateString()])) {
                $days[$e->due_date->toDateString()][$e->type === CashEntry::TYPE_INCOME ? 'pending_income' : 'pending_expense'] += (float) $e->amount;
            }
        }
        foreach ($receivables as $r) {
            if (isset($days[$r['expected_date']])) {
                $days[$r['expected_date']]['pending_income'] += $r['amount_due'];
            }
        }

        $realizedIncome = round(array_sum(array_column($days, 'income')), 2);
        $realizedExpense = round(array_sum(array_column($days, 'expense')), 2);
        $pendingIncome = round(array_sum(array_column($days, 'pending_income')), 2);
        $pendingExpense = round(array_sum(array_column($days, 'pending_expense')), 2);

        // ---- Saldo ----
        $setting = $company->setting;
        $openingDate = $setting?->cash_opening_date?->toDateString();
        $openingAmount = (float) ($setting?->cash_opening_balance ?? 0);
        // Saldo no começo do mês; null se o mês todo é antes da data do saldo inicial
        $base = null;
        if ($openingDate === null || $openingDate <= $endDate) {
            $base = $openingDate !== null && $openingDate >= $startDate
                ? $openingAmount
                : $openingAmount + $this->netBetween($company, $openingDate, $startDate);
        }
        $balanceNow = $openingDate !== null && $openingDate > $todayDate
            ? null
            : $openingAmount + $this->netBetween($company, $openingDate, $today->addDay()->toDateString());

        // Previsto: saldo de hoje + tudo o que está em aberto até o dia (inclusive atrasado de meses anteriores)
        $pendingItems = $this->pendingUntil($company, $endDate, $receivables);
        $isPast = $endDate < $todayDate;

        $running = $base;
        $series = [];
        foreach ($days as $date => $row) {
            $counts = $openingDate === null || $date >= $openingDate;
            if ($running !== null && $counts) {
                $running += $row['income'] - $row['expense'];
            }
            $projected = null;
            if (! $isPast && $date >= $todayDate && $balanceNow !== null) {
                $projected = round($balanceNow + $pendingItems->filter(fn ($i) => $i['date'] <= $date)->sum('net'), 2);
            }
            $series[] = [
                'date' => $date,
                'label' => substr($date, 8, 2).'/'.substr($date, 5, 2),
                'income' => round($row['income'], 2),
                'expense' => round($row['expense'], 2),
                'pending_income' => round($row['pending_income'], 2),
                'pending_expense' => round($row['pending_expense'], 2),
                'balance' => $running !== null && $counts && $date <= $todayDate ? round($running, 2) : null,
                'projected' => $projected,
            ];
        }

        $closing = $base === null ? null : round($base + $this->netInMonthFrom($days, $openingDate), 2);

        return [
            'month' => $ym,
            'label' => self::MONTHS_PT[$start->month].' de '.$start->year,
            'today' => $todayDate,
            'opening' => [
                'balance' => $setting?->cash_opening_balance === null ? null : (float) $setting->cash_opening_balance,
                'date' => $openingDate,
            ],
            'summary' => [
                'opening_balance' => $base === null ? null : round($base, 2),
                'income' => $realizedIncome,
                'expense' => $realizedExpense,
                'net' => round($realizedIncome - $realizedExpense, 2),
                'closing_balance' => $closing,
                'balance_now' => $balanceNow === null ? null : round($balanceNow, 2),
                'pending_income' => $pendingIncome,
                'pending_expense' => $pendingExpense,
                // Saldo previsto no último dia do mês (meses passados: null)
                'projected_balance' => $isPast || $balanceNow === null ? null : round($balanceNow + $pendingItems->sum('net'), 2),
                'sales_income' => round((float) $payments->sum('amount'), 2),
            ],
            'overdue' => $this->overdue($company, $todayDate, $receivables),
            'series' => $series,
            'categories' => $this->categoryBreakdown($entries, $startDate, $endDate),
            'entries' => $entries->map(fn (CashEntry $e) => $this->entryPayload($e, $todayDate))->values(),
            'sale_payments' => $payments->map(fn (QuotePayment $p) => [
                'id' => $p->id,
                'date' => $p->paid_at->copy()->timezone($tz)->toDateString(),
                'amount' => round((float) $p->amount, 2),
                'method' => $p->method,
                'source' => $p->source,
                'quote_id' => $p->quote_id,
                'sale' => $p->quote ? self::cleanName($p->quote->name) : null,
                'customer' => $p->quote?->customer?->name,
                'note' => $p->note,
            ])->values(),
            'result' => $this->result($company, $start, $end, $entries),
        ];
    }

    /** O que falta receber das vendas aprovadas (sem cortesia), pela data prevista. */
    public function openSales(Company $company): Collection
    {
        $tz = self::timezone($company);
        $today = self::today($company)->toDateString();

        return $company->quotes()
            ->where('status', Quote::STATUS_APPROVED)
            ->where('is_courtesy', false)
            ->whereRaw('final_price - amount_paid > 0.004')
            ->with('customer:id,name,phone')
            ->get(['id', 'name', 'customer_id', 'final_price', 'amount_paid', 'delivery_date', 'approved_at', 'created_at', 'is_courtesy', 'production_status'])
            ->map(function (Quote $q) use ($tz, $today) {
                $expected = $q->delivery_date
                    ? $q->delivery_date->toDateString()
                    : ($q->approved_at ?? $q->created_at)->copy()->timezone($tz)->toDateString();

                return [
                    'quote_id' => $q->id,
                    'sale' => self::cleanName($q->name),
                    'customer' => $q->customer?->name,
                    'customer_id' => $q->customer_id,
                    'phone' => $q->customer?->phone,
                    'total' => round((float) $q->final_price, 2),
                    'paid' => round((float) $q->amount_paid, 2),
                    'amount_due' => round((float) $q->final_price - (float) $q->amount_paid, 2),
                    'expected_date' => $expected,
                    'has_delivery_date' => $q->delivery_date !== null,
                    'production_status' => $q->production_status,
                    'overdue' => $expected < $today,
                ];
            })
            ->sortBy('expected_date')
            ->values();
    }

    public function entryPayload(CashEntry $e, ?string $today = null): array
    {
        $today ??= self::today($e->company)->toDateString();
        $due = $e->due_date->toDateString();

        return [
            'id' => $e->id,
            'type' => $e->type,
            'category' => $e->category,
            'category_label' => CashEntry::categoryLabel($e->type, $e->category),
            'in_result' => CashEntry::inResult($e->type, $e->category),
            'description' => $e->description,
            'amount' => round((float) $e->amount, 2),
            'due_date' => $due,
            'paid_on' => $e->paid_on?->toDateString(),
            'payment_method' => $e->payment_method,
            'supplier' => $e->supplier,
            'notes' => $e->notes,
            'series_id' => $e->series_id,
            'installment' => $e->installment,
            'installments' => $e->installments,
            'status' => $e->paid_on ? 'paid' : ($due < $today ? 'overdue' : 'open'),
        ];
    }

    /** Entradas − saídas realizadas com data em [from, until) — from null = desde sempre. */
    private function netBetween(Company $company, ?string $from, string $until): float
    {
        $tz = self::timezone($company);
        $untilUtc = CarbonImmutable::createFromFormat('!Y-m-d', $until, $tz)->utc();

        $payments = QuotePayment::where('company_id', $company->id)->where('paid_at', '<', $untilUtc);
        $entries = $company->cashEntries()->whereNotNull('paid_on')->where('paid_on', '<', $until);
        if ($from !== null) {
            $payments->where('paid_at', '>=', CarbonImmutable::createFromFormat('!Y-m-d', $from, $tz)->utc());
            $entries->where('paid_on', '>=', $from);
        }

        $row = $entries->toBase()
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'income' THEN amount ELSE -amount END), 0) as net")
            ->first();

        return (float) $payments->sum('amount') + (float) $row->net;
    }

    /** Líquido realizado no mês, contando só a partir da data do saldo inicial. */
    private function netInMonthFrom(array $days, ?string $openingDate): float
    {
        $net = 0.0;
        foreach ($days as $date => $row) {
            if ($openingDate === null || $date >= $openingDate) {
                $net += $row['income'] - $row['expense'];
            }
        }

        return $net;
    }

    /** Tudo o que está em aberto com data até $until: [date, net] (receita +, despesa −). */
    private function pendingUntil(Company $company, string $until, Collection $receivables): Collection
    {
        $entries = $company->cashEntries()->whereNull('paid_on')->where('due_date', '<=', $until)
            ->get(['type', 'amount', 'due_date'])
            ->map(fn (CashEntry $e) => [
                'date' => $e->due_date->toDateString(),
                'net' => $e->type === CashEntry::TYPE_INCOME ? (float) $e->amount : -(float) $e->amount,
            ]);
        $sales = $receivables->filter(fn ($r) => $r['expected_date'] <= $until)
            ->map(fn ($r) => ['date' => $r['expected_date'], 'net' => $r['amount_due']]);

        return $entries->concat($sales)->values();
    }

    /** Vencido até ontem e ainda em aberto: contas a pagar, a receber e vendas. */
    private function overdue(Company $company, string $today, Collection $receivables): array
    {
        $rows = $company->cashEntries()->whereNull('paid_on')->where('due_date', '<', $today)
            ->toBase()
            ->selectRaw('type, COUNT(*) as n, COALESCE(SUM(amount), 0) as total')
            ->groupBy('type')
            ->get()
            ->keyBy('type');
        $sales = $receivables->where('overdue', true);

        return [
            'expense_count' => (int) ($rows['expense']->n ?? 0),
            'expense_total' => round((float) ($rows['expense']->total ?? 0), 2),
            'income_count' => (int) ($rows['income']->n ?? 0),
            'income_total' => round((float) ($rows['income']->total ?? 0), 2),
            'sales_count' => $sales->count(),
            'sales_total' => round((float) $sales->sum('amount_due'), 2),
        ];
    }

    /** Despesas do mês por categoria (pelo vencimento), com quanto já foi pago. */
    private function categoryBreakdown(Collection $entries, string $startDate, string $endDate): array
    {
        return $entries
            ->filter(fn (CashEntry $e) => $e->type === CashEntry::TYPE_EXPENSE
                && $e->due_date->toDateString() >= $startDate && $e->due_date->toDateString() <= $endDate)
            ->groupBy('category')
            ->map(fn (Collection $group, string $category) => [
                'category' => $category,
                'label' => CashEntry::categoryLabel(CashEntry::TYPE_EXPENSE, $category),
                'in_result' => CashEntry::inResult(CashEntry::TYPE_EXPENSE, $category),
                'total' => round((float) $group->sum('amount'), 2),
                'paid' => round((float) $group->whereNotNull('paid_on')->sum('amount'), 2),
                'count' => $group->count(),
            ])
            ->sortByDesc('total')
            ->values()
            ->all();
    }

    /** Resultado do mês (competência): vendas aprovadas no mês e lançamentos com vencimento no mês. */
    private function result(Company $company, CarbonImmutable $start, CarbonImmutable $end, Collection $entries): array
    {
        $range = [$start->utc(), $end->utc()];
        $sales = $company->quotes()
            ->where('status', Quote::STATUS_APPROVED)
            ->where('is_courtesy', false)
            ->where(fn ($q) => $q->whereBetween('approved_at', $range)
                ->orWhere(fn ($q) => $q->whereNull('approved_at')->whereBetween('created_at', $range)))
            ->toBase()
            ->selectRaw('COUNT(*) as n')
            ->selectRaw('COALESCE(SUM(final_price), 0) as revenue')
            ->selectRaw('COALESCE(SUM(channel_fee_amount + display_commission_amount), 0) as fees')
            ->selectRaw('COALESCE(SUM(tax_amount), 0) as taxes')
            ->selectRaw('COALESCE(SUM(fixed_costs_amount), 0) as fixed_reserved')
            ->selectRaw('COALESCE(SUM(profit_amount), 0) as profit')
            ->first();

        $revenue = (float) $sales->revenue;
        $fees = (float) $sales->fees;
        $taxes = (float) $sales->taxes;
        $fixedReserved = (float) $sales->fixed_reserved;
        // Custo das vendas = o que sobra da conta do lucro da venda (material, energia, máquina, mão de obra, falhas, produtos)
        $cost = $revenue - $fees - $taxes - $fixedReserved - (float) $sales->profit;
        $gross = $revenue - $fees - $taxes - $cost;

        $startDate = $start->toDateString();
        $endDate = $end->toDateString();
        $ofMonth = $entries->filter(fn (CashEntry $e) => $e->due_date->toDateString() >= $startDate && $e->due_date->toDateString() <= $endDate);
        $group = fn (Collection $items, string $type) => $items->groupBy('category')
            ->map(fn (Collection $g, string $category) => [
                'category' => $category,
                'label' => CashEntry::categoryLabel($type, $category),
                'total' => round((float) $g->sum('amount'), 2),
            ])->sortByDesc('total')->values()->all();

        $expenses = $ofMonth->filter(fn (CashEntry $e) => $e->type === CashEntry::TYPE_EXPENSE && CashEntry::inResult($e->type, $e->category));
        $otherIncome = $ofMonth->filter(fn (CashEntry $e) => $e->type === CashEntry::TYPE_INCOME && CashEntry::inResult($e->type, $e->category));
        $outside = $ofMonth->reject(fn (CashEntry $e) => CashEntry::inResult($e->type, $e->category));

        $expensesTotal = (float) $expenses->sum('amount');
        $otherIncomeTotal = (float) $otherIncome->sum('amount');
        $net = $gross + $otherIncomeTotal - $expensesTotal;

        return [
            'sales_count' => (int) $sales->n,
            'revenue' => round($revenue, 2),
            'fees' => round($fees, 2),
            'taxes' => round($taxes, 2),
            'cost_of_sales' => round($cost, 2),
            'gross_profit' => round($gross, 2),
            'other_income' => round($otherIncomeTotal, 2),
            'other_income_items' => $group($otherIncome, CashEntry::TYPE_INCOME),
            'expenses' => round($expensesTotal, 2),
            'expense_items' => $group($expenses, CashEntry::TYPE_EXPENSE),
            'net_profit' => round($net, 2),
            'margin_percent' => $revenue > 0 ? round($net / $revenue * 100, 1) : null,
            // Quanto os preços das vendas do mês reservaram para custos fixos (rateio em Configurações)
            'fixed_reserved' => round($fixedReserved, 2),
            // Mexem no caixa, mas não são despesa nem receita do mês
            'outside_items' => $outside->groupBy(fn (CashEntry $e) => $e->type.':'.$e->category)
                ->map(fn (Collection $g) => [
                    'type' => $g->first()->type,
                    'category' => $g->first()->category,
                    'label' => CashEntry::categoryLabel($g->first()->type, $g->first()->category),
                    'total' => round((float) $g->sum('amount'), 2),
                ])->values()->all(),
        ];
    }

    public static function cleanName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        return str_contains($name, '|__JSON__|') ? explode('|__JSON__|', $name)[0] : $name;
    }
}
