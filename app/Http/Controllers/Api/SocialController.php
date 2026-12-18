<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Services\Social\FacebookAccounts;
use App\Services\Social\FacebookApi;
use App\Services\Social\InstagramAccounts;
use App\Services\Social\InstagramApi;
use App\Services\Social\SignedRequest;
use App\Services\Social\SocialCaptions;
use App\Services\Social\SocialMedia;
use App\Services\Social\SocialMetrics;
use App\Services\Social\SocialScheduler;
use App\Services\Social\StoryArt;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Redes sociais (Pro, só o dono — ver TeamAccess): Instagram e Página do Facebook. Conectar as contas
 * (Integrações), postar no feed ou no story na hora ou agendado e a postagem automática (Marketing → Redes
 * sociais). Cada rede só aparece para os lojistas quando liberada em Admin → Sistema
 * (PlatformSetting::socialVisible); os admins da plataforma sempre veem.
 */
class SocialController extends Controller
{
    use EnforcesPlanLimits;

    public function __construct(private InstagramAccounts $instagram, private FacebookAccounts $facebook, private SocialMedia $media) {}

    /**
     * Arquivo que o PHP descartou antes da validação (acima do limite do servidor, sem pasta temporária, disco cheio):
     * sem isto a tela só diria "Envie o vídeo", como se nada tivesse sido escolhido.
     */
    private function rejectBrokenUpload(Request $request, string $field, int|float $maxMb): void
    {
        $file = $request->file($field);
        if (! $file || $file->isValid()) {
            return;
        }
        $error = $file->getError();
        $serverMb = (int) ini_get('upload_max_filesize');
        $message = match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => $serverMb > 0 && $serverMb < $maxMb
                ? "O servidor está aceitando arquivos de até {$serverMb} MB (o limite deveria ser {$maxMb} MB). Fale com o suporte."
                : "O arquivo pode ter até {$maxMb} MB.",
            UPLOAD_ERR_PARTIAL => 'O arquivo não chegou inteiro. Confira a internet e tente de novo.',
            default => 'O servidor não conseguiu receber o arquivo agora. Tente de novo em instantes.',
        };
        Log::warning("Upload de {$field} recusado pelo PHP (erro {$error}, upload_max_filesize ".ini_get('upload_max_filesize').', post_max_size '.ini_get('post_max_size').').');

        throw ValidationException::withMessages([$field => $message]);
    }

    /** Situação de cada rede para a loja. */
    public function show(Request $request)
    {
        $this->requirePro($request, 'Redes sociais');
        $company = $request->user()->company;
        $scheduled = SocialPost::where('company_id', $company->id)->where('status', SocialPost::STATUS_SCHEDULED)
            ->selectRaw('network, count(*) as total')->groupBy('network')->pluck('total', 'network');

        return response()->json([
            'instagram' => [
                'visible' => PlatformSetting::socialVisible(SocialAccount::INSTAGRAM, $request->user()),
                'available' => InstagramApi::configured(),
                'account' => $this->instagram->account($company)?->toPublic(),
                'scheduled_count' => (int) ($scheduled[SocialAccount::INSTAGRAM] ?? 0),
            ],
            'facebook' => [
                'visible' => PlatformSetting::socialVisible(SocialAccount::FACEBOOK, $request->user()),
                'available' => FacebookApi::configured(),
                'account' => $this->facebook->account($company)?->toPublic(),
                'scheduled_count' => (int) ($scheduled[SocialAccount::FACEBOOK] ?? 0),
            ],
        ]);
    }

    // ---- Instagram ----

    public function connectInstagram(Request $request)
    {
        $this->requireNetwork($request, SocialAccount::INSTAGRAM);

        return $this->connectResponse(fn () => $this->instagram->connectUrl($request->user()->company, $request->user()->id));
    }

    /** Volta do Instagram (navegador do lojista, sem login): grava a conta e devolve para Integrações. */
    public function instagramCallback(Request $request)
    {
        if ($request->query('error')) {
            return $this->backToIntegrations('instagram', ['instagram' => 'erro', 'motivo' => 'A conexão foi cancelada no Instagram.']);
        }
        try {
            $this->instagram->finish($request->query('state'), $request->query('code'));

            return $this->backToIntegrations('instagram', ['instagram' => 'conectado']);
        } catch (RuntimeException $e) {
            return $this->backToIntegrations('instagram', ['instagram' => 'erro', 'motivo' => $e->getMessage()]);
        }
    }

    /** Desconectar: os posts agendados ficam; na hora, falham pedindo para conectar de novo. */
    public function disconnectInstagram(Request $request)
    {
        $this->requirePro($request, 'Redes sociais');
        $this->instagram->disconnect($request->user()->company);

        return response()->json(['message' => 'Instagram desconectado.']);
    }

    /** Aviso da Meta: a pessoa tirou o acesso do app no Instagram. */
    public function instagramDeauthorize(Request $request)
    {
        $data = $this->instagram->parseSignedRequest($request->input('signed_request'));
        abort_unless($data && ! empty($data['user_id']), 400);
        $this->instagram->forgetExternal((string) $data['user_id']);

        return response()->json(['ok' => true]);
    }

    /** Pedido de exclusão de dados (exigido pela Meta): apaga a conta e devolve o código de confirmação. */
    public function instagramDataDeletion(Request $request)
    {
        $data = $this->instagram->parseSignedRequest($request->input('signed_request'));
        abort_unless($data && ! empty($data['user_id']), 400);
        $this->instagram->forgetExternal((string) $data['user_id']);

        return $this->deletionResponse();
    }

    // ---- Facebook (Página) ----

    public function connectFacebook(Request $request)
    {
        $this->requireNetwork($request, SocialAccount::FACEBOOK);

        return $this->connectResponse(fn () => $this->facebook->connectUrl($request->user()->company, $request->user()->id));
    }

    /** Volta do Facebook: uma Página conecta direto; várias voltam para a tela escolher (?facebook=escolher&escolha=…). */
    public function facebookCallback(Request $request)
    {
        if ($request->query('error')) {
            return $this->backToIntegrations('facebook', ['facebook' => 'erro', 'motivo' => 'A conexão foi cancelada no Facebook.']);
        }
        try {
            $result = $this->facebook->finish($request->query('state'), $request->query('code'));

            return $this->backToIntegrations('facebook', $result['choose'] ? ['facebook' => 'escolher', 'escolha' => $result['choose']] : ['facebook' => 'conectado']);
        } catch (RuntimeException $e) {
            return $this->backToIntegrations('facebook', ['facebook' => 'erro', 'motivo' => $e->getMessage()]);
        }
    }

    public function facebookPages(Request $request, string $token)
    {
        $this->requireNetwork($request, SocialAccount::FACEBOOK);
        try {
            return response()->json(['pages' => $this->facebook->pendingPages($request->user()->company, $token)]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function selectFacebookPage(Request $request)
    {
        $this->requireNetwork($request, SocialAccount::FACEBOOK);
        $data = $request->validate(['token' => ['required', 'string', 'max:64'], 'page_id' => ['required', 'string', 'max:64']]);
        try {
            $account = $this->facebook->choose($request->user()->company, $data['token'], $data['page_id']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['account' => $account->toPublic()]);
    }

    public function disconnectFacebook(Request $request)
    {
        $this->requirePro($request, 'Redes sociais');
        $this->facebook->disconnect($request->user()->company);

        return response()->json(['message' => 'Página do Facebook desconectada.']);
    }

    public function facebookDeauthorize(Request $request)
    {
        $data = SignedRequest::parse($request->input('signed_request'), (string) config('services.facebook.app_secret'));
        abort_unless($data && ! empty($data['user_id']), 400);
        $this->facebook->forgetOwner((string) $data['user_id']);

        return response()->json(['ok' => true]);
    }

    public function facebookDataDeletion(Request $request)
    {
        $data = SignedRequest::parse($request->input('signed_request'), (string) config('services.facebook.app_secret'));
        abort_unless($data && ! empty($data['user_id']), 400);
        $this->facebook->forgetOwner((string) $data['user_id']);

        return $this->deletionResponse();
    }

    // ---- Posts ----

    /** Agendados (do mais próximo) ou histórico (publicados e com falha, do mais novo), das redes liberadas. */
    public function posts(Request $request)
    {
        $networks = $this->requireAnyNetwork($request);
        $company = $request->user()->company;
        $view = $request->query('view') === 'history' ? 'history' : 'upcoming';

        $query = SocialPost::where('company_id', $company->id)->whereIn('network', $networks)->with('product:id,name');
        if ($view === 'upcoming') {
            $query->whereIn('status', [SocialPost::STATUS_SCHEDULED, SocialPost::STATUS_PUBLISHING])->orderBy('scheduled_at')->orderBy('id');
        } else {
            $query->whereIn('status', [SocialPost::STATUS_PUBLISHED, SocialPost::STATUS_FAILED])->orderByDesc('updated_at');
        }

        return response()->json($query->paginate(20));
    }

    /**
     * Um post por rede escolhida (cada um com o seu status), com a mesma mídia e legenda.
     *  - feed: uma foto (enviada ou a capa do produto);
     *  - story: arte automática do produto ou a imagem enviada em 9:16;
     *  - carousel: de 2 a 10 fotos (enviadas ou a galeria do produto);
     *  - reel: um vídeo (MP4 ou MOV).
     */
    public function storePost(Request $request)
    {
        $this->requireAnyNetwork($request);
        $company = $request->user()->company;
        $type = $request->input('type', SocialPost::TYPE_FEED);
        $videoMb = SocialPost::VIDEO_MAX_KB / 1024;
        $this->rejectBrokenUpload($request, 'video', $videoMb);
        $data = $request->validate([
            'type' => ['sometimes', Rule::in(SocialPost::TYPES)],
            'networks' => ['sometimes', 'array', 'min:1'],
            'networks.*' => [Rule::in(SocialPost::NETWORKS), 'distinct'],
            'caption' => ['nullable', 'string', 'max:'.SocialPost::CAPTION_MAX],
            'cta' => ['nullable', 'string', 'max:60'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'images' => ['nullable', 'array', 'max:'.SocialPost::CAROUSEL_MAX],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'video' => [$type === SocialPost::TYPE_REEL ? 'required' : 'nullable', 'file', 'mimetypes:video/mp4,video/quicktime', 'max:'.SocialPost::VIDEO_MAX_KB],
            'product_id' => ['nullable', 'integer'],
            'scheduled_at' => ['nullable', 'date', 'after:-5 minutes', 'before:+75 days'],
        ], [
            'networks.min' => 'Escolha pelo menos uma rede.',
            'image.image' => 'O arquivo precisa ser uma imagem.',
            'image.mimes' => 'Envie a imagem em JPG, PNG ou WebP.',
            'image.max' => 'A imagem pode ter até 8 MB.',
            'images.max' => 'O carrossel vai até '.SocialPost::CAROUSEL_MAX.' fotos.',
            'images.*.image' => 'Todos os arquivos do carrossel precisam ser imagens.',
            'images.*.mimes' => 'Envie as fotos do carrossel em JPG, PNG ou WebP.',
            'images.*.max' => 'Cada foto do carrossel pode ter até 8 MB.',
            'video.required' => 'Envie o vídeo do Reels.',
            'video.mimetypes' => 'Envie o vídeo em MP4 ou MOV.',
            'video.max' => "O vídeo pode ter até {$videoMb} MB.",
            'video.uploaded' => "O vídeo não chegou inteiro. Ele pode ter até {$videoMb} MB.",
            'scheduled_at.after' => 'Escolha um horário daqui para frente.',
            'scheduled_at.before' => 'Dá para agendar até 75 dias à frente.',
            'caption.max' => 'A legenda vai até '.SocialPost::CAPTION_MAX.' caracteres.',
        ]);
        $type = $data['type'] ?? SocialPost::TYPE_FEED;
        $story = $type === SocialPost::TYPE_STORY;
        if (! $story) {
            $this->checkHashtags($data['caption'] ?? null);
        }

        $networks = array_values(array_unique($data['networks'] ?? [SocialAccount::INSTAGRAM]));
        foreach ($networks as $network) {
            abort_unless(PlatformSetting::socialVisible($network, $request->user()), 404);
            $account = SocialAccount::where('company_id', $company->id)->where('network', $network)->first();
            if (! $account || ! $account->isActive()) {
                $label = $network === SocialAccount::FACEBOOK ? 'a Página do Facebook' : 'o Instagram';
                throw ValidationException::withMessages(['networks' => "Conecte {$label} em Integrações antes de criar posts."]);
            }
        }

        $product = isset($data['product_id']) ? $company->products()->with(['category.parent', 'variations'])->findOrFail($data['product_id']) : null;
        $paths = $this->mediaFor($request, $type, $product, $data['cta'] ?? null);

        $scheduledAt = $this->when($data['scheduled_at'] ?? null);
        $posts = collect($networks)->map(fn (string $network, int $i) => SocialPost::create([
            'company_id' => $company->id,
            'network' => $network,
            'type' => $type,
            // Story não tem legenda
            'caption' => $story ? null : $this->cleanCaption($data['caption'] ?? null),
            // Cada rede com os seus arquivos (excluir um post não apaga a mídia do outro)
            'media' => $i === 0 ? $paths : array_map(fn ($path) => $this->media->copy($company, $path), $paths),
            'product_id' => $product?->id,
            'origin' => SocialPost::ORIGIN_MANUAL,
            'scheduled_at' => $scheduledAt,
            'status' => SocialPost::STATUS_SCHEDULED,
            'created_by' => $request->user()->id,
        ])->load('product:id,name'));

        return response()->json(['posts' => $posts->values()], 201);
    }

    /** Prepara a mídia do post conforme o tipo. Devolve os caminhos dos arquivos. */
    private function mediaFor(Request $request, string $type, ?Product $product, ?string $cta): array
    {
        $company = $request->user()->company;
        $upload = $request->file('image');
        $uploads = array_values($request->file('images') ?? []);

        if ($type === SocialPost::TYPE_REEL) {
            return [$this->media->video($company, $request->file('video'))];
        }
        if ($type === SocialPost::TYPE_CAROUSEL) {
            if ($uploads !== []) {
                if (count($uploads) < SocialPost::CAROUSEL_MIN) {
                    throw ValidationException::withMessages(['images' => 'O carrossel precisa de pelo menos 2 fotos.']);
                }

                return $this->media->carouselFromUploads($company, $uploads);
            }
            if ($product) {
                return $this->media->carouselFromProduct($company, $product);
            }
            throw ValidationException::withMessages(['images' => 'Envie de 2 a 10 fotos ou escolha um produto com fotos.']);
        }
        if (! $upload && ! $product) {
            throw ValidationException::withMessages(['image' => 'Envie uma imagem ou escolha um produto.']);
        }
        if ($type === SocialPost::TYPE_STORY) {
            return [$upload ? $this->media->storyFromUpload($company, $upload) : $this->media->storyFromProduct($company, $product, $cta)];
        }

        return [$upload ? $this->media->fromUpload($company, $upload) : $this->media->fromProduct($company, $product)];
    }

    /** Números dos últimos dias (padrão 30): totais, por rede e os posts que mais alcançaram. */
    public function insights(Request $request, SocialMetrics $metrics)
    {
        $networks = $this->requireAnyNetwork($request);
        $days = (int) $request->query('days', 30);

        return response()->json($metrics->summary($request->user()->company, $networks, in_array($days, [7, 30, 90], true) ? $days : 30));
    }

    /** Muda a legenda e o horário de um post agendado. */
    public function updatePost(Request $request, SocialPost $post)
    {
        $this->own($request, $post);
        $this->requireNetwork($request, $post->network);
        abort_unless($post->status === SocialPost::STATUS_SCHEDULED, 422, 'Só dá para editar um post que ainda está agendado.');
        $data = $request->validate([
            'caption' => ['sometimes', 'nullable', 'string', 'max:'.SocialPost::CAPTION_MAX],
            'scheduled_at' => ['sometimes', 'date', 'after:-5 minutes', 'before:+75 days'],
        ], [
            'scheduled_at.after' => 'Escolha um horário daqui para frente.',
            'scheduled_at.before' => 'Dá para agendar até 75 dias à frente.',
        ]);
        if (! $post->hasCaption()) {
            unset($data['caption']);
        }
        if (array_key_exists('caption', $data)) {
            $this->checkHashtags($data['caption']);
            $data['caption'] = $this->cleanCaption($data['caption']);
            $data['container_id'] = null; // a legenda vai no container
        }
        if (isset($data['scheduled_at'])) {
            $data['scheduled_at'] = $this->when($data['scheduled_at']);
        }
        $post->update($data);

        return response()->json($post->fresh()->load('product:id,name'));
    }

    /** Falhou: volta para a fila agora. */
    public function retryPost(Request $request, SocialPost $post)
    {
        $this->own($request, $post);
        $this->requireNetwork($request, $post->network);
        abort_unless($post->status === SocialPost::STATUS_FAILED, 422, 'Só dá para tentar de novo um post que falhou.');
        $post->update(['status' => SocialPost::STATUS_SCHEDULED, 'scheduled_at' => now(), 'error' => null, 'attempts' => 0]);

        return response()->json($post->fresh()->load('product:id,name'));
    }

    /** Agendado ou com falha: cancela. Publicado: sai do histórico (o post continua na rede). */
    public function destroyPost(Request $request, SocialPost $post)
    {
        $this->own($request, $post);
        $this->requireNetwork($request, $post->network);
        abort_if($post->status === SocialPost::STATUS_PUBLISHING, 422, 'Esse post está sendo publicado agora. Espere um instante.');
        $this->media->delete($post->media);
        $post->delete();

        return response()->noContent();
    }

    /** Prévia da arte automática do story (JPEG), para a tela mostrar antes de agendar. */
    public function storyPreview(Request $request, StoryArt $art)
    {
        $this->requireAnyNetwork($request);
        $data = $request->validate(['product_id' => ['required', 'integer'], 'cta' => ['nullable', 'string', 'max:60']]);
        $company = $request->user()->company;
        $product = $company->products()->with(['category.parent', 'variations'])->findOrFail($data['product_id']);
        $bytes = $art->product($company, $product, $data['cta'] ?? null);
        abort_unless($bytes, 422, 'Não deu para gerar a arte agora.');

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store']);
    }

    /** Legenda sugerida para um produto: modelo pronto, ou escrita pela IA (ai=1). */
    public function caption(Request $request, SocialCaptions $captions)
    {
        $this->requireAnyNetwork($request);
        $data = $request->validate(['product_id' => ['required', 'integer'], 'ai' => ['sometimes', 'boolean'], 'instructions' => ['nullable', 'string', 'max:300']]);
        $company = $request->user()->company;
        $product = $company->products()->with(['category.parent', 'variations'])->findOrFail($data['product_id']);

        $text = ! empty($data['ai']) ? $captions->ai($company, $product, $data['instructions'] ?? null) : $captions->template($company, $product);

        return response()->json(['caption' => $this->cleanCaption($text)]);
    }

    // ---- Postagem automática ----

    public function schedule(Request $request, SocialScheduler $scheduler)
    {
        $this->requireAnyNetwork($request);

        return response()->json($this->schedulePayload($request->user()->company, $scheduler));
    }

    public function updateSchedule(Request $request, SocialScheduler $scheduler)
    {
        $this->requireAnyNetwork($request);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['integer', 'between:1,7', 'distinct'],
            'times' => ['required', 'array', 'min:1', 'max:4'],
            'times.*' => ['string', 'date_format:H:i', 'distinct'],
            'type' => ['required', Rule::in(['feed', 'story', 'both'])],
            'networks' => ['required', 'array', 'min:1'],
            'networks.*' => [Rule::in(SocialPost::NETWORKS), 'distinct'],
            'only_in_stock' => ['required', 'boolean'],
            'ai_caption' => ['required', 'boolean'],
        ], [
            'days.min' => 'Escolha pelo menos um dia.',
            'times.min' => 'Informe pelo menos um horário.',
            'times.max' => 'No máximo 4 horários por dia.',
            'times.*.distinct' => 'Há horários repetidos.',
            'networks.min' => 'Escolha pelo menos uma rede.',
        ]);
        foreach ($data['networks'] as $network) {
            abort_unless(PlatformSetting::socialVisible($network, $request->user()), 422, 'Essa rede ainda não está disponível.');
        }

        $company = $request->user()->company;
        $schedule = $scheduler->forCompany($company);
        $data['days'] = collect($data['days'])->map(fn ($d) => (int) $d)->sort()->values()->all();
        $data['times'] = collect($data['times'])->sort()->values()->all();
        $schedule->fill($data + ['updated_by' => $request->user()->id]);
        // Salvar nunca dispara um horário que acabou de passar (só os próximos)
        $schedule->last_slot = $scheduler->dueSlot($schedule, now($company->timezone ?: 'America/Sao_Paulo')) ?? $schedule->last_slot;
        $schedule->save();

        return response()->json($this->schedulePayload($company, $scheduler));
    }

    private function schedulePayload(Company $company, SocialScheduler $scheduler): array
    {
        $schedule = $scheduler->forCompany($company);
        $eligible = $scheduler->eligibleProducts($company, $schedule);
        $next = $scheduler->nextRun($schedule, now($company->timezone ?: 'America/Sao_Paulo'));

        return [
            'enabled' => (bool) $schedule->enabled,
            'days' => $schedule->days,
            'times' => $schedule->times,
            'type' => $schedule->type,
            'networks' => $schedule->networks,
            'only_in_stock' => (bool) $schedule->only_in_stock,
            'ai_caption' => (bool) $schedule->ai_caption,
            'eligible_count' => $eligible->count(),
            'next_product' => $eligible->first()?->only(['id', 'name']),
            'next_run_at' => $next?->toIso8601String(),
            'ready_networks' => $schedule->exists ? $scheduler->readyNetworks($company, $schedule->loadMissing('editor')) : [],
        ];
    }

    // ---- Apoio ----

    private function connectResponse(callable $url)
    {
        try {
            return response()->json(['url' => $url()]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function backToIntegrations(string $anchor, array $query)
    {
        return redirect()->away(rtrim((string) config('services.frontend_url'), '/').'/integrations?'.http_build_query($query).'#'.$anchor);
    }

    private function deletionResponse()
    {
        $code = Str::upper(Str::random(12));

        return response()->json([
            'url' => rtrim((string) config('services.frontend_url'), '/').'/privacidade?exclusao='.$code,
            'confirmation_code' => $code,
        ]);
    }

    /** Horário pedido (a tela manda com fuso); vazio ou já passado = agora. */
    private function when(?string $value): Carbon
    {
        $at = $value ? Carbon::parse($value)->utc() : now();

        return $at->isPast() ? now() : $at;
    }

    private function cleanCaption(?string $caption): ?string
    {
        $caption = trim(str_replace("\r\n", "\n", (string) $caption));

        return $caption === '' ? null : Str::limit($caption, SocialPost::CAPTION_MAX, '');
    }

    private function checkHashtags(?string $caption): void
    {
        if (preg_match_all('/#[\p{L}\p{N}_]+/u', (string) $caption) > SocialPost::HASHTAGS_MAX) {
            throw ValidationException::withMessages(['caption' => 'O Instagram aceita até '.SocialPost::HASHTAGS_MAX.' hashtags por post.']);
        }
    }

    private function requireNetwork(Request $request, string $network): void
    {
        $this->requirePro($request, 'Redes sociais');
        abort_unless(PlatformSetting::socialVisible($network, $request->user()), 404);
    }

    /** Pelo menos uma rede liberada; devolve as liberadas. */
    private function requireAnyNetwork(Request $request): array
    {
        $this->requirePro($request, 'Redes sociais');
        $networks = array_values(array_filter(SocialPost::NETWORKS, fn ($n) => PlatformSetting::socialVisible($n, $request->user())));
        abort_if($networks === [], 404);

        return $networks;
    }

    private function own(Request $request, SocialPost $post): void
    {
        abort_unless($post->company_id === $request->user()->company_id, 404);
    }
}
