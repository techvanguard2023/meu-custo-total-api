<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\StoreActivity;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Ajustes → Histórico: quem fez o quê na loja (só o dono — rota sem regra no TeamAccess). */
class ActivityController extends Controller
{
    /** GET /activity?group=&user_id=&subject_type=&subject_id=&from=&to=&page= */
    public function index(Request $request)
    {
        $data = $request->validate([
            'group' => ['nullable', Rule::in(array_keys(StoreActivity::GROUPS))],
            'user_id' => ['nullable', 'integer'],
            'subject_type' => ['nullable', 'string', 'max:30'],
            'subject_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:80'],
        ]);
        $company = $request->user()->company;
        $tz = $company->timezone ?: 'America/Sao_Paulo';

        $query = ActivityLog::where('company_id', $company->id)->orderByDesc('created_at')->orderByDesc('id');
        if (! empty($data['group'])) {
            $actions = collect(StoreActivity::ACTIONS)->filter(fn ($a) => $a[0] === $data['group'])->keys();
            $query->whereIn('action', $actions);
        }
        if (! empty($data['user_id'])) {
            $query->where('user_id', $data['user_id']);
        }
        if (! empty($data['subject_type'])) {
            $query->where('subject_type', $data['subject_type']);
            if (! empty($data['subject_id'])) {
                $query->where('subject_id', $data['subject_id']);
            }
        }
        if (! empty($data['from'])) {
            $query->where('created_at', '>=', \Carbon\Carbon::parse($data['from'], $tz)->startOfDay()->utc());
        }
        if (! empty($data['to'])) {
            $query->where('created_at', '<=', \Carbon\Carbon::parse($data['to'], $tz)->endOfDay()->utc());
        }
        if (! empty($data['search'])) {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], $data['search']).'%';
            $query->where(fn ($q) => $q->where('subject_label', 'like', $term)->orWhere('user_name', 'like', $term));
        }

        $page = $query->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn (ActivityLog $log) => StoreActivity::present($log))->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'groups' => StoreActivity::GROUPS,
            // Quem aparece no filtro: a equipe atual e quem já agiu (mesmo que tenha saído)
            'people' => ActivityLog::where('company_id', $company->id)->whereNotNull('user_id')
                ->selectRaw('user_id, MAX(user_name) as name')->groupBy('user_id')->orderBy('name')->get()
                ->map(fn ($r) => ['id' => (int) $r->user_id, 'name' => $r->name])->values(),
        ]);
    }
}
