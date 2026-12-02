<?php

namespace App\Services\Offers;

use App\Services\WahaClient;

/** Ofertas pelo WhatsApp da loja (sessão do WAHA). */
class WhatsAppOfferTransport implements OfferTransport
{
    public function __construct(private WahaClient $waha, private string $session) {}

    public function sendText(string $target, string $text, bool $linkPreview = true): void
    {
        $this->waha->sendText($this->session, $target, $text, $linkPreview);
    }

    public function sendImage(string $target, string $bytes, string $mimetype, string $filename, string $caption): void
    {
        $this->waha->sendImage($this->session, $target, $bytes, $mimetype, $filename, $caption);
    }
}
