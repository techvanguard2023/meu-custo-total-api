<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Perfil → Segurança: login em dois fatores (app autenticador) e a segunda etapa do login. */
class TwoFactorController extends Controller
{
    public function __construct(private TwoFactor $twoFactor) {}

    /** POST /login/2fa — segunda etapa: o desafio do login + o código do app (ou um código de recuperação). */
    public function verifyLogin(Request $request)
    {
        $data = $request->validate([
            'challenge' => ['required', 'string', 'size:64'],
            'code' => ['nullable', 'string', 'max:10'],
            'recovery_code' => ['nullable', 'string', 'max:20'],
        ]);
        abort_if(empty($data['code']) && empty($data['recovery_code']), 422, 'Digite o código do app.');

        $user = $this->twoFactor->challengeUser($data['challenge']);
        if (! $user || ! TwoFactor::enabled($user)) {
            throw ValidationException::withMessages(['code' => ['O tempo para digitar o código acabou. Entre com a senha de novo.']])->status(419);
        }

        $ok = ! empty($data['recovery_code'])
            ? $this->twoFactor->useRecoveryCode($user, $data['recovery_code'])
            : $this->twoFactor->verify($user, $user->two_factor_secret, $data['code']);
        if (! $ok) {
            throw ValidationException::withMessages(['code' => [! empty($data['recovery_code']) ? 'Código de recuperação inválido ou já usado.' : 'Código incorreto. Confira o app e tente de novo.']]);
        }

        $this->twoFactor->forgetChallenge($data['challenge']);

        return response()->json([
            'user' => $user->load('company'),
            'token' => $user->createToken('api')->plainTextToken,
            'recovery_codes_left' => $this->twoFactor->remainingRecoveryCodes($user),
        ]);
    }

    /** GET /two-factor */
    public function show(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'enabled' => TwoFactor::enabled($user),
            'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
            'recovery_codes_left' => TwoFactor::enabled($user) ? $this->twoFactor->remainingRecoveryCodes($user) : 0,
            'required' => $user->isPlatformAdmin(),
        ]);
    }

    /** POST /two-factor/setup — segredo novo (ainda não vale) e o QR Code para escanear. */
    public function setup(Request $request)
    {
        $user = $request->user();
        abort_if(TwoFactor::enabled($user), 422, 'O login em dois fatores já está ligado.');

        $secret = $this->twoFactor->newSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        $url = $this->twoFactor->otpauthUrl($user, $secret);

        return response()->json([
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'qr' => $this->twoFactor->qrDataUrl($url),
        ]);
    }

    /** POST /two-factor/confirm — o primeiro código do app liga o 2FA e devolve os códigos de recuperação (uma vez). */
    public function confirm(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $user = $request->user();
        abort_if(TwoFactor::enabled($user), 422, 'O login em dois fatores já está ligado.');
        abort_unless($user->two_factor_secret, 422, 'Comece pelo QR Code.');

        if (! $this->twoFactor->verify($user, $user->two_factor_secret, $data['code'])) {
            throw ValidationException::withMessages(['code' => ['Código incorreto. Confira se o app mostra a conta certa e se o horário do celular está automático.']]);
        }

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $codes = $this->twoFactor->newRecoveryCodes($user);
        $this->logoutOtherDevices($request);

        return response()->json(['enabled' => true, 'recovery_codes' => $codes]);
    }

    /** POST /two-factor/recovery-codes — códigos novos (os antigos deixam de valer). Pede senha e código. */
    public function regenerate(Request $request)
    {
        $user = $this->confirmIdentity($request);

        return response()->json(['recovery_codes' => $this->twoFactor->newRecoveryCodes($user)]);
    }

    /** DELETE /two-factor — desliga. Pede senha e código (admin da plataforma não pode desligar). */
    public function destroy(Request $request)
    {
        abort_if($request->user()->isPlatformAdmin(), 422, 'Para a área admin o login em dois fatores é obrigatório. Para trocar de celular, gere novos códigos ou peça o reset a outro admin.');
        $user = $this->confirmIdentity($request);
        $this->twoFactor->disable($user);

        return response()->json(['enabled' => false]);
    }

    /** Senha + código do app (ou de recuperação) para mexer no 2FA já ligado. */
    private function confirmIdentity(Request $request)
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:20'],
        ]);
        $user = $request->user();
        abort_unless(TwoFactor::enabled($user), 422, 'O login em dois fatores não está ligado.');

        if (! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => ['Senha incorreta.']]);
        }
        $code = trim((string) ($data['code'] ?? ''));
        $ok = $code !== '' && (preg_match('/^\d{6}$/', preg_replace('/\s/', '', $code))
            ? $this->twoFactor->verify($user, $user->two_factor_secret, $code)
            : $this->twoFactor->useRecoveryCode($user, $code));
        if (! $ok) {
            throw ValidationException::withMessages(['code' => ['Código incorreto.']]);
        }

        return $user;
    }

    /** Ligou o 2FA: as outras sessões (que entraram só com a senha) saem. */
    private function logoutOtherDevices(Request $request): void
    {
        $current = $request->user()->currentAccessToken();
        $request->user()->tokens()
            ->where('name', 'api')
            ->when($current && isset($current->id), fn ($q) => $q->where('id', '!=', $current->id))
            ->delete();
    }
}
