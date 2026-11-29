<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Controller;
use App\Models\SalesGoal;
use App\Services\SalesGoals;
use Illuminate\Http\Request;
use App\Services\StoreActivity;

/** Vendas → Metas (Pro). Vendas vê o andamento (sem o lucro); só o dono define as metas. */
class SalesGoalController extends Controller
{
    use EnforcesPlanLimits;

    private const FEATURE = 'Metas de vendas';

    public function __construct(private SalesGoals $goals) {}

    /** GET /sales-goals?month=YYYY-MM */
    public function show(Request $request)
    {
        $this->requirePro($request, self::FEATURE);
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $company = $request->user()->company;
        $progress = $this->goals->progress($company, $data['month'] ?? SalesGoals::currentMonth($company));

        // Lucro é informação de custo: só o dono vê
        if (! $request->user()->seesCosts()) {
            $progress['profit'] = null;
            if ($progress['goal']) {
                $progress['goal']['profit_goal'] = null;
            }
        }

        return response()->json($progress);
    }

    /** PUT /sales-goals/{month} — define a meta do mês (vale para os meses seguintes até mudar). */
    public function update(Request $request, string $month)
    {
        $this->requirePro($request, self::FEATURE);
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month), 404);
        $data = $request->validate([
            'revenue_goal' => ['required', 'numeric', 'min:1', 'max:999999999'],
            'profit_goal' => ['nullable', 'numeric', 'min:1', 'max:999999999'],
            'orders_goal' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
        $company = $request->user()->company;

        $goal = SalesGoal::firstOrNew(['company_id' => $company->id, 'month' => $month]);
        $goalFields = ['revenue_goal', 'profit_goal', 'orders_goal'];
        $beforeGoal = $goal->exists ? $goal->only($goalFields) : [];
        $raised = $goal->exists && (float) $data['revenue_goal'] > (float) $goal->revenue_goal;
        $goal->fill([
            'revenue_goal' => $data['revenue_goal'],
            'profit_goal' => $data['profit_goal'] ?? null,
            'orders_goal' => $data['orders_goal'] ?? null,
        ]);
        // Subiu a meta depois de bater: avisa de novo quando bater a nova
        if ($raised) {
            $goal->reached_notified_at = null;
        }
        $goal->save();
        StoreActivity::record($request, 'goal.updated', $goal, StoreActivity::diff($beforeGoal, $goal->only($goalFields), $goalFields));

        return response()->json($this->goals->progress($company, $month));
    }

    /** DELETE /sales-goals/{month} — tira a meta do mês (volta a valer a do mês anterior, se houver). */
    public function destroy(Request $request, string $month)
    {
        $this->requirePro($request, self::FEATURE);
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month), 404);
        $company = $request->user()->company;
        $removed = SalesGoal::where('company_id', $company->id)->where('month', $month)->first();
        if ($removed) {
            StoreActivity::record($request, 'goal.deleted', $removed);
            $removed->delete();
        }

        return response()->json($this->goals->progress($company, $month));
    }
}
