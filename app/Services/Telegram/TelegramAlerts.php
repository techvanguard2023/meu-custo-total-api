<?php

namespace App\Services\Telegram;

use App\Models\Company;
use App\Models\Quote;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Avisos da loja no Telegram do dono, pelo bot da plataforma (PLATFORM_TELEGRAM_BOT_TOKEN). Não depende do WhatsApp
 * da loja estar conectado: é a API oficial do Telegram.
 *
 * Ligar: o app gera um link t.me/<bot>?start=<código> (vale 15 min); o dono toca em "Iniciar" e o Telegram manda
 * "/start <código>" pro bot — pelo webhook (produção) ou pela leitura das atualizações (sem webhook, ex: local).
 */
class TelegramAlerts
{
    private const CODE_TTL_MINUTES = 15;

    private const OFFSET_KEY = 'telegram-platform:updates-offset';

    public function __construct(private TelegramClient $client) {}

    /** O bot da plataforma está configurado (sem ele, o cartão nem aparece). */
    public function available(): bool
    {
        return $this->token() !== '' && $this->username() !== '';
    }

    public function token(): string
    {
        return (string) config('services.telegram.platform_token');
    }

    public function username(): string
    {
        return ltrim((string) config('services.telegram.platform_username'), '@');
    }

    /** Com webhook as atualizações chegam sozinhas; sem ele, o app lê quando a pessoa clica em "Já conectei". */
    public function usesWebhook(): bool
    {
        return (string) config('services.telegram.webhook_secret') !== '';
    }

    public function linked(Company $company): bool
    {
        return $company->telegram_alerts_chat_id !== null;
    }

    /** Link de "Conectar meu Telegram": abre o bot com o código da loja. */
    public function linkUrl(Company $company): string
    {
        $code = Str::random(32);
        Cache::put($this->codeKey($code), $company->id, now()->addMinutes(self::CODE_TTL_MINUTES));

        return 'https://t.me/'.$this->username().'?start='.$code;
    }

    public function unlink(Company $company): void
    {
        $company->forceFill(['telegram_alerts_chat_id' => null, 'telegram_alerts_name' => null, 'telegram_alerts_linked_at' => null])->save();
    }

    /** Sem webhook: lê as atualizações novas do bot (quem acabou de apertar "Iniciar"). */
    public function poll(): void
    {
        if (! $this->available() || $this->usesWebhook()) {
            return;
        }

        try {
            $updates = $this->client->getUpdates($this->token(), Cache::get(self::OFFSET_KEY), ['message']);
        } catch (TelegramException $e) {
            Log::warning("Telegram da plataforma: leitura das atualizações falhou: {$e->getMessage()}");

            return;
        }

        foreach ($updates as $update) {
            Cache::forever(self::OFFSET_KEY, (int) $update['update_id'] + 1);
            $this->handle($update);
        }
    }

    /** Uma atualização do bot (webhook ou leitura): "/start <código>" liga a loja; "/parar" desliga. */
    public function handle(array $update): void
    {
        $message = $update['message'] ?? null;
        if (! $message || ($message['chat']['type'] ?? '') !== 'private') {
            return;
        }

        $chatId = (int) $message['chat']['id'];
        $text = trim((string) ($message['text'] ?? ''));

        // Entrar no "Meus pedidos" pelo Telegram (fase 4): o contato compartilhado confirma o número
        if (isset($message['contact'])) {
            app(TelegramPortalLogin::class)->handleContact($chatId, $message);

            return;
        }

        if (preg_match('/^\/start(?:@\w+)?\s+([A-Za-z0-9_-]{8,64})$/', $text, $m)) {
            // Login do "Meus pedidos" (fase 4; código l_…)
            if (app(TelegramPortalLogin::class)->handleStart($chatId, $m[1])) {
                return;
            }

            // Cliente da loja ligando os avisos dos pedidos (fase 3; código c_…)
            $customerReply = app(TelegramCustomers::class)->handleStart($chatId, $m[1], $message['from'] ?? []);
            if ($customerReply !== null) {
                $this->reply($chatId, $customerReply);

                return;
            }

            $companyId = Cache::pull($this->codeKey($m[1]));
            $company = $companyId ? Company::find($companyId) : null;
            if (! $company) {
                $this->reply($chatId, 'Esse link expirou. No Meu Custo Total, abra Integrações → Avisos no Telegram e toque em "Conectar meu Telegram" de novo.');

                return;
            }

            $from = $message['from'] ?? [];
            $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')) ?: (isset($from['username']) ? '@'.$from['username'] : 'Telegram');
            $company->forceFill([
                'telegram_alerts_chat_id' => $chatId,
                'telegram_alerts_name' => mb_substr($name, 0, 255),
                'telegram_alerts_linked_at' => now(),
            ])->save();

            $this->reply($chatId, "✅ Pronto! Os avisos da loja *{$company->name}* vão chegar aqui: pedido novo, estoque baixo, meta batida, arte respondida e pedido de atendimento.\n\nPara parar, mande /parar ou desconecte em Integrações.");

            return;
        }

        if (preg_match('/^\/(parar|stop)\b/i', $text)) {
            $stores = Company::where('telegram_alerts_chat_id', $chatId)->get();
            $stores->each(fn (Company $c) => $this->unlink($c));
            $orders = app(TelegramCustomers::class)->unlinkChat($chatId);
            $this->reply($chatId, match (true) {
                $stores->isEmpty() && $orders === 0 => 'Nenhuma loja manda avisos para cá.',
                $stores->isEmpty() => 'Pronto, os avisos dos seus pedidos pararam. Para voltar, toque de novo no link da loja.',
                default => 'Pronto, os avisos pararam. Para voltar, conecte de novo em Integrações → Avisos no Telegram.',
            });

            return;
        }

        $this->reply($chatId, "Eu mando avisos de lojas que usam o Meu Custo Total.\n\n"
            ."*Cliente:* para receber os avisos dos seus pedidos, toque no link que a loja mandou ou em \"Receber avisos no Telegram\" em Meus pedidos, no catálogo.\n"
            .'*Lojista:* abra Integrações → Avisos no Telegram e toque em "Conectar meu Telegram".');
    }

    /**
     * Manda um aviso pro Telegram do dono (texto com a marcação do WhatsApp; vai com o nome da loja em cima, porque
     * o mesmo bot atende todas as lojas). Falha aqui nunca derruba quem chamou.
     */
    public function send(Company $company, string $message): bool
    {
        if (! $this->available() || ! $company->isPro() || ! $this->linked($company)) {
            return false;
        }

        $text = "🏪 *{$company->name}*\n{$message}";
        if (mb_strlen($text) > TelegramClient::TEXT_LIMIT) {
            $text = mb_substr($text, 0, TelegramClient::TEXT_LIMIT - 1).'…';
        }

        try {
            $this->client->sendMessage($this->token(), $company->telegram_alerts_chat_id, TelegramFormat::fromWhatsApp($text), false);

            return true;
        } catch (TelegramException $e) {
            // Bloqueou o bot ou apagou a conversa: não adianta continuar tentando
            $gone = $e->getCode() === 403 || ($e->getCode() === 400 && str_contains(strtolower($e->getMessage()), 'chat not found'));
            if ($gone) {
                $this->unlink($company);
            }
            Log::warning("Aviso no Telegram não enviado (empresa {$company->id}): {$e->getMessage()}");

            return false;
        }
    }

    /** Pedido novo que chegou sem o lojista lançar (bot do WhatsApp, catálogo, integração). */
    public function newOrder(Company $company, Collection $quotes): void
    {
        $first = $quotes->first();
        if (! $first instanceof Quote) {
            return;
        }

        $first->loadMissing('customer');
        $total = (float) $quotes->sum(fn (Quote $q) => (float) $q->final_price);
        $lines = [
            '🛍️ *Pedido novo*'.($quotes->count() > 1 ? " ({$quotes->count()} partes)" : '')." — #{$first->id}",
            'Cliente: '.($first->customer?->name ?: 'não informado'),
            'Total: R$ '.number_format($total, 2, ',', '.'),
            'Ver: '.rtrim((string) config('services.frontend_url'), '/').'/production',
        ];

        $this->send($company, implode("\n", $lines));
    }

    private function reply(int $chatId, string $text): void
    {
        try {
            $this->client->sendMessage($this->token(), $chatId, TelegramFormat::fromWhatsApp($text), false);
        } catch (TelegramException $e) {
            Log::info("Telegram da plataforma: resposta não enviada: {$e->getMessage()}");
        }
    }

    private function codeKey(string $code): string
    {
        return 'telegram-alerts-link:'.$code;
    }
}
