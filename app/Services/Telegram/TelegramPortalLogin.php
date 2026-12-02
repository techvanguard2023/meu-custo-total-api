<?php

namespace App\Services\Telegram;

use App\Models\Company;
use App\Models\Customer;
use App\Models\TelegramCustomerLink;
use App\Services\CustomerPortal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Entrar no "Meus pedidos" pelo Telegram (fase 4), sem digitar código:
 *  1. a página pede um código de login e abre t.me/<bot>?start=l_<código>;
 *  2. no bot, a pessoa toca em "Compartilhar meu contato" — o Telegram manda o número da própria conta (conferimos
 *     que o contato é de quem está falando), então o número vem confirmado pelo Telegram;
 *  3. se esse número tem cadastro na loja, a sessão do "Meus pedidos" é criada e a página (que fica conferindo o
 *     código) entra sozinha. De quebra, os avisos dos pedidos passam a chegar nessa conversa (TelegramCustomers).
 *
 * O bot pede o toque no botão com o nome da loja e o aviso "só toque se foi você que pediu", para ninguém aprovar o
 * login de outra pessoa sem perceber.
 */
class TelegramPortalLogin
{
    public const PREFIX = 'l_';

    public const TTL_MINUTES = 10;

    public function __construct(
        private TelegramClient $client,
        private TelegramAlerts $alerts,
        private TelegramCustomers $customers,
        private CustomerPortal $portal,
    ) {}

    /** Bot da plataforma, loja Pro e "Meus pedidos" disponível. */
    public function available(Company $company): bool
    {
        return $this->customers->availableFor($company) && CustomerPortal::isAvailable($company);
    }

    /** @return array{code: string, url: string} */
    public function start(Company $company): array
    {
        $code = self::PREFIX.Str::random(30);
        Cache::put($this->loginKey($code), ['company' => $company->id, 'status' => 'pending'], now()->addMinutes(self::TTL_MINUTES));

        return ['code' => $code, 'url' => 'https://t.me/'.$this->alerts->username().'?start='.$code];
    }

    /**
     * Situação para a página: pending | approved (com o token da sessão, entregue uma vez só) | not_customer | expired.
     */
    public function status(Company $company, string $code): array
    {
        $data = Cache::get($this->loginKey($code));
        if (! is_array($data) || (int) $data['company'] !== $company->id) {
            return ['status' => 'expired'];
        }
        if ($data['status'] === 'approved') {
            Cache::forget($this->loginKey($code));

            return ['status' => 'approved', 'token' => $data['token']];
        }

        return ['status' => $data['status']];
    }

    /** "/start l_<código>": pede o contato. false = o código não é de login. */
    public function handleStart(int $chatId, string $code): bool
    {
        if (! str_starts_with($code, self::PREFIX)) {
            return false;
        }

        $data = Cache::get($this->loginKey($code));
        $company = is_array($data) && $data['status'] === 'pending' ? Company::find($data['company']) : null;
        if (! $company) {
            $this->reply($chatId, 'Esse link de entrada expirou. Volte para "Meus pedidos" no site da loja e toque em "Entrar pelo Telegram" de novo.', ['remove_keyboard' => true]);

            return true;
        }

        Cache::put($this->chatKey($chatId), $code, now()->addMinutes(self::TTL_MINUTES));
        $this->reply($chatId, "🔐 Entrar em *Meus pedidos* da *{$company->name}*\n\nToque em *Compartilhar meu contato* aqui embaixo para confirmar o seu número.\n\nSó toque se foi você que pediu para entrar agora, no site da loja.", [
            'keyboard' => [[['text' => '📱 Compartilhar meu contato', 'request_contact' => true]]],
            'resize_keyboard' => true,
            'one_time_keyboard' => true,
        ]);

        return true;
    }

    /** Contato compartilhado: confere o número e libera a entrada. */
    public function handleContact(int $chatId, array $message): void
    {
        $removeKeyboard = ['remove_keyboard' => true];
        $code = Cache::get($this->chatKey($chatId));
        $data = $code ? Cache::get($this->loginKey($code)) : null;
        $company = is_array($data) && $data['status'] === 'pending' ? Company::find($data['company']) : null;
        if (! $company) {
            Cache::forget($this->chatKey($chatId));
            $this->reply($chatId, 'Para entrar, abra "Meus pedidos" no site da loja e toque em "Entrar pelo Telegram".', $removeKeyboard);

            return;
        }

        // Só vale o contato da própria conta (não o de outra pessoa da agenda)
        $contact = $message['contact'];
        if ((int) ($contact['user_id'] ?? 0) !== (int) ($message['from']['id'] ?? -1)) {
            $this->reply($chatId, 'Toque no botão *Compartilhar meu contato* para mandar o seu próprio número.');

            return;
        }

        Cache::forget($this->chatKey($chatId));
        $phoneKey = Customer::phoneKey((string) ($contact['phone_number'] ?? ''));
        $expires = now()->addMinutes(self::TTL_MINUTES);

        if ($phoneKey === null || $this->portal->customerIds($company, $phoneKey)->isEmpty()) {
            Cache::put($this->loginKey($code), ['company' => $company->id, 'status' => 'not_customer'], $expires);
            $this->reply($chatId, "Esse número não tem pedidos na *{$company->name}*. Se você usa outro número para pedir, entre pelo código no WhatsApp.", $removeKeyboard);
            Log::info("Login pelo Telegram recusado (empresa {$company->id}): número final ".substr((string) $phoneKey, -4).' não é cliente');

            return;
        }

        $token = $this->portal->createSession($company, $phoneKey);
        Cache::put($this->loginKey($code), ['company' => $company->id, 'status' => 'approved', 'token' => $token], $expires);

        // Já que entrou pelo Telegram, os avisos dos pedidos passam a chegar aqui também
        $from = $message['from'] ?? [];
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')) ?: null;
        TelegramCustomerLink::updateOrCreate(
            ['company_id' => $company->id, 'phone_key' => $phoneKey],
            ['chat_id' => $chatId, 'name' => $name !== null ? mb_substr($name, 0, 255) : null],
        );

        $this->reply($chatId, "✅ Pronto! Pode voltar para o site da *{$company->name}*: você já entrou em Meus pedidos.\n\nOs avisos dos seus pedidos também vão chegar aqui. Para parar, mande /parar.", $removeKeyboard);
    }

    private function reply(int $chatId, string $text, ?array $markup = null): void
    {
        try {
            $this->client->sendMessage($this->alerts->token(), $chatId, TelegramFormat::fromWhatsApp($text), false, $markup);
        } catch (TelegramException $e) {
            Log::info("Telegram da plataforma: resposta do login não enviada: {$e->getMessage()}");
        }
    }

    private function loginKey(string $code): string
    {
        return 'telegram-portal-login:'.$code;
    }

    private function chatKey(int $chatId): string
    {
        return 'telegram-portal-login-chat:'.$chatId;
    }
}
