<?php

namespace App\Services\Social;

use App\Models\Company;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Números dos posts publicados (social:metrics, de hora em hora). Atualiza mais nos primeiros dias, quando os números
 * mudam mais: até 2 dias depois de publicado, a cada 3 horas; depois, uma vez por dia, até 30 dias. Story some em
 * 24h e os números dele somem junto, então é lido de hora em hora nesse tempo.
 */
class SocialMetrics
{
    private const BATCH = 150;

    private const DAYS = 30;

    public function __construct(private InstagramApi $instagram, private InstagramAccounts $accounts, private FacebookApi $facebook) {}

    /** Devolve quantos posts atualizou. */
    public function run(?Carbon $now = null): int
    {
        $now ??= now();
        $posts = SocialPost::where('status', SocialPost::STATUS_PUBLISHED)
            ->whereNotNull('external_id')
            ->where('published_at', '>=', $now->copy()->subDays(self::DAYS))
            ->where(fn ($q) => $q->whereNull('metrics_at')->orWhere('metrics_at', '<=', $now->copy()->subHour()))
            ->orderByRaw('metrics_at is not null, metrics_at')
            ->limit(self::BATCH * 3)
            ->get()
            ->filter(fn (SocialPost $post) => $this->due($post, $now))
            ->take(self::BATCH);

        $accounts = SocialAccount::whereIn('company_id', $posts->pluck('company_id')->unique())->get()
            ->keyBy(fn (SocialAccount $a) => $a->company_id.':'.$a->network);

        $updated = 0;
        foreach ($posts as $post) {
            $account = $accounts->get($post->company_id.':'.$post->network);
            if ($account && $account->isActive() && $this->refresh($post, $account)) {
                $updated++;
            }
        }

        return $updated;
    }

    public function due(SocialPost $post, Carbon $now): bool
    {
        if (! $post->published_at) {
            return false;
        }
        $age = $post->published_at->diffInHours($now);
        if ($post->type === SocialPost::TYPE_STORY) {
            return $age <= 24;
        }
        $every = $age <= 48 ? 3 : 24;

        return ! $post->metrics_at || $post->metrics_at->lte($now->copy()->subHours($every));
    }

    public function refresh(SocialPost $post, SocialAccount $account): bool
    {
        try {
            $metrics = $post->network === SocialAccount::FACEBOOK
                ? $this->facebook->metrics($post->external_id, $account->access_token, $post->type)
                : $this->instagram->metrics($post->external_id, $this->accounts->token($account), $post->type);
        } catch (InstagramException $e) {
            if ($e->tokenInvalid()) {
                $this->accounts->failed($account, $e);
            }
            Log::info("Redes sociais: números do post {$post->id} não vieram: {$e->getMessage()}");
            // Não insiste a cada hora num post que a rede recusou (apagado no app, por exemplo)
            $post->forceFill(['metrics_at' => now()])->saveQuietly();

            return false;
        }

        // Story: depois de 24h a rede zera; fica o último número lido
        $post->forceFill(['metrics' => $metrics === [] ? $post->metrics : array_merge($post->metrics ?? [], $metrics), 'metrics_at' => now()])->saveQuietly();

        return true;
    }

    /** Resumo dos últimos dias para a tela: totais por rede e os posts com mais alcance (ou curtidas). */
    public function summary(Company $company, array $networks, int $days = 30): array
    {
        $posts = SocialPost::where('company_id', $company->id)
            ->whereIn('network', $networks)
            ->where('status', SocialPost::STATUS_PUBLISHED)
            ->where('published_at', '>=', now()->subDays($days))
            ->with('product:id,name')
            ->get();

        $keys = ['reach', 'likes', 'comments', 'saves', 'shares', 'views'];
        $total = fn ($list) => collect($keys)->mapWithKeys(fn ($k) => [$k => (int) $list->sum(fn ($p) => $p->metrics[$k] ?? 0)])->all();
        $score = fn (SocialPost $p) => ($p->metrics['reach'] ?? 0) * 1000 + ($p->metrics['likes'] ?? 0);

        return [
            'days' => $days,
            'posts' => $posts->count(),
            'totals' => $total($posts),
            'by_network' => collect($networks)->mapWithKeys(fn ($n) => [$n => ['posts' => $posts->where('network', $n)->count()] + $total($posts->where('network', $n))])->all(),
            'top' => $posts->filter(fn ($p) => ! empty($p->metrics))->sortByDesc($score)->take(5)->values(),
            'updated_at' => $posts->max('metrics_at')?->toIso8601String(),
        ];
    }
}
