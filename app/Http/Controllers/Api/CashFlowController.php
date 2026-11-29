<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Controller;
use App\Models\CashEntry;
use App\Services\CashFlow;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Services\StoreActivity;

/**
 * Financeiro (Pro, só o dono): fluxo de caixa do mês, contas a pagar e a receber, resultado do mês e o que falta
 * receber das vendas. Ver App\Services\CashFlow.
 */
class CashFlowController extends Controller
{
    use EnforcesPlanLimits;

    private const FEATURE = 'Fluxo de caixa';

    public function __construct(private CashFlow $cashFlow) {}

    /** GET /cash-flow?month=YYYY-MM */
    public function show(Request $request)
    {
        $this->requirePro($request, self::FEATURE);
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $company = $request->user()->company;
        $month = $data['month'] ?? CashFlow::today($company)->format('Y-m');

        return response()->json($this->cashFlow->month($company, $month) + [
            'categories_list' => [
                'expense' => $this->categoryOptions(CashEntry::TYPE_EXPENSE),
                'income' => $this->categoryOptions(CashEntry::TYPE_INCOME),
            ],
            'fixed_expenses_available' => $this->fixedExpenseRows($company)->count(),
        ]);
    }

    /** GET /cash-flow/receivables — tudo o que falta receber das vendas aprovadas. */
    public function receivables(Request $request)
    {
        $this->requirePro($request, self::FEATURE);
        $items = $this->cashFlow->openSales($request->user()->company);

        return response()->json([
            'total' => round((float) $items->sum('amount_due'), 2),
            'overdue_total' => round((float) $items->where('overdue', true)->sum('amount_due'), 2),
            'items' => $items->take(300)->values(),
            'count' => $items->count(),
        ]);
    }

    /**
     * POST /cash-flow/entries — lança uma despesa ou receita. repeat: "monthly" repete o mesmo valor por `times`
     * meses; "installments" divide o valor em `times` parcelas mensais. Marcar como paga vale só para a primeira.
     */
    public function store(Request $request)
    {
        $this->requirePro($request, self::FEATURE);
        $data = $this->validated($request, true);
        $company = $request->user()->company;

        $repeat = $data['repeat'] ?? 'none';
        $times = $repeat === 'none' ? 1 : (int) $data['times'];
        $total = round((float) $data['amount'], 2);
        $due = CarbonImmutable::createFromFormat('!Y-m-d', $data['due_date']);
        $series = $times > 1 ? (string) Str::uuid() : null;

        $created = DB::transaction(function () use ($data, $company, $request, $repeat, $times, $total, $due, $series) {
            $rows = [];
            $part = $repeat === 'installments' ? floor($total / $times * 100) / 100 : $total;
            for ($i = 1; $i <= $times; $i++) {
                $amount = $repeat === 'installments' && $i === $times ? round($total - $part * ($times - 1), 2) : $part;
                $paid = $i === 1 && ! empty($data['paid']);
                $rows[] = $company->cashEntries()->create([
                    'type' => $data['type'],
                    'category' => $data['category'],
                    'description' => trim($data['description']),
                    'amount' => $amount,
                    'due_date' => $due->addMonthsNoOverflow($i - 1)->toDateString(),
                    'paid_on' => $paid ? ($data['paid_on'] ?? CashFlow::today($company)->toDateString()) : null,
                    'payment_method' => $data['payment_method'] ?? null,
                    'supplier' => $this->blank($data['supplier'] ?? null),
                    'notes' => $this->blank($data['notes'] ?? null),
                    'series_id' => $series,
                    'installment' => $series ? $i : null,
                    'installments' => $series && $repeat === 'installments' ? $times : null,
                    'user_id' => $request->user()->id,
                ]);
            }

            return $rows;
        });

        StoreActivity::record($request, 'cash_entry.created', $created[0], meta: array_filter([
            'type' => $created[0]->type,
            'amount' => (float) $created[0]->amount,
            'times' => count($created) > 1 ? count($created) : null,
        ], fn ($v) => $v !== null));

        return response()->json([
            'created' => count($created),
            'entry' => $this->cashFlow->entryPayload($created[0]->setRelation('company', $company)),
        ], 201);
    }

    /** PUT /cash-flow/entries/{entry} — scope "next" aplica também às próximas em aberto da mesma série. */
    public function update(Request $request, CashEntry $entry)
    {
        $this->requirePro($request, self::FEATURE);
        $this->authorizeEntry($request, $entry);
        $data = $this->validated($request, false, $entry->type);
        $scope = $request->validate(['scope' => ['nullable', 'in:one,next']])['scope'] ?? 'one';

        $shared = [
            'category' => $data['category'],
            'description' => trim($data['description']),
            'amount' => round((float) $data['amount'], 2),
            'payment_method' => $data['payment_method'] ?? null,
            'supplier' => $this->blank($data['supplier'] ?? null),
            'notes' => $this->blank($data['notes'] ?? null),
        ];

        $entryFields = ['description', 'category', 'amount', 'due_date'];
        $beforeEntry = $entry->only($entryFields);

        DB::transaction(function () use ($entry, $data, $shared, $scope) {
            $entry->update($shared + [
                'due_date' => $data['due_date'],
                'paid_on' => array_key_exists('paid', $data)
                    ? (! empty($data['paid']) ? ($data['paid_on'] ?? $entry->paid_on?->toDateString() ?? CashFlow::today($entry->company)->toDateString()) : null)
                    : $entry->paid_on,
            ]);
            if ($scope === 'next' && $entry->series_id) {
                $this->nextInSeries($entry)->update($shared);
            }
        });
        $entryChanges = StoreActivity::diff($beforeEntry, $entry->fresh()->only($entryFields), $entryFields);
        if ($entryChanges) {
            StoreActivity::record($request, 'cash_entry.updated', $entry, $entryChanges, $scope === 'next' ? ['scope' => 'next'] : []);
        }

        return response()->json(['entry' => $this->cashFlow->entryPayload($entry->fresh())]);
    }

    /** POST /cash-flow/entries/{entry}/pay */
    public function pay(Request $request, CashEntry $entry)
    {
        $this->requirePro($request, self::FEATURE);
        $this->authorizeEntry($request, $entry);
        $data = $request->validate([
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'payment_method' => ['nullable', Rule::in(CashEntry::PAYMENT_METHODS)],
            'amount' => ['nullable', 'numeric', 'min:0.01', 'max:99999999'],
        ]);
        $entry->update(array_filter([
            'paid_on' => $data['paid_on'] ?? CashFlow::today($entry->company)->toDateString(),
            'payment_method' => $data['payment_method'] ?? null,
            // Valor final pode ser diferente do previsto (conta de luz, juros)
            'amount' => isset($data['amount']) ? round((float) $data['amount'], 2) : null,
        ], fn ($v) => $v !== null));
        StoreActivity::record($request, 'cash_entry.paid', $entry, meta: ['amount' => (float) $entry->amount]);

        return response()->json(['entry' => $this->cashFlow->entryPayload($entry->fresh())]);
    }

    /** POST /cash-flow/entries/{entry}/unpay — volta para em aberto. */
    public function unpay(Request $request, CashEntry $entry)
    {
        $this->requirePro($request, self::FEATURE);
        $this->authorizeEntry($request, $entry);
        $entry->update(['paid_on' => null]);
        StoreActivity::record($request, 'cash_entry.unpaid', $entry);

        return response()->json(['entry' => $this->cashFlow->entryPayload($entry->fresh())]);
    }

    /** DELETE /cash-flow/entries/{entry}?scope=one|next */
    public function destroy(Request $request, CashEntry $entry)
    {
        $this->requirePro($request, self::FEATURE);
        $this->authorizeEntry($request, $entry);
        $scope = $request->validate(['scope' => ['nullable', 'in:one,next']])['scope'] ?? 'one';

        StoreActivity::record($request, 'cash_entry.deleted', $entry, meta: array_filter([
            'amount' => (float) $entry->amount,
            'scope' => $scope === 'next' && $entry->series_id ? 'next' : null,
        ], fn ($v) => $v !== null));

        $deleted = DB::transaction(function () use ($entry, $scope) {
            $count = 0;
            if ($scope === 'next' && $entry->series_id) {
                $count += $this->nextInSeries($entry)->delete();
            }
            $entry->delete();

            return $count + 1;
        });

        return response()->json(['deleted' => $deleted]);
    }

    /**
     * POST /cash-flow/import-fixed — as despesas fixas, a folha e o imposto fixo de Configurações viram contas
     * mensais pelos próximos `months` meses, vencendo no dia `due_day`. Pula o que já tem conta com o mesmo nome
     * no primeiro mês.
     */
    public function importFixed(Request $request)
    {
        $this->requirePro($request, self::FEATURE);
        $data = $request->validate([
            'due_day' => ['required', 'integer', 'min:1', 'max:28'],
            'months' => ['required', 'integer', 'min:1', 'max:24'],
            'start_month' => ['required', 'date_format:Y-m'],
        ]);
        $company = $request->user()->company;
        $rows = $this->fixedExpenseRows($company);
        abort_if($rows->isEmpty(), 422, 'Nenhuma despesa fixa, funcionário ou imposto fixo em Configurações → Parâmetros de precificação.');

        $first = CarbonImmutable::createFromFormat('!Y-m-d', $data['start_month'].'-'.str_pad((string) $data['due_day'], 2, '0', STR_PAD_LEFT));
        $existing = $company->cashEntries()
            ->where('type', CashEntry::TYPE_EXPENSE)
            ->whereBetween('due_date', [$first->startOfMonth()->toDateString(), $first->endOfMonth()->toDateString()])
            ->pluck('description')
            ->map(fn ($d) => mb_strtolower(trim($d)))
            ->all();

        $created = 0;
        $skipped = [];
        DB::transaction(function () use ($rows, $existing, $first, $data, $company, $request, &$created, &$skipped) {
            foreach ($rows as $row) {
                if (in_array(mb_strtolower($row['description']), $existing, true)) {
                    $skipped[] = $row['description'];

                    continue;
                }
                $series = $data['months'] > 1 ? (string) Str::uuid() : null;
                for ($i = 0; $i < $data['months']; $i++) {
                    $company->cashEntries()->create([
                        'type' => CashEntry::TYPE_EXPENSE,
                        'category' => $row['category'],
                        'description' => $row['description'],
                        'amount' => $row['amount'],
                        'due_date' => $first->addMonthsNoOverflow($i)->toDateString(),
                        'series_id' => $series,
                        'installment' => $series ? $i + 1 : null,
                        'user_id' => $request->user()->id,
                    ]);
                    $created++;
                }
            }
        });

        return response()->json(['created' => $created, 'skipped' => $skipped]);
    }

    /** PUT /cash-flow/opening — saldo do caixa num dia (o fluxo conta a partir dele). Sem valor = desliga. */
    public function opening(Request $request)
    {
        $this->requirePro($request, self::FEATURE);
        $data = $request->validate([
            'balance' => ['nullable', 'numeric', 'min:-99999999', 'max:99999999'],
            'date' => ['nullable', 'required_with:balance', 'date_format:Y-m-d'],
        ]);
        $setting = $request->user()->company->setting;
        abort_unless($setting, 422, 'Salve as configurações da loja antes.');
        $setting->update([
            'cash_opening_balance' => isset($data['balance']) ? round((float) $data['balance'], 2) : null,
            'cash_opening_date' => isset($data['balance']) ? $data['date'] : null,
        ]);

        return response()->json(['balance' => $setting->cash_opening_balance === null ? null : (float) $setting->cash_opening_balance, 'date' => $setting->cash_opening_date?->toDateString()]);
    }

    private function validated(Request $request, bool $creating, ?string $type = null): array
    {
        $type ??= $request->input('type');
        $categories = array_keys(CashEntry::categories($type === CashEntry::TYPE_INCOME ? CashEntry::TYPE_INCOME : CashEntry::TYPE_EXPENSE));

        return $request->validate([
            'type' => [$creating ? 'required' : 'prohibited', 'in:expense,income'],
            'category' => ['required', Rule::in($categories)],
            'description' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'due_date' => ['required', 'date_format:Y-m-d'],
            'paid' => ['sometimes', 'boolean'],
            'paid_on' => ['nullable', 'date_format:Y-m-d'],
            'payment_method' => ['nullable', Rule::in(CashEntry::PAYMENT_METHODS)],
            'supplier' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:500'],
            'repeat' => [$creating ? 'nullable' : 'prohibited', 'in:none,monthly,installments'],
            'times' => ['nullable', 'required_if:repeat,monthly,installments', 'integer', 'min:2', 'max:60'],
        ], [
            'description.required' => 'Descreva o lançamento (ex: Aluguel, Filamento PLA).',
            'amount.min' => 'Informe um valor maior que zero.',
            'category.in' => 'Escolha uma categoria da lista.',
            'times.required_if' => 'Informe em quantos meses (de 2 a 60).',
        ]);
    }

    private function authorizeEntry(Request $request, CashEntry $entry): void
    {
        abort_unless($entry->company_id === $request->user()->company_id, 404);
    }

    /** As próximas da série (depois desta), ainda em aberto. */
    private function nextInSeries(CashEntry $entry)
    {
        return CashEntry::where('company_id', $entry->company_id)
            ->where('series_id', $entry->series_id)
            ->where('id', '!=', $entry->id)
            ->where('due_date', '>', $entry->due_date->toDateString())
            ->whereNull('paid_on');
    }

    private function categoryOptions(string $type): array
    {
        return collect(CashEntry::categories($type))
            ->map(fn ($c, $key) => ['value' => $key, 'label' => $c[0], 'in_result' => $c[1]])
            ->values()->all();
    }

    /** Despesas fixas, folha (salário + encargos) e imposto fixo de Configurações, como contas a lançar. */
    private function fixedExpenseRows($company)
    {
        $setting = $company->setting;
        if (! $setting) {
            return collect();
        }

        $rows = collect($setting->fixed_expenses ?? [])
            ->filter(fn ($e) => (float) ($e['amount'] ?? 0) > 0 && trim((string) ($e['name'] ?? '')) !== '')
            ->map(fn ($e) => [
                'description' => Str::limit(trim($e['name']), 120, ''),
                'amount' => round((float) $e['amount'], 2),
                'category' => $this->guessCategory($e['name']),
            ]);
        $rows = $rows->concat(collect($setting->employees ?? [])
            ->filter(fn ($e) => (float) ($e['salary'] ?? 0) > 0)
            ->map(fn ($e) => [
                'description' => Str::limit('Salário — '.trim((string) ($e['name'] ?? 'funcionário')), 120, ''),
                'amount' => round((float) $e['salary'] * (1 + (float) ($e['charges_percent'] ?? 0) / 100), 2),
                'category' => 'salaries',
            ]));
        if ((float) $setting->tax_fixed_monthly > 0) {
            $rows->push(['description' => 'Imposto fixo mensal', 'amount' => round((float) $setting->tax_fixed_monthly, 2), 'category' => 'taxes']);
        }

        return $rows->values();
    }

    private function guessCategory(string $name): string
    {
        $n = Str::lower(Str::ascii($name));
        // Começo de palavra: "das" não pode bater em "vendas", nem "ads" em "cadastro"
        $has = fn (string $words) => preg_match('/\b('.$words.')/', $n) === 1;

        return match (true) {
            $has('aluguel|condominio|iptu') => 'rent',
            $has('luz|energia|agua|internet|telefone|celular|gas\b') => 'utilities',
            $has('contador|contabil|advogad|limpeza') => 'services',
            $has('das\b|mei\b|imposto|simples|inss') => 'taxes',
            $has('software|sistema|assinatura|adobe|canva|site|dominio|hospedagem') => 'software',
            $has('marketing|anuncio|ads\b|instagram|facebook|google') => 'marketing',
            $has('salario|pro.?labore|funcionario') => 'salaries',
            $has('manutencao|peca|bico|conserto') => 'maintenance',
            $has('frete|correio|envio') => 'shipping',
            $has('tarifa|banco|maquininha|taxa') => 'fees',
            default => 'other',
        };
    }

    private function blank(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
