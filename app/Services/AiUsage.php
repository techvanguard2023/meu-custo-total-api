<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Quanto cada loja usa de IA, por dia. Só mede: nada aqui bloqueia o uso, e uma falha ao gravar nunca derruba o bot.
 *
 *  - bot_replies: respostas do bot. O n8n consulta o aceite de ofertas uma vez por resposta, logo antes de chamar a
 *    IA (já passou pela pausa e pelo bot desligado): é essa consulta que conta.
 *  - bot_conversations: clientes diferentes atendidos no dia.
 *  - texts: textos de oferta, achadinho e legenda.
 */
class AiUsage
{
    public function __construct(private PlatformFinance $finance) {}

    public function botReply(Company $company, string $phone): void
    {
        $this->safely($company, function () use ($company, $phone) {
            $day = now()->toDateString();
            $customer = sha1(preg_replace('/\D/', '', $phone));
            $new = Cache::add("ai-usage-conversation:{$company->id}:{$day}:{$customer}", true, now()->endOfDay());
            $this->increment($company, ...($new ? ['bot_replies', 'bot_conversations'] : ['bot_replies']));
        });
    }

    public function text(Company $company): void
    {
        $this->safely($company, fn () => $this->increment($company, 'texts'));
    }

    /** Uso do mês (YYYY-MM), da loja que mais usou para a que menos usou. */
    public function month(string $month): array
    {
        $start = Carbon::createFromFormat('Y-m-d', "{$month}-01")->startOfDay();
        $since = DB::table('ai_usage_days')->min('date');
        $rows = DB::table('ai_usage_days')
            ->join('companies', 'companies.id', '=', 'ai_usage_days.company_id')
            ->whereBetween('date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])
            ->groupBy('companies.id', 'companies.name', 'companies.plan')
            ->selectRaw('companies.id, companies.name, companies.plan, SUM(bot_replies) AS replies, SUM(bot_conversations) AS conversations, SUM(texts) AS texts')
            ->orderByDesc('replies')->orderByDesc('texts')->get();
        $replies = (int) $rows->sum('replies');

        // Gasto do mês na OpenAI dividido pelas respostas. Sem o mês inteiro medido, a conta sairia inflada: fica vazia.
        $complete = $since !== null && $since <= $start->toDateString();
        $openAi = collect($this->finance->monthly())->firstWhere('month', $month)['openai'] ?? 0;
        $perReply = $complete && $replies > 0 && $openAi > 0 ? $openAi / $replies : null;

        return [
            'month' => $month,
            'since' => $since,
            'complete' => $complete,
            'replies' => $replies,
            'conversations' => (int) $rows->sum('conversations'),
            'texts' => (int) $rows->sum('texts'),
            'cost_per_reply' => $perReply !== null ? round($perReply, 4) : null,
            'stores' => $rows->map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => $r->name,
                'plan' => $r->plan,
                'replies' => (int) $r->replies,
                'conversations' => (int) $r->conversations,
                'texts' => (int) $r->texts,
                'cost' => $perReply !== null ? round($perReply * $r->replies, 2) : null,
            ])->all(),
        ];
    }

    /** Soma 1 em cada coluna do dia, sem perder contagem quando chegam duas mensagens juntas. */
    private function increment(Company $company, string ...$columns): void
    {
        $update = [];
        foreach ($columns as $column) {
            $update[$column] = DB::raw("{$column} + 1");
        }
        DB::table('ai_usage_days')->upsert(
            [['company_id' => $company->id, 'date' => now()->toDateString()] + array_fill_keys($columns, 1)],
            ['company_id', 'date'],
            $update
        );
    }

    private function safely(Company $company, callable $record): void
    {
        try {
            $record();
        } catch (Throwable $e) {
            Log::warning("Uso da IA não registrado (loja {$company->id}): {$e->getMessage()}");
        }
    }
}
