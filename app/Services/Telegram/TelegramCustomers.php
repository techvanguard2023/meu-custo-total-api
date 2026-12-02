<?php

namespace App\Services\Telegram;

use App\Models\Company;
use App\Models\Customer;
use App\Models\TelegramCustomerLink;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Avisos ao cliente no Telegram (fase 3), pelo bot da plataforma. No Telegram o bot só fala com quem já falou com
 * ele, então o cliente liga uma vez: toca no link (t.me/<bot>?start=c_<código>) e aperta "Iniciar". O código guarda
 * a loja e o telefone; a partir daí, todo aviso que a loja manda pelo WhatsApp para esse telefone (etapa do pedido,
 * Pix, lembretes, carrinho, cupom, arte, código do "Meus pedidos"…) também chega no Telegram — ver WhatsAppMessenger.
 *
 * O link só nasce de quem já provou o telefone: o "Meus pedidos" (entrou com o código) ou a própria loja, que
 * manda o convite para o número do cliente.
 */
class TelegramCustomers
{
    public const PREFIX = 'c_';

    /** "Meus pedidos": a pessoa toca na hora. */
    public const PORTAL_TTL_MINUTES = 15;

    /** Convite mandado pela loja: o cliente pode abrir dias depois. */
    public const INVITE_TTL_DAYS = 7;

    public function __construct(private TelegramClient $client, private TelegramAlerts $alerts) {}

    /** Bot da plataforma configurado e loja no Pro (os avisos automáticos ao cliente são do Pro, como no WhatsApp). */
    public function availableFor(Company $company): bool
    {
        return $this->alerts->available() && $company->isPro();
    }

    public function link(Company $company, ?string $phone): ?TelegramCustomerLink
    {
        $key = Customer::phoneKey($phone);

        return $key === null ? null : TelegramCustomerLink::where('company_id', $company->id)->where('phone_key', $key)->first();
    }

    /** Link do bot com o código (loja + telefone). */
    public function linkUrl(Company $company, string $phoneKey, \DateTimeInterface $expires): string
    {
        $code = self::PREFIX.Str::random(30);
        Cache::put($this->codeKey($code), ['company' => $company->id, 'phone' => $phoneKey], $expires);

        return 'https://t.me/'.$this->alerts->username().'?start='.$code;
    }

    public function unlink(Company $company, string $phoneKey): void
    {
        TelegramCustomerLink::where('company_id', $company->id)->where('phone_key', $phoneKey)->delete();
    }

    /** "/parar" no bot: desliga os avisos de todas as lojas para essa conversa. */
    public function unlinkChat(int $chatId): int
    {
        return TelegramCustomerLink::where('chat_id', $chatId)->delete();
    }

    /**
     * "/start c_<código>": liga o telefone à conversa. Devolve a resposta do bot (null = o código não é de cliente,
     * quem chamou trata como código do dono).
     */
    public function handleStart(int $chatId, string $code, array $from): ?string
    {
        if (! str_starts_with($code, self::PREFIX)) {
            return null;
        }

        $data = Cache::pull($this->codeKey($code));
        $company = is_array($data) ? Company::find($data['company']) : null;
        if (! $company) {
            return 'Esse link expirou. Peça um novo para a loja, ou abra "Meus pedidos" no catálogo e toque em "Receber avisos no Telegram".';
        }

        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')) ?: (isset($from['username']) ? '@'.$from['username'] : null);
        TelegramCustomerLink::updateOrCreate(
            ['company_id' => $company->id, 'phone_key' => $data['phone']],
            ['chat_id' => $chatId, 'name' => $name !== null ? mb_substr($name, 0, 255) : null],
        );

        return "✅ Pronto! Os avisos dos seus pedidos na *{$company->name}* vão chegar aqui: andamento, pagamento, entrega e lembretes.\n\nPara parar, mande /parar.";
    }

    /** Texto (com a marcação do WhatsApp) para o Telegram do cliente, se ele ligou. Nunca derruba quem chamou. */
    public function send(Company $company, ?string $phone, string $message): bool
    {
        $link = $this->target($company, $phone);
        if (! $link) {
            return false;
        }

        return $this->attempt($company, $link, fn () => $this->client->sendMessage(
            $this->alerts->token(),
            $link->chat_id,
            TelegramFormat::fromWhatsApp($this->withStore($company, $message, TelegramClient::TEXT_LIMIT)),
            false,
        ));
    }

    /** Imagem com legenda (se a imagem não passar, vai só o texto). */
    public function sendImage(Company $company, ?string $phone, string $bytes, string $filename, ?string $caption): bool
    {
        $link = $this->target($company, $phone);
        if (! $link) {
            return false;
        }

        $captionText = $caption !== null && $caption !== '' ? $this->withStore($company, $caption, TelegramClient::TEXT_LIMIT) : null;
        // Legenda comprida demais pra foto: foto sem legenda e o texto em seguida
        $fits = $captionText === null || TelegramFormat::visibleLength(TelegramFormat::fromWhatsApp($captionText)) <= TelegramClient::CAPTION_LIMIT;

        $photo = $this->attempt($company, $link, fn () => $this->client->sendPhoto(
            $this->alerts->token(),
            $link->chat_id,
            $bytes,
            $filename,
            $fits && $captionText !== null ? TelegramFormat::fromWhatsApp($captionText) : null,
        ));
        if (! $link->exists) {
            return false; // bloqueou o bot
        }
        if ($photo && $fits) {
            return true;
        }

        return $captionText !== null ? $this->send($company, $phone, $caption) : $photo;
    }

    /** Sequência do WhatsAppMessenger::deliverMessages (ex.: QR Code do Pix e depois o código). true se algo chegou. */
    public function deliverMessages(Company $company, ?string $phone, array $messages): bool
    {
        if (! $this->target($company, $phone)) {
            return false;
        }

        $sent = false;
        foreach ($messages as $message) {
            $sent = (($message['type'] ?? '') === 'image'
                ? $this->sendImage($company, $phone, base64_decode((string) $message['data']), (string) ($message['filename'] ?? 'imagem.png'), $message['caption'] ?? null)
                : $this->send($company, $phone, (string) $message['text'])) || $sent;
        }

        return $sent;
    }

    private function target(Company $company, ?string $phone): ?TelegramCustomerLink
    {
        return $this->availableFor($company) ? $this->link($company, $phone) : null;
    }

    private function withStore(Company $company, string $message, int $limit): string
    {
        // Um bot para todas as lojas: o nome da loja vai em cima
        $text = "🏪 *{$company->name}*\n{$message}";

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1).'…' : $text;
    }

    private function attempt(Company $company, TelegramCustomerLink $link, callable $call): bool
    {
        try {
            $call();

            return true;
        } catch (TelegramException $e) {
            // Bloqueou o bot ou apagou a conversa: não adianta continuar tentando
            if ($e->getCode() === 403 || ($e->getCode() === 400 && str_contains(strtolower($e->getMessage()), 'chat not found'))) {
                $link->delete();
            }
            Log::warning("Aviso ao cliente no Telegram não enviado (empresa {$company->id}): {$e->getMessage()}");

            return false;
        }
    }

    private function codeKey(string $code): string
    {
        return 'telegram-customer-link:'.$code;
    }
}
