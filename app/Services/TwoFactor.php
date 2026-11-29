<?php

namespace App\Services;

use App\Models\User;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Login em dois fatores com app autenticador (Google Authenticator, Authy, 1Password...): códigos de 6 dígitos que
 * mudam a cada 30 segundos (TOTP, RFC 6238, HMAC-SHA1 — o padrão que todos esses apps leem pelo QR Code).
 *
 * Fluxo do login: senha certa + 2FA ligado = um "desafio" de 5 minutos no lugar do token; o token só sai com o código
 * do app (ou um código de recuperação, que vale uma vez).
 */
class TwoFactor
{
    public const DIGITS = 6;

    public const PERIOD = 30;

    /** Tolerância de relógio do celular: aceita o código anterior e o próximo. */
    public const WINDOW = 1;

    public const RECOVERY_CODES = 8;

    public const CHALLENGE_MINUTES = 5;

    public const CHALLENGE_ATTEMPTS = 5;

    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function enabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null && ! empty($user->two_factor_secret);
    }

    /** Segredo novo (160 bits, em base32 — o formato que o app lê). */
    public function newSecret(): string
    {
        $bytes = random_bytes(20);
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public function otpauthUrl(User $user, string $secret): string
    {
        $issuer = (string) config('app.name', 'Meu Custo Total');

        return 'otpauth://totp/'.rawurlencode($issuer.':'.$user->email)
            .'?secret='.$secret.'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits='.self::DIGITS.'&period='.self::PERIOD;
    }

    /** QR Code (PNG em data URL) para escanear no app. */
    public function qrDataUrl(string $otpauth): string
    {
        return 'data:image/png;base64,'.base64_encode((new Writer(new GDLibRenderer(320, 2)))->writeString($otpauth));
    }

    /** Código válido agora (com a tolerância)? Um código já usado não vale de novo (ninguém reaproveita o que viu). */
    public function verify(User $user, string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== self::DIGITS) {
            return false;
        }
        $step = intdiv(now()->getTimestamp(), self::PERIOD);
        for ($i = -self::WINDOW; $i <= self::WINDOW; $i++) {
            if (hash_equals($this->codeAt($secret, $step + $i), $code)) {
                $key = "2fa:last-step:{$user->id}";
                if ((int) Cache::get($key, -1) >= $step + $i) {
                    return false;
                }
                Cache::put($key, $step + $i, now()->addMinutes(5));

                return true;
            }
        }

        return false;
    }

    /** Código do passo de tempo (exposto para os testes). */
    public function codeAt(string $secret, int $step): string
    {
        $key = $this->base32Decode($secret);
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8) | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Gera códigos de recuperação novos (guarda só o hash).
     *
     * @return string[] os códigos em texto, para mostrar uma única vez
     */
    public function newRecoveryCodes(User $user): array
    {
        $codes = collect(range(1, self::RECOVERY_CODES))
            ->map(fn () => Str::lower(Str::random(5)).'-'.Str::lower(Str::random(5)))
            ->all();
        $user->forceFill(['two_factor_recovery_codes' => json_encode(array_map(fn ($c) => Hash::make($c), $codes))])->save();

        return $codes;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count(json_decode((string) $user->two_factor_recovery_codes, true) ?: []);
    }

    /** Usa um código de recuperação (vale uma vez). */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $code = Str::lower(trim($code));
        $hashes = json_decode((string) $user->two_factor_recovery_codes, true) ?: [];
        foreach ($hashes as $i => $hash) {
            if (Hash::check($code, $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => json_encode(array_values($hashes))])->save();

                return true;
            }
        }

        return false;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    /** Desafio do login: guarda quem passou pela senha por 5 minutos (só o hash do token fica no cache). */
    public function createChallenge(User $user): string
    {
        $token = Str::random(64);
        Cache::put('2fa:challenge:'.hash('sha256', $token), ['user_id' => $user->id, 'attempts' => 0], now()->addMinutes(self::CHALLENGE_MINUTES));

        return $token;
    }

    /** Usuário do desafio, ou null se expirou / tentativas demais. Conta a tentativa. */
    public function challengeUser(string $token, bool $countAttempt = true): ?User
    {
        $key = '2fa:challenge:'.hash('sha256', $token);
        $data = Cache::get($key);
        if (! $data || $data['attempts'] >= self::CHALLENGE_ATTEMPTS) {
            return null;
        }
        if ($countAttempt) {
            $data['attempts']++;
            Cache::put($key, $data, now()->addMinutes(self::CHALLENGE_MINUTES));
        }

        return User::find($data['user_id']);
    }

    public function forgetChallenge(string $token): void
    {
        Cache::forget('2fa:challenge:'.hash('sha256', $token));
    }

    private function base32Decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secret));
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin(strpos(self::BASE32, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
