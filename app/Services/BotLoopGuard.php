<?php

namespace App\Services;

use App\Models\Company;
use App\Models\WhatsappHandoff;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Trava contra conversa entre robôs: o atendimento automático de outra empresa responde a cada mensagem do bot, o bot
 * responde de volta e os dois não param (aconteceu com o assistente da Claro, uma resposta a cada 5 segundos).
 *
 * O n8n consulta a pausa uma vez por mensagem recebida, antes de responder: aqui contamos essas consultas. Passou do
 * ritmo de uma pessoa, a conversa é pausada como no atendimento humano e a loja é avisada.
 */
class BotLoopGuard
{
    /** [mensagens, em quantos segundos]: o primeiro pega o robô rápido; o segundo, o que responde devagar. */
    private const LIMITS = [[12, 120], [40, 1800]];

    /** Mensagens coladas (álbum de fotos, texto quebrado em várias) contam como uma só. */
    private const BURST_SECONDS = 3;

    public const REASON = 'O bot parou porque recebeu mensagens demais em pouco tempo: pode ser o atendimento automático de outra empresa. Se for um cliente, continue a conversa por aqui ou reative o bot.';

    public function __construct(private HumanHandoff $handoff) {}

    /** Conta a mensagem; devolve a pausa quando a conversa passou do limite, senão null. */
    public function hit(Company $company, string $phone, ?WhatsappHandoff $previous = null): ?WhatsappHandoff
    {
        $key = "bot-loop:{$company->id}:{$phone}";
        $now = now()->getTimestamp();
        $window = max(array_column(self::LIMITS, 1));
        $hits = array_values(array_filter((array) Cache::get($key, []), fn ($t) => $t > $now - $window));

        if ($hits !== [] && $now - end($hits) < self::BURST_SECONDS) {
            return null;
        }
        $hits[] = $now;

        foreach (self::LIMITS as [$max, $seconds]) {
            if (count(array_filter($hits, fn ($t) => $t > $now - $seconds)) < $max) {
                continue;
            }
            // Zera a contagem: quando a pausa acabar (ou a loja reativar), a conversa começa do zero
            Cache::forget($key);
            Log::warning("Bot pausado por excesso de mensagens: loja {$company->id}, {$max} em {$seconds}s.");

            return $this->handoff->start($company, $phone, $previous?->customer_name, self::REASON);
        }
        Cache::put($key, $hits, $window);

        return null;
    }
}
