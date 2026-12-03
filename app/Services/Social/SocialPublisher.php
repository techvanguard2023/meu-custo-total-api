<?php

namespace App\Services\Social;

use App\Models\PlatformSetting;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Publica os posts que chegaram no horário (social:publish, a cada minuto).
 *  - rede escondida no admin (Admin → Sistema): os posts da loja ficam parados até religar — a não ser que quem
 *    agendou seja admin da plataforma (para testar);
 *  - loja que saiu do Pro: o post falha com o motivo;
 *  - "publicando" há mais de 15 min (o processo caiu no meio): falha pedindo para conferir o perfil antes de
 *    tentar de novo, para não sair repetido.
 */
class SocialPublisher
{
    private const BATCH = 30;

    /** Vezes que espera o Instagram processar a imagem antes de deixar para o próximo minuto */
    private const STATUS_CHECKS = 5;

    private const MAX_ATTEMPTS = 5;

    /** Vídeo demora mais para o Instagram processar: até ~20 minutos (uma tentativa por minuto) */
    private const MAX_ATTEMPTS_VIDEO = 20;

    public function __construct(private InstagramApi $api, private InstagramAccounts $accounts, private FacebookApi $facebook) {}

    /** Devolve quantos posts publicou. */
    public function run(): int
    {
        $this->failStuck();

        $published = 0;
        $due = SocialPost::with(['company', 'creator'])
            ->where('status', SocialPost::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->limit(self::BATCH)
            ->get();

        foreach ($due as $post) {
            if (! PlatformSetting::socialVisible($post->network, $post->creator)) {
                continue; // pausado pela plataforma
            }
            // Trava: só um processo pega o post
            $taken = SocialPost::where('id', $post->id)->where('status', SocialPost::STATUS_SCHEDULED)
                ->update(['status' => SocialPost::STATUS_PUBLISHING, 'attempts' => $post->attempts + 1, 'updated_at' => now()]);
            if (! $taken) {
                continue;
            }
            $post->refresh();
            if ($this->publish($post)) {
                $published++;
            }
        }

        return $published;
    }

    /** Publica um post já marcado como "publicando". true = saiu na rede. */
    public function publish(SocialPost $post): bool
    {
        $facebook = $post->network === SocialAccount::FACEBOOK;
        if (! $post->company?->isPro()) {
            return $this->fail($post, 'Publicar nas redes sociais é do plano Pro.');
        }
        $account = SocialAccount::where('company_id', $post->company_id)->where('network', $post->network)->first();
        if (! $account || ! $account->isActive()) {
            return $this->fail($post, $facebook
                ? 'A Página do Facebook não está conectada. Conecte de novo em Integrações e tente outra vez.'
                : 'O Instagram não está conectado. Conecte de novo em Integrações e tente outra vez.');
        }

        return $facebook ? $this->publishFacebook($post, $account) : $this->publishInstagram($post, $account);
    }

    /** Página do Facebook: publica numa chamada só (o story em duas, mas sem esperar processamento). */
    private function publishFacebook(SocialPost $post, SocialAccount $account): bool
    {
        try {
            $urls = $this->urls($post);
            $token = $account->access_token;
            $postId = match ($post->type) {
                SocialPost::TYPE_STORY => $this->facebook->publishStory($account->external_id, $token, $urls[0]),
                SocialPost::TYPE_CAROUSEL => $this->facebook->publishCarousel($account->external_id, $token, $urls, $post->caption),
                SocialPost::TYPE_REEL => $this->facebook->publishReel($account->external_id, $token, $urls[0], $post->caption),
                default => $this->facebook->publishPhoto($account->external_id, $token, $urls[0], $post->caption),
            };
            $post->update([
                'status' => SocialPost::STATUS_PUBLISHED,
                'external_id' => $postId,
                // O Reels ainda está processando no Facebook: o link direto já funciona
                'permalink' => $post->isVideo() ? "https://www.facebook.com/reel/{$postId}" : $this->facebook->permalink($postId, $token),
                'published_at' => now(),
                'error' => null,
            ]);

            return true;
        } catch (InstagramException $e) {
            $this->accounts->failed($account, $e);
            Log::info("Facebook: post {$post->id} da loja {$post->company_id} falhou: {$e->getMessage()}");

            return $this->fail($post, $e->getMessage());
        }
    }

    private function publishInstagram(SocialPost $post, SocialAccount $account): bool
    {
        try {
            $token = $this->accounts->token($account);

            if (! $post->container_id) {
                $post->update(['container_id' => $this->container($post, $account->external_id, $token)]);
            }

            if (! $this->ready($post, $token)) {
                // Ainda processando: tenta no próximo minuto (até MAX_ATTEMPTS)
                if ($post->attempts >= ($post->isVideo() ? self::MAX_ATTEMPTS_VIDEO : self::MAX_ATTEMPTS)) {
                    return $this->fail($post, $post->isVideo()
                        ? 'O Instagram não terminou de processar o vídeo. Confira o formato (MP4 ou MOV, em pé, de 3 segundos a 15 minutos) e tente de novo.'
                        : 'O Instagram não terminou de processar a imagem. Tente de novo.');
                }
                $post->update(['status' => SocialPost::STATUS_SCHEDULED]);

                return false;
            }

            $mediaId = $this->api->publish($account->external_id, $token, $post->container_id);
            $post->update([
                'status' => SocialPost::STATUS_PUBLISHED,
                'external_id' => $mediaId,
                'permalink' => $this->api->permalink($mediaId, $token),
                'published_at' => now(),
                'error' => null,
            ]);

            return true;
        } catch (InstagramException $e) {
            $this->accounts->failed($account, $e);
            Log::info("Instagram: post {$post->id} da loja {$post->company_id} falhou: {$e->getMessage()}");

            return $this->fail($post, $e->getMessage(), keepContainer: ! $e->tokenInvalid());
        }
    }

    /** Cria o container do post no Instagram (carrossel: um por foto e o do carrossel com eles). */
    private function container(SocialPost $post, string $igUserId, string $token): string
    {
        $urls = $this->urls($post);

        return match ($post->type) {
            SocialPost::TYPE_CAROUSEL => $this->api->createCarousel($igUserId, $token, array_map(fn ($url) => $this->api->createCarouselItem($igUserId, $token, $url), $urls), $post->caption),
            SocialPost::TYPE_REEL => $this->api->createReel($igUserId, $token, $urls[0], $post->caption),
            default => $this->api->createImage($igUserId, $token, $urls[0], $post->caption, $post->type === SocialPost::TYPE_STORY),
        };
    }

    private function urls(SocialPost $post): array
    {
        $urls = array_map(fn ($path) => Storage::disk('public')->url($path), $post->media ?? []);
        if ($urls === []) {
            throw new InstagramException('O post está sem imagem. Exclua e crie de novo.');
        }

        return $urls;
    }

    private function ready(SocialPost $post, string $token): bool
    {
        for ($i = 0; $i < self::STATUS_CHECKS; $i++) {
            $status = $this->api->containerStatus($post->container_id, $token);
            if ($status === 'FINISHED') {
                return true;
            }
            if (in_array($status, ['ERROR', 'EXPIRED'], true)) {
                $post->update(['container_id' => null]);
                throw new InstagramException($post->isVideo()
                    ? 'O Instagram não conseguiu processar o vídeo. Envie em MP4 ou MOV, em pé (9:16), de 3 segundos a 15 minutos.'
                    : 'O Instagram não conseguiu processar a imagem. Tente outra foto.');
            }
            Sleep::for(2)->seconds();
        }

        return false;
    }

    private function fail(SocialPost $post, string $message, bool $keepContainer = false): bool
    {
        $post->update(array_merge(
            ['status' => SocialPost::STATUS_FAILED, 'error' => Str::limit($message, 280)],
            $keepContainer ? [] : ['container_id' => null],
        ));

        return false;
    }

    private function failStuck(): void
    {
        SocialPost::where('status', SocialPost::STATUS_PUBLISHING)->where('updated_at', '<', now()->subMinutes(15))
            ->update([
                'status' => SocialPost::STATUS_FAILED,
                'error' => 'A publicação não foi confirmada. Confira no perfil da rede antes de tentar de novo, para não sair repetido.',
                'updated_at' => now(),
            ]);
    }
}
