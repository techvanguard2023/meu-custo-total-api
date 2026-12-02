<?php

namespace App\Services\Telegram;

use App\Models\Company;
use App\Models\TelegramBotContact;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Atendimento pelo bot da loja no Telegram (fase 5), com o MESMO fluxo do n8n que atende no WhatsApp:
 *
 *  - Entrada: o Telegram manda as mensagens do bot da loja para o webhook dela (segredo por loja). Mensagens de grupos
 *    e canais seguem para o TelegramBot (ofertas, fase 1); as conversas privadas são repassadas ao webhook do fluxo no
 *    mesmo formato que o WAHA manda (event "message", payload com from/body/media/_data.Info), com o chatId "tg:<id>".
 *    Assim o fluxo não precisa entender um formato novo.
 *  - Telefone: no Telegram o bot não recebe o telefone. Na primeira conversa o bot pede "Compartilhar meu contato";
 *    com ele, pedido, cashback e atendimento humano funcionam pelo telefone, como no WhatsApp.
 *  - Saída: os nós de envio do fluxo mandam para /api/v1/bot/telegram/sendText|sendImage (mesmo corpo do WAHA) quando
 *    o chatId começa com "tg:" — ver BotTelegramSendController.
 */
class TelegramAttendance
{
    public const CHAT_PREFIX = 'tg:';

    private const PENDING_MINUTES = 30;

    public function __construct(private TelegramClient $client, private TelegramBot $bot) {}

    /** Webhook do fluxo do bot no n8n configurado e endereço público https (o Telegram só chama https). */
    public function configured(): bool
    {
        return (string) config('services.n8n.bot_webhook') !== '' && str_starts_with($this->publicBase(), 'https://');
    }

    public function available(Company $company): bool
    {
        return $this->configured() && $this->bot->connected($company);
    }

    public function enabled(Company $company): bool
    {
        return (bool) $company->telegram_bot_attendance && $this->bot->connected($company);
    }

    /** Liga: registra o webhook do bot da loja (daqui em diante as atualizações chegam sozinhas). */
    public function enable(Company $company): Company
    {
        abort_unless($this->configured(), 422, 'O atendimento pelo Telegram ainda não está disponível.');
        $token = $this->bot->token($company);
        abort_unless($token && $company->isPro(), 422, 'Conecte o bot do Telegram da loja primeiro.');

        $secret = Str::random(48);
        try {
            $this->client->call($token, 'setWebhook', [
                'url' => $this->publicBase()."/api/v1/telegram/bots/{$company->id}/webhook",
                'secret_token' => $secret,
                'allowed_updates' => TelegramBot::ALLOWED_UPDATES,
            ]);
        } catch (TelegramException $e) {
            throw ValidationException::withMessages(['telegram' => $e->unauthorized()
                ? 'O Telegram não reconheceu a chave do bot. Conecte o bot de novo.'
                : 'Não foi possível ligar o atendimento agora. Tente de novo em alguns minutos.']);
        }

        $company->forceFill(['telegram_bot_attendance' => true, 'telegram_webhook_secret' => $secret])->save();

        return $company->fresh();
    }

    /** Desliga: tira o webhook (o "Procurar" grupos volta a ler as atualizações sob demanda). */
    public function disable(Company $company): Company
    {
        $token = $this->bot->token($company);
        if ($token) {
            try {
                $this->client->deleteWebhook($token);
            } catch (TelegramException $e) {
                Log::info("Telegram: webhook do bot da loja não removido (empresa {$company->id}): {$e->getMessage()}");
            }
        }
        $company->forceFill(['telegram_bot_attendance' => false, 'telegram_webhook_secret' => null])->save();

        return $company->fresh();
    }

    /** Uma atualização do bot da loja (webhook). */
    public function handle(Company $company, array $update): void
    {
        // Grupos e canais (ofertas): mesmo tratamento da leitura sob demanda
        $this->bot->handleUpdate($company, $update);

        $message = $update['message'] ?? null;
        if (! $message || ($message['chat']['type'] ?? '') !== 'private' || ($message['from']['is_bot'] ?? false) || ! $this->enabled($company)) {
            return;
        }

        $chatId = (int) $message['chat']['id'];

        if (isset($message['contact'])) {
            $this->handleContact($company, $chatId, $message);

            return;
        }

        $contact = TelegramBotContact::where('company_id', $company->id)->where('chat_id', $chatId)->first();
        if (! $contact) {
            // Primeira conversa: guarda a mensagem e pede o contato (ela segue para o fluxo depois)
            Cache::put($this->pendingKey($company, $chatId), $message, now()->addMinutes(self::PENDING_MINUTES));
            $this->reply($company, $chatId, "Olá! Este é o atendimento da *{$company->name}* aqui no Telegram 😊\n\nPara continuar, toque em *Compartilhar meu contato* aqui embaixo: assim a gente encontra os seus pedidos e consegue falar com você também pelo WhatsApp, se precisar.", [
                'keyboard' => [[['text' => '📱 Compartilhar meu contato', 'request_contact' => true]]],
                'resize_keyboard' => true,
                'one_time_keyboard' => true,
            ]);

            return;
        }

        $this->forward($company, $contact, $message);
    }

    /** Resposta do fluxo (texto com a marcação do WhatsApp). */
    public function sendText(Company $company, int $chatId, string $text): array
    {
        $result = [];
        // Texto acima do limite do Telegram: vai em partes (cortadas antes de virar HTML, para não quebrar as marcações)
        foreach (mb_str_split($text, TelegramClient::TEXT_LIMIT - 500) ?: [''] as $part) {
            $result = $this->client->sendMessage($this->token($company), $chatId, TelegramFormat::fromWhatsApp($part), true, ['remove_keyboard' => true]);
        }

        return $result;
    }

    /**
     * Foto do fluxo: file.url (foto do produto) ou file.data (QR Code do Pix, base64). Legenda grande demais para foto
     * vai como texto logo depois.
     */
    public function sendImage(Company $company, int $chatId, array $file, ?string $caption): array
    {
        $token = $this->token($company);
        $html = $caption !== null && trim($caption) !== '' ? TelegramFormat::fromWhatsApp($caption) : null;
        $fits = $html === null || TelegramFormat::visibleLength($html) <= TelegramClient::CAPTION_LIMIT;

        if (! empty($file['url'])) {
            abort_unless(preg_match('~^https?://~i', (string) $file['url']), 422, 'URL da foto inválida.');
            $result = $this->client->call($token, 'sendPhoto', array_filter([
                'chat_id' => $chatId,
                'photo' => (string) $file['url'],
                'caption' => $fits ? $html : null,
                'parse_mode' => $fits && $html !== null ? 'HTML' : null,
            ], fn ($v) => $v !== null));
        } else {
            $bytes = base64_decode((string) ($file['data'] ?? ''), true);
            abort_if($bytes === false || $bytes === '', 422, 'Imagem inválida.');
            $result = $this->client->sendPhoto($token, $chatId, $bytes, (string) ($file['filename'] ?? 'imagem.png'), $fits ? $html : null);
        }

        if (! $fits) {
            $this->client->sendMessage($token, $chatId, $html, false);
        }

        return $result;
    }

    /** Arquivo de uma mensagem (áudio, foto) para o fluxo baixar — o link do Telegram tem a chave do bot, este não. */
    public function download(Company $company, string $fileId): array
    {
        $token = $this->token($company);
        $file = $this->client->call($token, 'getFile', ['file_id' => $fileId]);
        $path = (string) ($file['file_path'] ?? '');
        abort_if($path === '', 404);

        $response = Http::timeout(30)->get(rtrim((string) config('services.telegram.api_url', 'https://api.telegram.org'), '/')."/file/bot{$token}/{$path}");
        abort_unless($response->successful(), 404);

        return [$response->body(), $response->header('Content-Type') ?: 'application/octet-stream'];
    }

    /** Nome da "sessão" que o fluxo usa (X-Bot-Session e catálogo): a do WhatsApp ou, sem ela, o endereço da loja. */
    public static function sessionFor(Company $company): string
    {
        return (string) ($company->whatsapp_session_name ?: $company->slug);
    }

    private function handleContact(Company $company, int $chatId, array $message): void
    {
        $contact = $message['contact'];
        // Só vale o contato da própria conta
        if ((int) ($contact['user_id'] ?? 0) !== (int) ($message['from']['id'] ?? -1)) {
            $this->reply($company, $chatId, 'Toque no botão *Compartilhar meu contato* para mandar o seu próprio número.');

            return;
        }

        $from = $message['from'] ?? [];
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')) ?: null;
        $record = TelegramBotContact::updateOrCreate(
            ['company_id' => $company->id, 'chat_id' => $chatId],
            [
                'phone' => preg_replace('/\D/', '', (string) ($contact['phone_number'] ?? '')),
                'name' => $name !== null ? mb_substr($name, 0, 255) : null,
                'username' => $from['username'] ?? null,
            ],
        );

        $pending = Cache::pull($this->pendingKey($company, $chatId));
        $first = trim((string) ($from['first_name'] ?? ''));
        $this->reply($company, $chatId, 'Obrigado'.($first !== '' ? ", {$first}" : '').'! '.($pending ? 'Já vou te responder.' : 'Pode mandar a sua mensagem.'), ['remove_keyboard' => true]);

        if (is_array($pending)) {
            $this->forward($company, $record, $pending);
        }
    }

    /** Repassa a mensagem ao fluxo do n8n no formato do WAHA. */
    private function forward(Company $company, TelegramBotContact $contact, array $message): void
    {
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        // "/start" do Telegram (botão Iniciar) é um oi
        if (preg_match('~^/start\b~', $text)) {
            $text = 'Olá';
        }

        [$hasMedia, $media] = $this->media($company, $message);
        if ($text === '' && ! $hasMedia) {
            return;
        }

        $payload = [
            'event' => 'message',
            'session' => self::sessionFor($company),
            'payload' => [
                'id' => "tg:{$company->id}:{$contact->chat_id}:".($message['message_id'] ?? Str::random(8)),
                'from' => self::CHAT_PREFIX.$contact->chat_id,
                'fromMe' => false,
                'source' => 'telegram',
                'body' => $text,
                'hasMedia' => $hasMedia,
                'media' => $media,
                '_data' => ['Info' => [
                    'SenderAlt' => $contact->phone,
                    'PushName' => $contact->name ?: ($message['from']['first_name'] ?? ''),
                    'IsGroup' => false,
                ]],
            ],
        ];

        try {
            Http::timeout(10)->asJson()->post((string) config('services.n8n.bot_webhook'), $payload)->throw();
        } catch (\Throwable $e) {
            Log::warning("Telegram: mensagem não repassada ao fluxo do bot (empresa {$company->id}): {$e->getMessage()}");
        }
    }

    /** @return array{0: bool, 1: array|null} */
    private function media(Company $company, array $message): array
    {
        $item = null;
        $mime = null;
        if (isset($message['voice'])) {
            [$item, $mime] = [$message['voice'], $message['voice']['mime_type'] ?? 'audio/ogg'];
        } elseif (isset($message['audio'])) {
            [$item, $mime] = [$message['audio'], $message['audio']['mime_type'] ?? 'audio/mpeg'];
        } elseif (! empty($message['photo'])) {
            [$item, $mime] = [end($message['photo']), 'image/jpeg'];
        } elseif (isset($message['document'])) {
            [$item, $mime] = [$message['document'], $message['document']['mime_type'] ?? 'application/octet-stream'];
        } elseif (isset($message['video']) || isset($message['video_note']) || isset($message['sticker']) || isset($message['animation'])) {
            // O fluxo não abre vídeo nem figurinha: avisa o cliente (mediaType "other")
            return [true, ['mimetype' => 'video/mp4']];
        }

        if (! $item || empty($item['file_id'])) {
            return [false, null];
        }

        // Assinatura sobre o caminho (não o host): atrás do proxy o endereço que chega pode ser outro
        $url = $this->publicBase().URL::temporarySignedRoute('telegram.bot-media', now()->addHour(), ['company' => $company->id, 'file' => $item['file_id']], false);

        return [true, ['url' => $url, 'mimetype' => $mime]];
    }

    private function reply(Company $company, int $chatId, string $text, ?array $markup = null): void
    {
        try {
            $this->client->sendMessage($this->token($company), $chatId, TelegramFormat::fromWhatsApp($text), false, $markup);
        } catch (TelegramException $e) {
            Log::info("Telegram: resposta do bot da loja não enviada (empresa {$company->id}): {$e->getMessage()}");
        }
    }

    private function token(Company $company): string
    {
        $token = $this->bot->token($company);
        abort_unless($token, 422, 'O bot do Telegram da loja não está conectado.');

        return $token;
    }

    private function publicBase(): string
    {
        return rtrim((string) (config('services.telegram.bot_webhook_base') ?: config('app.url')), '/');
    }

    private function pendingKey(Company $company, int $chatId): string
    {
        return "telegram-attendance-pending:{$company->id}:{$chatId}";
    }
}
