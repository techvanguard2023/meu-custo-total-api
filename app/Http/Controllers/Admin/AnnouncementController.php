<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Comunicados da plataforma: faixa dentro do app (todas as lojas ou só um plano), com início e fim. */
class AnnouncementController extends Controller
{
    public function index()
    {
        // As mensagens pra uma loja só ficam na ficha da loja
        $rows = DB::table('platform_announcements')->whereNull('company_id')->latest('id')->get();

        // Quantas lojas viram / fecharam / clicaram em cada um (platform_announcement_views)
        $stats = DB::table('platform_announcement_views')
            ->whereIn('announcement_id', $rows->pluck('id'))
            ->groupBy('announcement_id')
            ->selectRaw('announcement_id, COUNT(*) AS seen, COUNT(dismissed_at) AS dismissed, COUNT(clicked_at) AS clicked')
            ->get()->keyBy('announcement_id');
        // Lojas que recebem hoje, por plano (o "de Y lojas")
        $byPlan = $this->audienceCompanies()->groupBy('plan')->selectRaw('plan, COUNT(*) AS total')->pluck('total', 'plan');

        return $rows->map(function ($row) use ($stats, $byPlan) {
            $s = $stats->get($row->id);
            $row->stats = [
                'seen' => (int) ($s->seen ?? 0),
                'dismissed' => (int) ($s->dismissed ?? 0),
                'clicked' => (int) ($s->clicked ?? 0),
                'audience' => (int) ($row->audience === 'all' ? $byPlan->sum() : ($byPlan[$row->audience] ?? 0)),
            ];

            return $this->present($row);
        });
    }

    /** Lojas de um comunicado: quem viu (com quando fechou/clicou) e quem ainda não viu. */
    public function views(int $announcement)
    {
        $row = DB::table('platform_announcements')->whereNull('company_id')->find($announcement);
        abort_unless($row, 404);

        $seen = DB::table('platform_announcement_views as v')
            ->join('companies as c', 'c.id', '=', 'v.company_id')
            ->leftJoin('users as u', 'u.id', '=', 'v.user_id')
            ->where('v.announcement_id', $announcement)
            ->orderByDesc('v.seen_at')
            ->get(['c.id', 'c.name', 'c.plan', 'u.name as user_name', 'v.seen_at', 'v.dismissed_at', 'v.clicked_at'])
            ->map(function ($v) {
                foreach (['seen_at', 'dismissed_at', 'clicked_at'] as $column) {
                    $v->{$column} = $v->{$column} ? Carbon::parse($v->{$column}, 'UTC')->toIso8601String() : null;
                }

                return $v;
            });

        $notSeen = $this->audienceCompanies()
            ->when($row->audience !== 'all', fn ($q) => $q->where('plan', $row->audience))
            ->whereNotIn('id', $seen->pluck('id'))
            ->orderBy('name')
            ->limit(500)
            ->get(['id', 'name', 'plan']);

        return ['seen' => $seen, 'not_seen' => $notSeen];
    }

    public function store(Request $request)
    {
        $id = DB::table('platform_announcements')->insertGetId($this->validated($request) + ['created_at' => now(), 'updated_at' => now()]);
        AdminAudit::log($request, 'announcement.create', null, null, ['id' => $id, 'title' => $request->input('title')]);

        return response()->json($this->present(DB::table('platform_announcements')->find($id)), 201);
    }

    public function update(Request $request, int $announcement)
    {
        abort_unless(DB::table('platform_announcements')->where('id', $announcement)->exists(), 404);
        DB::table('platform_announcements')->where('id', $announcement)->update($this->validated($request) + ['updated_at' => now()]);
        AdminAudit::log($request, 'announcement.update', null, null, ['id' => $announcement, 'title' => $request->input('title')]);

        return response()->json($this->present(DB::table('platform_announcements')->find($announcement)));
    }

    public function destroy(Request $request, int $announcement)
    {
        DB::table('platform_announcements')->where('id', $announcement)->delete();
        AdminAudit::log($request, 'announcement.delete', null, null, ['id' => $announcement]);

        return response()->noContent();
    }

    /** Pro app (qualquer pessoa logada): os comunicados valendo agora pro plano da loja. */
    public function active(Request $request)
    {
        $company = $request->user()->company;
        $plan = $company?->plan ?? 'free';

        return DB::table('platform_announcements')
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            // Comunicado geral (pelo plano) ou mensagem do admin pra esta loja
            ->where(fn ($q) => $q
                ->where(fn ($g) => $g->whereNull('company_id')->whereIn('audience', ['all', $plan]))
                ->orWhere('company_id', $company?->id ?? 0))
            ->latest('id')
            ->get(['id', 'company_id', 'title', 'message', 'level', 'link_url', 'link_label'])
            ->map(fn ($row) => [
                'id' => $row->id,
                'title' => $row->title,
                'message' => $row->message,
                'level' => $row->level,
                'link_url' => $row->link_url,
                'link_label' => $row->link_label,
                // Mensagem só pra esta loja (o app mostra "Mensagem da equipe Meu Custo Total")
                'direct' => $row->company_id !== null,
            ]);
    }

    /**
     * O app conta o que a loja fez com o aviso: seen (apareceu na tela), dismissed (fechou) ou clicked (clicou no link).
     * Uma linha por loja; cada data fica a da 1ª vez. Fechar uma mensagem só pra esta loja também marca read_at.
     */
    public function event(Request $request, int $announcement)
    {
        $type = $request->validate(['type' => ['required', Rule::in(['seen', 'dismissed', 'clicked'])]])['type'];
        $user = $request->user();

        // "Entrar como" (área admin) não conta como a loja ter visto
        if ($this->impersonating($request) || ! $user->company_id) {
            return response()->noContent();
        }

        // Só comunicado que esta loja pode ver (geral do plano dela ou mensagem pra ela)
        $plan = $user->company?->plan ?? 'free';
        $row = DB::table('platform_announcements')
            ->where('id', $announcement)
            ->where(fn ($q) => $q
                ->where(fn ($g) => $g->whereNull('company_id')->whereIn('audience', ['all', $plan]))
                ->orWhere('company_id', $user->company_id))
            ->first(['id', 'company_id']);
        if (! $row) {
            return response()->noContent();
        }

        $now = now();
        DB::table('platform_announcement_views')->insertOrIgnore([
            'announcement_id' => $row->id,
            'company_id' => $user->company_id,
            'user_id' => $user->id,
            'seen_at' => $now,
        ]);
        if ($type !== 'seen') {
            $column = $type === 'dismissed' ? 'dismissed_at' : 'clicked_at';
            DB::table('platform_announcement_views')
                ->where('announcement_id', $row->id)
                ->where('company_id', $user->company_id)
                ->whereNull($column)
                ->update([$column => $now]);
        }
        if ($type === 'dismissed' && $row->company_id !== null) {
            DB::table('platform_announcements')->where('id', $row->id)->whereNull('read_at')->update(['read_at' => $now]);
        }

        return response()->noContent();
    }

    /**
     * Alguém da loja fechou a mensagem que o admin mandou pra ela: marca como lida (a ficha da loja mostra).
     * Rota antiga (app aberto antes do /event): o app novo manda event com type=dismissed.
     */
    public function seen(Request $request, int $announcement)
    {
        // "Entrar como" (área admin) não conta como leitura da loja
        if ($this->impersonating($request)) {
            return response()->noContent();
        }

        DB::table('platform_announcements')
            ->where('id', $announcement)
            ->where('company_id', $request->user()->company_id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->noContent();
    }

    private function impersonating(Request $request): bool
    {
        return str_starts_with((string) $request->user()->currentAccessToken()?->name, 'impersonation:');
    }

    /** Lojas que recebem comunicados hoje: fora as bloqueadas e as marcadas para exclusão. */
    private function audienceCompanies()
    {
        return DB::table('companies')->whereNull('blocked_at')->whereNull('deletion_scheduled_for');
    }

    /** Datas com fuso (o banco guarda em UTC, sem fuso): sem isso a tela mostraria o horário deslocado. */
    private function present(object $row): object
    {
        foreach (['starts_at', 'ends_at', 'created_at', 'updated_at'] as $column) {
            $row->{$column} = $row->{$column} ? Carbon::parse($row->{$column}, 'UTC')->toIso8601String() : null;
        }

        return $row;
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'message' => ['nullable', 'string', 'max:1000'],
            'level' => ['required', Rule::in(['info', 'warning', 'success'])],
            'audience' => ['required', Rule::in(['all', 'free', 'essential', 'pro'])],
            // Endereço completo (https://…) ou uma tela do próprio app (/suporte, /divulgacao…)
            'link_url' => ['nullable', 'string', 'max:500', 'regex:~^(https?://[^\s]+|/(?!/)[^\s]*)$~i'],
            'link_label' => ['nullable', 'string', 'max:40'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'active' => ['required', 'boolean'],
        ], [
            'ends_at.after_or_equal' => 'O fim precisa ser depois do início.',
            'link_url.regex' => 'Use um endereço completo (https://…) ou uma tela do app começando com / (ex: /suporte).',
        ]);

        // A tela manda ISO com fuso ("2026-11-04T18:00:00.000Z"); o MySQL só aceita "2026-11-04 18:00:00" (UTC)
        foreach (['starts_at', 'ends_at'] as $column) {
            $data[$column] = ! empty($data[$column]) ? Carbon::parse($data[$column])->utc()->format('Y-m-d H:i:s') : null;
        }

        return $data;
    }
}
