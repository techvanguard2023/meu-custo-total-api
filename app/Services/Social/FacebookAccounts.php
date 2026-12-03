<?php

namespace App\Services\Social;

use App\Models\Company;
use App\Models\SocialAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Página do Facebook de cada loja (botão "Conectar Facebook" em Integrações).
 *  - finish(): na volta, troca o código e lista as Páginas da pessoa. Uma Página = já conecta; várias = guarda a
 *    lista por 15 min (com os tokens só no servidor) e a tela pede para escolher (choose()).
 */
class FacebookAccounts
{
    private const STATE_TTL_MINUTES = 15;

    public function __construct(private FacebookApi $api) {}

    public function connectUrl(Company $company, int $userId): string
    {
        if (! FacebookApi::configured()) {
            throw new RuntimeException('A conexão com o Facebook ainda não está disponível. Fale com o suporte.');
        }
        $state = Str::random(40);
        Cache::put('fb-oauth-state:'.$state, ['company_id' => $company->id, 'user_id' => $userId], now()->addMinutes(self::STATE_TTL_MINUTES));

        return $this->api->authorizationUrl($state);
    }

    /**
     * Volta do Facebook: a conta conectada, ou o código da escolha quando a pessoa tem várias Páginas.
     *
     * @return array{account: ?SocialAccount, choose: ?string}
     */
    public function finish(?string $state, ?string $code): array
    {
        $data = $state ? Cache::pull('fb-oauth-state:'.$state) : null;
        if (! $data) {
            throw new RuntimeException('O link de conexão expirou. Clique em "Conectar Facebook" de novo.');
        }
        $company = Company::find($data['company_id']);
        if (! $company || ! $code) {
            throw new RuntimeException('A conexão não foi autorizada no Facebook.');
        }
        if (! $company->isPro()) {
            throw new RuntimeException('Publicar no Facebook é do plano Pro.');
        }

        try {
            $userToken = $this->api->exchangeCode($code);
            $me = $this->api->me($userToken);
            $pages = $this->api->pages($userToken);
        } catch (FacebookException $e) {
            Log::warning("Facebook: conexão da loja {$company->id} falhou: {$e->getMessage()}");
            throw new RuntimeException('O Facebook não confirmou a conexão. Tente de novo.');
        }

        if ($pages === []) {
            throw new RuntimeException('Nenhuma Página encontrada. Você precisa administrar uma Página do Facebook (perfil pessoal não pode ser usado) e marcá-la ao autorizar.');
        }

        $pending = ['company_id' => $company->id, 'user_id' => $data['user_id'] ?? null, 'owner' => (string) ($me['id'] ?? ''), 'pages' => $pages];
        if (count($pages) === 1) {
            return ['account' => $this->save($pending, $pages[0]), 'choose' => null];
        }

        $token = Str::random(32);
        Cache::put('fb-pages:'.$token, $pending, now()->addMinutes(self::STATE_TTL_MINUTES));

        return ['account' => null, 'choose' => $token];
    }

    /** Páginas para escolher (sem os tokens). */
    public function pendingPages(Company $company, string $token): array
    {
        $pending = Cache::get('fb-pages:'.$token);
        if (! $pending || $pending['company_id'] !== $company->id) {
            throw new RuntimeException('A escolha da Página expirou. Clique em "Conectar Facebook" de novo.');
        }

        return collect($pending['pages'])->map(fn ($page) => ['id' => $page['id'], 'name' => $page['name'], 'picture_url' => $page['picture_url']])->all();
    }

    public function choose(Company $company, string $token, string $pageId): SocialAccount
    {
        $pending = Cache::get('fb-pages:'.$token);
        if (! $pending || $pending['company_id'] !== $company->id) {
            throw new RuntimeException('A escolha da Página expirou. Clique em "Conectar Facebook" de novo.');
        }
        $page = collect($pending['pages'])->firstWhere('id', $pageId);
        if (! $page) {
            throw new RuntimeException('Essa Página não está na lista.');
        }
        Cache::forget('fb-pages:'.$token);

        return $this->save($pending, $page);
    }

    public function account(Company $company): ?SocialAccount
    {
        return SocialAccount::where('company_id', $company->id)->where('network', SocialAccount::FACEBOOK)->first();
    }

    public function disconnect(Company $company): void
    {
        SocialAccount::where('company_id', $company->id)->where('network', SocialAccount::FACEBOOK)->delete();
    }

    /** Aviso da Meta (acesso retirado ou pedido de exclusão): vem com o id da pessoa que conectou. */
    public function forgetOwner(string $ownerId): int
    {
        return SocialAccount::where('network', SocialAccount::FACEBOOK)->where('owner_external_id', $ownerId)->delete();
    }

    private function save(array $pending, array $page): SocialAccount
    {
        $other = SocialAccount::where('network', SocialAccount::FACEBOOK)->where('external_id', $page['id'])
            ->where('company_id', '!=', $pending['company_id'])->whereNull('revoked_at')->exists();
        if ($other) {
            throw new RuntimeException('Esta Página do Facebook já está conectada a outra loja do Meu Custo Total.');
        }

        return SocialAccount::updateOrCreate(['company_id' => $pending['company_id'], 'network' => SocialAccount::FACEBOOK], [
            'external_id' => $page['id'],
            'owner_external_id' => $pending['owner'] ?: null,
            'username' => null,
            'name' => $page['name'],
            'picture_url' => $page['picture_url'],
            'access_token' => $page['access_token'],
            'token_expires_at' => null, // token de Página não vence
            'connected_by' => $pending['user_id'],
            'connected_at' => now(),
            'revoked_at' => null,
            'last_error' => null,
        ]);
    }
}
