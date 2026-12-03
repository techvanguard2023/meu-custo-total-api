<?php

namespace App\Services\Social;

/** signed_request que a Meta manda nos avisos (acesso retirado, exclusão de dados), assinado com o segredo do app. */
class SignedRequest
{
    /** Dados do aviso, ou null se a assinatura não bate. */
    public static function parse(?string $signedRequest, string $secret): ?array
    {
        if (! $signedRequest || $secret === '' || ! str_contains($signedRequest, '.')) {
            return null;
        }
        [$signature, $payload] = explode('.', $signedRequest, 2);
        $decode = fn (string $value) => base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        $given = $decode($signature);
        if ($given === false || ! hash_equals(hash_hmac('sha256', $payload, $secret, true), $given)) {
            return null;
        }
        $data = json_decode((string) $decode($payload), true);

        return is_array($data) ? $data : null;
    }
}
