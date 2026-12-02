<?php

namespace App\Services\Offers;

/**
 * Por onde sai uma entrega de oferta (WhatsApp ou Telegram). O texto chega com a marcação do WhatsApp
 * (*negrito*, _itálico_, ~riscado~) — cada transporte converte para o seu formato.
 */
interface OfferTransport
{
    public function sendText(string $target, string $text, bool $linkPreview = true): void;

    public function sendImage(string $target, string $bytes, string $mimetype, string $filename, string $caption): void;
}
