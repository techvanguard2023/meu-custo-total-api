<?php

namespace App\Services\Social;

use App\Models\Company;
use App\Models\SocialAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Instagram de cada loja (botão "Conectar Instagram" em Integrações), no mesmo jeito do Mercado Pago:
 *  - connectUrl(): "state" de uso único (15 min) ligado à loja e o endereço de autorização do Instagram;
 *  - finish(): na volta, troca o código pelo token de 60 dias e grava a conta (uma por loja);
 *  - token(): o acesso válido, renovado quando faltam menos de 10 dias (refreshDue() faz isso todo dia).
 */
class InstagramAccounts
{
    private const STATE_TTL_MINUTES = 15;

    private const REFRESH_BEFORE_DAYS = 10;

    public function __construct(private InstagramApi $api) {}

    public function connectUrl(Company $company, int $userId): string
    {
        if (! InstagramApi::configured()) {
            throw new RuntimeException('A conexão com o Instagram ainda não está disponível. Fale com o suporte.');
        }
        $state = Str::random(40);
        Cache::put($this->stateKey($state), ['company_id' => $company->id, 'user_id' => $userId], now()->addMinutes(self::STATE_TTL_MINUTES));

        return $this->api->authorizationUrl($state);
    }

    /** Volta do Instagram. Devolve a conta conectada; erro = RuntimeException com frase para a tela. */
    public function finish(?string $state, ?string $code): SocialAccount
    {
        $data = $state ? Cache::pull($this->stateKey($state)) : null;
        if (! $data) {
            throw new RuntimeException('O link de conexão expirou. Clique em "Conectar Instagram" de novo.');
        }
        $company = Company::find($data['company_id']);
        if (! $company || ! $code) {
            throw new RuntimeException('A conexão não foi autorizada no Instagram.');
        }
        if (! $company->isPro()) {
            throw new RuntimeException('Publicar no Instagram é do plano Pro.');
        }

        try {
            $token = $this->api->exchangeCode($code);
            $me = $this->api->me($token['access_token']);
        } catch (InstagramException $e) {
            Log::warning("Instagram: conexão da loja {$company->id} falhou: {$e->getMessage()}");
            throw new RuntimeException('O Instagram não confirmou a conexão. Tente de novo.');
        }

        if (strtoupper((string) ($me['account_type'] ?? '')) === 'PERSONAL') {
            throw new RuntimeException('Essa é uma conta pessoal. No app do Instagram, mude para conta profissional (Comercial ou Criador de conteúdo) e conecte de novo.');
        }
        $externalId = (string) ($me['user_id'] ?? $token['user_id']);
        if ($externalId === '') {
            throw new RuntimeException('O Instagram não informou a conta. Tente conectar de novo.');
        }

        // O mesmo perfil não publica por duas lojas
        $other = SocialAccount::where('network', SocialAccount::INSTAGRAM)->where('external_id', $externalId)
            ->where('company_id', '!=', $company->id)->whereNull('revoked_at')->exists();
        if ($other) {
            throw new RuntimeException('Este perfil do Instagram já está conectado a outra loja do Meu Custo Total.');
        }

        return SocialAccount::updateOrCreate(['company_id' => $company->id, 'network' => SocialAccount::INSTAGRAM], [
            'external_id' => $externalId,
            'username' => $me['username'] ?? null,
            'name' => $me['name'] ?? null,
            'picture_url' => $me['profile_picture_url'] ?? null,
            'access_token' => $token['access_token'],
            'token_expires_at' => now()->addSeconds($token['expires_in']),
            'connected_by' => $data['user_id'] ?? null,
            'connected_at' => now(),
            'revoked_at' => null,
            'last_error' => null,
        ]);
    }

    public function account(Company $company): ?SocialAccount
    {
        return SocialAccount::where('company_id', $company->id)->where('network', SocialAccount::INSTAGRAM)->first();
    }

    /** Acesso válido; renova perto de vencer. Sem acesso = InstagramException (código 190). */
    public function token(SocialAccount $account): string
    {
        if ($account->token_expires_at && $account->token_expires_at->lt(now()->addDays(self::REFRESH_BEFORE_DAYS))) {
            $this->refresh($account);
        }
        if (! $account->isActive()) {
            throw new InstagramException('O acesso ao Instagram venceu ou foi retirado. Conecte de novo em Integrações.', 190);
        }

        return $account->access_token;
    }

    public function refresh(SocialAccount $account): void
    {
        if (! $account->isActive()) {
            return;
        }
        try {
            $token = $this->api->refresh($account->access_token);
            if ($token['access_token'] !== '') {
                $account->update([
                    'access_token' => $token['access_token'],
                    'token_expires_at' => now()->addSeconds($token['expires_in']),
                    'last_error' => null,
                ]);
            }
        } catch (InstagramException $e) {
            $this->failed($account, $e);
            Log::warning("Instagram: renovação do acesso da loja {$account->company_id} falhou: {$e->getMessage()}");
        }
    }

    /** Todo dia: renova os tokens que vencem nos próximos dias. Devolve quantos tentou. */
    public function refreshDue(): int
    {
        $due = SocialAccount::where('network', SocialAccount::INSTAGRAM)->whereNull('revoked_at')
            ->where('token_expires_at', '<', now()->addDays(self::REFRESH_BEFORE_DAYS))->get();
        $due->each(fn (SocialAccount $account) => $this->refresh($account));

        return $due->count();
    }

    /** Erro da Meta no uso da conta: acesso retirado = a loja precisa conectar de novo. */
    public function failed(SocialAccount $account, InstagramException $e): void
    {
        $account->update(array_filter([
            'last_error' => Str::limit($e->getMessage(), 280),
            'revoked_at' => $e->tokenInvalid() ? now() : null,
        ], fn ($v) => $v !== null));
    }

    public function disconnect(Company $company): void
    {
        SocialAccount::where('company_id', $company->id)->where('network', SocialAccount::INSTAGRAM)->delete();
    }

    /** A pessoa tirou o acesso do app no Instagram, ou pediu a exclusão dos dados: apaga a conta (e o token). */
    public function forgetExternal(string $externalId): int
    {
        return SocialAccount::where('network', SocialAccount::INSTAGRAM)->where('external_id', $externalId)->delete();
    }

    /** Lê o signed_request que a Meta manda nos avisos (assinado com o segredo do app). Inválido = null. */
    public function parseSignedRequest(?string $signedRequest): ?array
    {
        return SignedRequest::parse($signedRequest, (string) config('services.instagram.client_secret'));
    }

    private function stateKey(string $state): string
    {
        return 'ig-oauth-state:'.$state;
    }
}
