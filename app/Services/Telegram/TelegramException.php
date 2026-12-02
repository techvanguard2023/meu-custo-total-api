<?php

namespace App\Services\Telegram;

use RuntimeException;

/** Erro devolvido pela Bot API (já sem a chave do bot no texto). */
class TelegramException extends RuntimeException
{
    public function __construct(string $message, int $code = 0, public readonly int $retryAfter = 0)
    {
        parent::__construct($message, $code);
    }

    /** Chave errada ou revogada no @BotFather. */
    public function unauthorized(): bool
    {
        return $this->getCode() === 401;
    }
}
