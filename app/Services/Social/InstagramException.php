<?php

namespace App\Services\Social;

use RuntimeException;

/**
 * Erro devolvido pela API do Instagram. A mensagem já é a frase para a tela; o código (da Meta) decide o que fazer:
 * 190 = acesso vencido ou retirado (a loja conecta de novo).
 */
class InstagramException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $metaCode = null, public readonly ?int $metaSubcode = null)
    {
        parent::__construct($message);
    }

    public function tokenInvalid(): bool
    {
        return $this->metaCode === 190;
    }

    public function rateLimited(): bool
    {
        return in_array($this->metaCode, [4, 9, 17, 32, 613], true);
    }
}
