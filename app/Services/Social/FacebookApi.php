<?php

namespace App\Services\Social;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * API do Facebook para Páginas (Login do Facebook): a pessoa autoriza, escolhe a Página e o sistema publica nela.
 * Permissões: pages_show_list, pages_manage_posts e pages_read_engagement.
 *
 * O token da Página, tirado de um token de usuário de longa duração, não vence (só cai se a pessoa tirar o acesso,
 * trocar a senha ou perder o papel na Página).
 *  - post no feed: POST /{pagina}/photos (url + message);
 *  - story: a foto sobe sem publicar e vira story em POST /{pagina}/photo_stories.
 */
class FacebookApi
{
    public const SCOPES = 'pages_show_list,pages_manage_posts,pages_read_engagement,read_insights';

    public static function configured(): bool
    {
        return (bool) config('services.facebook.app_id') && (bool) config('services.facebook.app_secret');
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
            'client_id' => config('services.facebook.app_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'state' => $state,
        ]);
    }

    /** Código da volta → token de usuário de longa duração. */
    public function exchangeCode(string $code): string
    {
        $short = $this->check(fn () => Http::timeout(30)->get($this->graph('oauth/access_token'), [
            'client_id' => config('services.facebook.app_id'),
            'client_secret' => config('services.facebook.app_secret'),
            'redirect_uri' => $this->redirectUri(),
            'code' => $code,
        ]));
        $long = $this->check(fn () => Http::timeout(30)->get($this->graph('oauth/access_token'), [
            'grant_type' => 'fb_exchange_token',
            'client_id' => config('services.facebook.app_id'),
            'client_secret' => config('services.facebook.app_secret'),
            'fb_exchange_token' => (string) ($short['access_token'] ?? ''),
        ]));

        return (string) ($long['access_token'] ?? throw new FacebookException('O Facebook não devolveu o acesso. Tente conectar de novo.'));
    }

    /** Quem conectou: ['id', 'name'] */
    public function me(string $userToken): array
    {
        return $this->check(fn () => Http::timeout(30)->get($this->graph('me'), ['fields' => 'id,name', 'access_token' => $userToken]));
    }

    /** Páginas que a pessoa administra: [['id', 'name', 'access_token', 'picture_url']] */
    public function pages(string $userToken): array
    {
        $data = $this->check(fn () => Http::timeout(30)->get($this->graph('me/accounts'), [
            'fields' => 'id,name,access_token,picture{url}',
            'limit' => 100,
            'access_token' => $userToken,
        ]));

        return collect($data['data'] ?? [])
            ->filter(fn ($page) => ! empty($page['id']) && ! empty($page['access_token']))
            ->map(fn ($page) => [
                'id' => (string) $page['id'],
                'name' => (string) ($page['name'] ?? 'Página'),
                'access_token' => (string) $page['access_token'],
                'picture_url' => $page['picture']['data']['url'] ?? null,
            ])
            ->values()
            ->all();
    }

    /** Foto no feed da Página. Devolve o id do post. */
    public function publishPhoto(string $pageId, string $pageToken, string $imageUrl, ?string $caption): string
    {
        $data = $this->check(fn () => Http::asForm()->timeout(90)->post($this->graph("{$pageId}/photos"), array_filter([
            'url' => $imageUrl,
            'message' => $caption,
            'published' => 'true',
            'access_token' => $pageToken,
        ], fn ($v) => $v !== null && $v !== '')));

        return (string) ($data['post_id'] ?? $data['id'] ?? throw new FacebookException('O Facebook não confirmou a publicação.'));
    }

    /** Story da Página: sobe a foto sem publicar e publica como story. Devolve o id do post. */
    public function publishStory(string $pageId, string $pageToken, string $imageUrl): string
    {
        $photo = $this->check(fn () => Http::asForm()->timeout(90)->post($this->graph("{$pageId}/photos"), [
            'url' => $imageUrl,
            'published' => 'false',
            'access_token' => $pageToken,
        ]));
        $photoId = (string) ($photo['id'] ?? throw new FacebookException('O Facebook não aceitou a imagem do story.'));

        $story = $this->check(fn () => Http::asForm()->timeout(60)->post($this->graph("{$pageId}/photo_stories"), [
            'photo_id' => $photoId,
            'access_token' => $pageToken,
        ]));

        return (string) ($story['post_id'] ?? throw new FacebookException('O Facebook não confirmou o story.'));
    }

    /** Várias fotos num post só: sobe cada uma sem publicar e depois publica o post com todas. */
    public function publishCarousel(string $pageId, string $pageToken, array $imageUrls, ?string $caption): string
    {
        $ids = [];
        foreach ($imageUrls as $url) {
            $photo = $this->check(fn () => Http::asForm()->timeout(90)->post($this->graph("{$pageId}/photos"), [
                'url' => $url,
                'published' => 'false',
                'access_token' => $pageToken,
            ]));
            $ids[] = (string) ($photo['id'] ?? throw new FacebookException('O Facebook não aceitou uma das fotos.'));
        }

        $post = $this->check(fn () => Http::asForm()->timeout(60)->post($this->graph("{$pageId}/feed"), array_filter([
            'message' => $caption,
            'attached_media' => array_map(fn ($id) => json_encode(['media_fbid' => $id]), $ids),
            'access_token' => $pageToken,
        ], fn ($v) => $v !== null && $v !== '')));

        return (string) ($post['id'] ?? throw new FacebookException('O Facebook não confirmou a publicação.'));
    }

    /** Reels da Página: abre o envio, o Facebook baixa o vídeo pelo endereço e publica. Devolve o id do vídeo. */
    public function publishReel(string $pageId, string $pageToken, string $videoUrl, ?string $caption): string
    {
        $start = $this->check(fn () => Http::asForm()->timeout(60)->post($this->graph("{$pageId}/video_reels"), [
            'upload_phase' => 'start',
            'access_token' => $pageToken,
        ]));
        $videoId = (string) ($start['video_id'] ?? throw new FacebookException('O Facebook não abriu o envio do vídeo.'));

        $this->check(fn () => Http::withHeaders(['Authorization' => 'OAuth '.$pageToken, 'file_url' => $videoUrl])
            ->timeout(120)->post('https://rupload.facebook.com/video-upload/'.$this->version().'/'.$videoId));

        $this->check(fn () => Http::asForm()->timeout(60)->post($this->graph("{$pageId}/video_reels"), array_filter([
            'upload_phase' => 'finish',
            'video_id' => $videoId,
            'video_state' => 'PUBLISHED',
            'description' => $caption,
            'access_token' => $pageToken,
        ], fn ($v) => $v !== null && $v !== '')));

        return $videoId;
    }

    /**
     * Números de um post da Página: curtidas, comentários e compartilhamentos; alcance (posts) e reproduções
     * (Reels) quando a Meta deixar. Story da Página não tem números pela API.
     */
    public function metrics(string $id, string $pageToken, string $type): array
    {
        if ($type === 'story') {
            return [];
        }
        $reel = $type === 'reel';
        $data = $this->check(fn () => Http::timeout(30)->get($this->graph($id), [
            'fields' => $reel ? 'likes.summary(true).limit(0),comments.summary(true).limit(0)' : 'likes.summary(true).limit(0),comments.summary(true).limit(0),shares',
            'access_token' => $pageToken,
        ]));
        $metrics = array_filter([
            'likes' => $data['likes']['summary']['total_count'] ?? null,
            'comments' => $data['comments']['summary']['total_count'] ?? null,
            'shares' => $reel ? null : (int) ($data['shares']['count'] ?? 0),
        ], fn ($v) => $v !== null);

        try {
            $insights = $this->check(fn () => Http::timeout(30)->get($this->graph($reel ? "{$id}/video_insights" : "{$id}/insights"), [
                'metric' => $reel ? 'blue_reels_play_count,post_impressions_unique' : 'post_impressions_unique',
                'access_token' => $pageToken,
            ]));
            $extra = InstagramApi::insightValues($insights['data'] ?? []);
            if (isset($extra['blue_reels_play_count'])) {
                $extra['views'] = $extra['blue_reels_play_count'];
                unset($extra['blue_reels_play_count']);
            }
            $metrics += $extra;
        } catch (FacebookException) {
            // sem permissão de insights: ficam curtidas, comentários e compartilhamentos
        }

        return $metrics;
    }

    public function permalink(string $postId, string $token): ?string
    {
        try {
            return $this->check(fn () => Http::timeout(30)->get($this->graph($postId), ['fields' => 'permalink_url', 'access_token' => $token]))['permalink_url'] ?? null;
        } catch (FacebookException) {
            return null;
        }
    }

    public function redirectUri(): string
    {
        return (string) (config('services.facebook.redirect_uri') ?: rtrim((string) config('app.url'), '/').'/api/v1/facebook/callback');
    }

    private function version(): string
    {
        return (string) config('services.facebook.graph_version', 'v23.0');
    }

    private function graph(string $path): string
    {
        return 'https://graph.facebook.com/'.$this->version().'/'.ltrim($path, '/');
    }

    private function check(callable $call): array
    {
        try {
            /** @var Response $response */
            $response = $call();
        } catch (Throwable) {
            throw new FacebookException('Não foi possível falar com o Facebook agora. Tente de novo em instantes.');
        }

        if ($response->successful() && ! $response->json('error')) {
            return (array) $response->json();
        }

        $error = (array) ($response->json('error') ?? []);
        $code = isset($error['code']) ? (int) $error['code'] : null;
        $subcode = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $message = (string) ($error['error_user_msg'] ?? $error['message'] ?? '');

        throw new FacebookException($this->friendly($code, $message), $code, $subcode);
    }

    private function friendly(?int $code, string $message): string
    {
        return match (true) {
            $code === 190 => 'O acesso à Página do Facebook venceu ou foi retirado. Conecte de novo em Integrações.',
            in_array($code, [4, 17, 32, 368, 613], true) => 'O Facebook limitou as publicações desta Página por agora. Tente de novo mais tarde.',
            in_array($code, [10, 200], true) => 'O Facebook não deu permissão para publicar nesta Página. Conecte de novo e aceite todas as permissões.',
            $code === 324 => 'O Facebook não aceitou a imagem. Tente outra foto.',
            $message !== '' => 'Facebook: '.Str::limit($message, 200),
            default => 'O Facebook recusou o pedido. Tente de novo.',
        };
    }
}
