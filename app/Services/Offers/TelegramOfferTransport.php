<?php

namespace App\Services\Offers;

use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramFormat;

/** Ofertas pelo bot do Telegram da loja (grupo ou canal em que ele é administrador). */
class TelegramOfferTransport implements OfferTransport
{
    public function __construct(private TelegramClient $client, private string $token) {}

    public function sendText(string $target, string $text, bool $linkPreview = true): void
    {
        $this->client->sendMessage($this->token, $target, $this->html($text, TelegramClient::TEXT_LIMIT), $linkPreview);
    }

    /** Legenda de foto vai até 1.024 caracteres: maior que isso, sai a foto e o texto logo embaixo. */
    public function sendImage(string $target, string $bytes, string $mimetype, string $filename, string $caption): void
    {
        $html = TelegramFormat::fromWhatsApp($caption);

        if (TelegramFormat::visibleLength($html) <= TelegramClient::CAPTION_LIMIT) {
            $this->client->sendPhoto($this->token, $target, $bytes, $filename, $html);

            return;
        }

        $this->client->sendPhoto($this->token, $target, $bytes, $filename);
        $this->client->sendMessage($this->token, $target, $this->html($caption, TelegramClient::TEXT_LIMIT), false);
    }

    private function html(string $text, int $limit): string
    {
        // Texto além do limite: corta antes de converter (cortar o HTML pode deixar uma tag aberta)
        return TelegramFormat::fromWhatsApp(mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1).'…' : $text);
    }
}
