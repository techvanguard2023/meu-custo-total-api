<?php

namespace App\Services\Social;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * API do Instagram, conta profissional (sem precisar de Página do Facebook), em um de dois modos:
 *  - "Login do Instagram" (apps antigos da Meta): INSTAGRAM_CLIENT_ID/SECRET, token de 60 dias renovável,
 *    chamadas em graph.instagram.com;
 *  - "login unificado" (apps criados de 2026 em diante, que não têm mais o Login do Instagram): INSTAGRAM_CONFIG_ID
 *    com o app do Facebook (FACEBOOK_APP_ID/SECRET). O login passa pelo Facebook, as permissões vêm da configuração
 *    da Meta (instagram_basic, instagram_content_publish e, para as métricas, instagram_manage_insights), o token é
 *    de usuário do sistema (não vence) e as chamadas vão para graph.facebook.com.
 * Com INSTAGRAM_CONFIG_ID preenchido vale o login unificado; trocar de modo pede para as lojas conectarem de novo.
 *
 * Publicar é em dois passos: cria o "container" da mídia (o Instagram baixa a imagem pela URL pública, só JPEG)
 * e depois publica o container. O Instagram não agenda: o agendamento é nosso (social:publish).
 *
 * O token vai na query (é como a API pede); por isso nenhum erro daqui leva a URL, só a mensagem da Meta.
 */
class InstagramApi
{
    public const SCOPES = 'instagram_business_basic,instagram_business_content_publish,instagram_business_manage_insights';

    /** Permissão sem a qual não dá para publicar no login unificado. */
    private const UNIFIED_PUBLISH_SCOPE = 'instagram_content_publish';

    public static function unified(): bool
    {
        return (bool) config('services.instagram.config_id');
    }

    public static function configured(): bool
    {
        if (self::unified()) {
            return (bool) config('services.facebook.app_id') && (bool) config('services.facebook.app_secret');
        }

        return (bool) config('services.instagram.client_id') && (bool) config('services.instagram.client_secret');
    }

    /** Segredo que assina os avisos da Meta (retirada de acesso e exclusão de dados). */
    public static function appSecret(): string
    {
        return (string) (self::unified() ? config('services.facebook.app_secret') : config('services.instagram.client_secret'));
    }

    public function authorizationUrl(string $state): string
    {
        if (self::unified()) {
            return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
                'client_id' => config('services.facebook.app_id'),
                'config_id' => config('services.instagram.config_id'),
                'redirect_uri' => $this->redirectUri(),
                'response_type' => 'code',
                'override_default_response_type' => 'true',
                'state' => $state,
            ]);
        }

        return 'https://www.instagram.com/oauth/authorize?'.http_build_query([
            'client_id' => config('services.instagram.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'state' => $state,
        ]);
    }

    /** Código da volta → token de longa duração (60 dias). ['access_token', 'expires_in', 'user_id'] */
    public function exchangeCode(string $code): array
    {
        if (self::unified()) {
            return $this->exchangeUnified($code);
        }

        $short = $this->check(fn () => Http::asForm()->timeout(30)->post('https://api.instagram.com/oauth/access_token', [
            'client_id' => config('services.instagram.client_id'),
            'client_secret' => config('services.instagram.client_secret'),
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri(),
            // O Instagram às vezes devolve o código com "#_" no fim
            'code' => Str::before($code, '#_'),
        ]));
        // A resposta vem solta ou dentro de data[0], conforme a versão
        $short = $short['data'][0] ?? $short;
        if (empty($short['access_token'])) {
            throw new InstagramException('O Instagram não devolveu o acesso. Tente conectar de novo.');
        }

        $long = $this->check(fn () => Http::timeout(30)->get('https://graph.instagram.com/access_token', [
            'grant_type' => 'ig_exchange_token',
            'client_secret' => config('services.instagram.client_secret'),
            'access_token' => $short['access_token'],
        ]));

        return [
            'access_token' => (string) ($long['access_token'] ?? ''),
            'expires_in' => (int) ($long['expires_in'] ?? 5184000),
            'user_id' => (string) ($short['user_id'] ?? ''),
        ];
    }

    /**
     * Login unificado: código → token (de usuário do sistema, normalmente sem vencimento). expires_in null = não vence.
     * Confere se a configuração da Meta deu a permissão de publicar.
     */
    private function exchangeUnified(string $code): array
    {
        $appId = (string) config('services.facebook.app_id');
        $secret = (string) config('services.facebook.app_secret');
        $data = $this->check(fn () => Http::timeout(30)->get($this->graph('oauth/access_token'), [
            'client_id' => $appId,
            'client_secret' => $secret,
            'redirect_uri' => $this->redirectUri(),
            'code' => Str::before($code, '#_'),
        ]));
        $token = (string) ($data['access_token'] ?? '');
        if ($token === '') {
            throw new InstagramException('O Instagram não devolveu o acesso. Tente conectar de novo.');
        }

        $debug = (array) ($this->check(fn () => Http::timeout(30)->get($this->graph('debug_token'), [
            'input_token' => $token,
            'access_token' => $appId.'|'.$secret,
        ]))['data'] ?? []);
        $scopes = (array) ($debug['scopes'] ?? []);
        if ($scopes !== [] && ! in_array(self::UNIFIED_PUBLISH_SCOPE, $scopes, true)) {
            throw new InstagramException('A permissão para publicar no Instagram não foi concedida. Conecte de novo e aceite todas as permissões.', 10);
        }
        $expiresAt = (int) ($debug['expires_at'] ?? 0);
        $expiresIn = $expiresAt > 0 ? max(0, $expiresAt - time()) : (isset($data['expires_in']) ? (int) $data['expires_in'] : null);

        return ['access_token' => $token, 'expires_in' => $expiresIn ?: null, 'user_id' => ''];
    }

    /**
     * Login unificado: perfis do Instagram que a pessoa liberou na tela da Meta (os da carteira de negócios dela;
     * na falta, os ligados às Páginas). [['user_id', 'username', 'name', 'profile_picture_url'], ...]
     */
    public function assignedAccounts(string $token): array
    {
        $fields = 'id,username,name,profile_picture_url';
        $rows = (array) ($this->check(fn () => Http::timeout(30)->get($this->graph('me/assigned_instagram_accounts'), [
            'fields' => $fields,
            'limit' => 100,
            'access_token' => $token,
        ]))['data'] ?? []);

        if ($rows === []) {
            try {
                $pages = (array) ($this->check(fn () => Http::timeout(30)->get($this->graph('me/accounts'), [
                    'fields' => "instagram_business_account{{$fields}}",
                    'limit' => 100,
                    'access_token' => $token,
                ]))['data'] ?? []);
                $rows = array_values(array_filter(array_map(fn ($page) => $page['instagram_business_account'] ?? null, $pages)));
            } catch (InstagramException $e) {
                if ($e->tokenInvalid()) {
                    throw $e;
                }
            }
        }

        return array_values(array_filter(array_map(fn ($row) => [
            'user_id' => (string) ($row['id'] ?? ''),
            'username' => $row['username'] ?? null,
            'name' => $row['name'] ?? null,
            'profile_picture_url' => $row['profile_picture_url'] ?? null,
        ], $rows), fn ($row) => $row['user_id'] !== ''));
    }

    /** Renova o token de longa duração (precisa ter mais de 24h e ainda valer). ['access_token', 'expires_in'] */
    public function refresh(string $token): array
    {
        $data = $this->check(fn () => Http::timeout(30)->get('https://graph.instagram.com/refresh_access_token', [
            'grant_type' => 'ig_refresh_token',
            'access_token' => $token,
        ]));

        return ['access_token' => (string) ($data['access_token'] ?? ''), 'expires_in' => (int) ($data['expires_in'] ?? 5184000)];
    }

    /** ['user_id', 'username', 'name', 'profile_picture_url', 'account_type'] */
    public function me(string $token): array
    {
        return $this->check(fn () => Http::timeout(30)->get($this->graph('me'), [
            'fields' => 'user_id,username,name,profile_picture_url,account_type',
            'access_token' => $token,
        ]));
    }

    /** Cria o container de uma imagem do feed ou de um story (sem legenda). Devolve o id do container. */
    public function createImage(string $igUserId, string $token, string $imageUrl, ?string $caption, bool $story = false): string
    {
        $data = $this->check(fn () => Http::asForm()->timeout(60)->post($this->graph("{$igUserId}/media"), array_filter([
            'image_url' => $imageUrl,
            'media_type' => $story ? 'STORIES' : null,
            'caption' => $story ? null : $caption,
            'access_token' => $token,
        ], fn ($v) => $v !== null && $v !== '')));

        return (string) ($data['id'] ?? throw new InstagramException('O Instagram não aceitou a imagem. Tente de novo.'));
    }

    /** FINISHED | IN_PROGRESS | ERROR | EXPIRED | PUBLISHED */
    /** Uma foto do carrossel (o container de cada item; a legenda vai no carrossel). */
    public function createCarouselItem(string $igUserId, string $token, string $imageUrl): string
    {
        $data = $this->check(fn () => Http::asForm()->timeout(60)->post($this->graph("{$igUserId}/media"), [
            'image_url' => $imageUrl,
            'is_carousel_item' => 'true',
            'access_token' => $token,
        ]));

        return (string) ($data['id'] ?? throw new InstagramException('O Instagram não aceitou uma das fotos do carrossel. Tente de novo.'));
    }

    /** @param  string[]  $children  containers das fotos, na ordem */
    public function createCarousel(string $igUserId, string $token, array $children, ?string $caption): string
    {
        $data = $this->check(fn () => Http::asForm()->timeout(60)->post($this->graph("{$igUserId}/media"), array_filter([
            'media_type' => 'CAROUSEL',
            'children' => implode(',', $children),
            'caption' => $caption,
            'access_token' => $token,
        ], fn ($v) => $v !== null && $v !== '')));

        return (string) ($data['id'] ?? throw new InstagramException('O Instagram não aceitou o carrossel. Tente de novo.'));
    }

    /** Reels: o Instagram baixa o vídeo e processa (pode levar alguns minutos). Também aparece no feed. */
    public function createReel(string $igUserId, string $token, string $videoUrl, ?string $caption): string
    {
        $data = $this->check(fn () => Http::asForm()->timeout(60)->post($this->graph("{$igUserId}/media"), array_filter([
            'media_type' => 'REELS',
            'video_url' => $videoUrl,
            'caption' => $caption,
            'share_to_feed' => 'true',
            'access_token' => $token,
        ], fn ($v) => $v !== null && $v !== '')));

        return (string) ($data['id'] ?? throw new InstagramException('O Instagram não aceitou o vídeo. Tente de novo.'));
    }

    /**
     * Números de um post publicado: alcance, curtidas, comentários, salvamentos, compartilhamentos, visualizações
     * (story: respostas). Sem a permissão de insights (conta conectada antes), vêm só curtidas e comentários.
     */
    public function metrics(string $mediaId, string $token, string $type): array
    {
        $story = $type === 'story';
        try {
            $data = $this->check(fn () => Http::timeout(30)->get($this->graph("{$mediaId}/insights"), [
                'metric' => $story ? 'reach,replies,shares,views' : 'reach,likes,comments,saved,shares,views',
                'access_token' => $token,
            ]));
            $metrics = self::insightValues($data['data'] ?? []);
            if ($metrics !== []) {
                return $metrics;
            }
        } catch (InstagramException $e) {
            if ($e->tokenInvalid() || $story) {
                throw $e;
            }
        }

        $data = $this->check(fn () => Http::timeout(30)->get($this->graph($mediaId), ['fields' => 'like_count,comments_count', 'access_token' => $token]));

        return array_filter(['likes' => $data['like_count'] ?? null, 'comments' => $data['comments_count'] ?? null], fn ($v) => $v !== null);
    }

    /** [{name, values:[{value}]} | {name, total_value:{value}}] → ['reach' => 10, 'saves' => 2, ...] */
    public static function insightValues(array $rows): array
    {
        $names = ['saved' => 'saves', 'post_impressions_unique' => 'reach'];
        $out = [];
        foreach ($rows as $row) {
            $value = $row['total_value']['value'] ?? $row['values'][0]['value'] ?? null;
            if (isset($row['name']) && is_numeric($value)) {
                $out[$names[$row['name']] ?? $row['name']] = (int) $value;
            }
        }

        return $out;
    }

    public function containerStatus(string $containerId, string $token): string
    {
        $data = $this->check(fn () => Http::timeout(30)->get($this->graph($containerId), [
            'fields' => 'status_code',
            'access_token' => $token,
        ]));

        return (string) ($data['status_code'] ?? 'IN_PROGRESS');
    }

    /** Publica o container. Devolve o id do post. */
    public function publish(string $igUserId, string $token, string $containerId): string
    {
        $data = $this->check(fn () => Http::asForm()->timeout(60)->post($this->graph("{$igUserId}/media_publish"), [
            'creation_id' => $containerId,
            'access_token' => $token,
        ]));

        return (string) ($data['id'] ?? throw new InstagramException('O Instagram não confirmou a publicação.'));
    }

    public function permalink(string $mediaId, string $token): ?string
    {
        try {
            return $this->check(fn () => Http::timeout(30)->get($this->graph($mediaId), [
                'fields' => 'permalink',
                'access_token' => $token,
            ]))['permalink'] ?? null;
        } catch (InstagramException) {
            return null; // o post saiu; só não veio o link
        }
    }

    public function redirectUri(): string
    {
        return (string) (config('services.instagram.redirect_uri') ?: rtrim((string) config('app.url'), '/').'/api/v1/instagram/callback');
    }

    private function graph(string $path): string
    {
        $host = self::unified() ? 'https://graph.facebook.com/' : 'https://graph.instagram.com/';

        return $host.$this->version().'/'.ltrim($path, '/');
    }

    private function version(): string
    {
        return (string) (self::unified() ? config('services.facebook.graph_version', 'v23.0') : config('services.instagram.graph_version', 'v23.0'));
    }

    /** Executa a chamada e devolve o JSON; erro da Meta vira InstagramException com frase em português. */
    private function check(callable $call): array
    {
        try {
            /** @var Response $response */
            $response = $call();
        } catch (Throwable) {
            throw new InstagramException('Não foi possível falar com o Instagram agora. Tente de novo em instantes.');
        }

        if ($response->successful() && ! $response->json('error')) {
            return (array) $response->json();
        }

        $error = (array) ($response->json('error') ?? []);
        $code = isset($error['code']) ? (int) $error['code'] : (isset($response->json()['code']) ? (int) $response->json()['code'] : null);
        $subcode = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $metaMessage = (string) ($error['error_user_msg'] ?? $error['message'] ?? $response->json('error_message') ?? '');

        throw new InstagramException($this->friendly($code, $subcode, $metaMessage), $code, $subcode);
    }

    private function friendly(?int $code, ?int $subcode, string $metaMessage): string
    {
        if ($code === 190) {
            return 'O acesso ao Instagram venceu ou foi retirado. Conecte de novo em Integrações.';
        }
        if (in_array($code, [4, 9, 17, 32, 613], true)) {
            return 'O Instagram limitou as publicações desta conta por agora. Tente de novo mais tarde.';
        }
        if ($code === 10 || $code === 200) {
            return 'O Instagram não deu permissão para publicar nesta conta. Conecte de novo e aceite todas as permissões.';
        }
        if ($subcode === 2207026 || $subcode === 2207004 || $subcode === 2207052) {
            return 'O Instagram não aceitou a imagem (formato ou tamanho). Tente outra foto.';
        }
        if ($subcode === 2207003 || $subcode === 2207020) {
            return 'O Instagram demorou para baixar a imagem. Tente de novo.';
        }

        return $metaMessage !== '' ? 'Instagram: '.Str::limit($metaMessage, 200) : 'O Instagram recusou o pedido. Tente de novo.';
    }
}
