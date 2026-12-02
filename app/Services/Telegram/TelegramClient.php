<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Cliente fino da Bot API oficial do Telegram (https://core.telegram.org/bots/api). Cada loja usa o bot dela, então
 * toda chamada recebe a chave do bot. A chave vai na URL: nenhuma mensagem de erro que sai daqui pode levar a URL
 * (o erro da entrega fica gravado e aparece na tela), por isso os erros são remontados sem ela.
 */
class TelegramClient
{
    /** Formato da chave que o @BotFather entrega: "123456789:AA…". */
    public const TOKEN_PATTERN = '/^\d{5,}:[A-Za-z0-9_-]{30,}$/';

    /** Legenda de foto: até 1.024 caracteres (texto visível, sem as marcações). */
    public const CAPTION_LIMIT = 1024;

    /** Mensagem de texto: até 4.096 caracteres. */
    public const TEXT_LIMIT = 4096;

    public function call(string $token, string $method, array $params = [], ?array $file = null, int $timeout = 15): mixed
    {
        $url = rtrim((string) config('services.telegram.api_url', 'https://api.telegram.org'), '/')."/bot{$token}/{$method}";

        try {
            $request = Http::timeout($timeout)->acceptJson();
            if ($file) {
                // Multipart: os campos que não são texto (ex: link_preview_options) vão em JSON
                $request = $request->attach($file['field'], $file['bytes'], $file['filename']);
                $params = array_map(fn ($v) => is_array($v) ? json_encode($v) : (is_bool($v) ? ($v ? 'true' : 'false') : $v), $params);
                $response = $request->post($url, $params);
            } else {
                $response = $request->asJson()->post($url, $params);
            }
        } catch (ConnectionException) {
            throw new TelegramException('Não foi possível falar com o Telegram agora.', 0);
        }

        $body = $response->json();
        if (! is_array($body) || ! ($body['ok'] ?? false)) {
            $code = (int) ($body['error_code'] ?? $response->status());
            $description = (string) ($body['description'] ?? "HTTP {$response->status()}");

            throw new TelegramException(str_replace($token, '***', $description), $code, (int) ($body['parameters']['retry_after'] ?? 0));
        }

        return $body['result'] ?? null;
    }

    public function getMe(string $token): array
    {
        return $this->call($token, 'getMe');
    }

    /** Sem webhook: o getUpdates só funciona com o webhook desligado. */
    public function deleteWebhook(string $token): void
    {
        $this->call($token, 'deleteWebhook', ['drop_pending_updates' => false]);
    }

    public function getUpdates(string $token, ?int $offset, array $allowed): array
    {
        return $this->call($token, 'getUpdates', array_filter([
            'offset' => $offset,
            'limit' => 100,
            'timeout' => 0,
            'allowed_updates' => $allowed,
        ], fn ($v) => $v !== null));
    }

    /** $chat: id numérico ou "@usuario" de grupo/canal público. */
    public function getChat(string $token, int|string $chat): array
    {
        return $this->call($token, 'getChat', ['chat_id' => $chat]);
    }

    public function getChatMember(string $token, int|string $chat, int $userId): array
    {
        return $this->call($token, 'getChatMember', ['chat_id' => $chat, 'user_id' => $userId]);
    }

    public function exportChatInviteLink(string $token, int|string $chat): string
    {
        return (string) $this->call($token, 'exportChatInviteLink', ['chat_id' => $chat]);
    }

    /** $replyMarkup: teclado do Telegram (ex.: botão "Compartilhar meu contato" ou remove_keyboard). */
    public function sendMessage(string $token, int|string $chat, string $html, bool $linkPreview = true, ?array $replyMarkup = null): array
    {
        return $this->call($token, 'sendMessage', array_filter([
            'chat_id' => $chat,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => ! $linkPreview],
            'reply_markup' => $replyMarkup,
        ], fn ($v) => $v !== null));
    }

    public function sendPhoto(string $token, int|string $chat, string $bytes, string $filename, ?string $captionHtml = null): array
    {
        return $this->call($token, 'sendPhoto', array_filter([
            'chat_id' => $chat,
            'caption' => $captionHtml,
            'parse_mode' => $captionHtml !== null ? 'HTML' : null,
        ], fn ($v) => $v !== null), ['field' => 'photo', 'bytes' => $bytes, 'filename' => $filename], 30);
    }
}
