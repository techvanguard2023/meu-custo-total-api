<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\OfferGroup;
use App\Models\OfferPost;
use App\Models\OfferSeries;
use App\Models\Product;
use App\Services\Coupons;
use App\Services\OfferMetrics;
use App\Services\OfferPublisher;
use App\Services\OfferTextAi;
use App\Services\OfferScheduler;
use App\Services\OfferSeriesManager;
use App\Services\WahaClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Grupos e canais de ofertas no WhatsApp (Pro, só o dono — ver TeamAccess). */
class OfferController extends Controller
{
    use EnforcesPlanLimits;

    public function __construct(private OfferSeriesManager $manager, private OfferPublisher $publisher) {}

    public function index(Request $request, OfferMetrics $metrics)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $company = $request->user()->company;

        // Últimas 20 da loja e 20 dos achadinhos (cada aba da tela mostra as suas)
        $recent = fn (bool $affiliate) => OfferPost::where('company_id', $company->id)
            ->where('origin', $affiliate ? 'like' : 'not like', 'affiliate%')
            ->with('deliveries')->latest('id')->limit(20)->get();
        $posts = $recent(false)->concat($recent(true))->sortByDesc('id')->values();
        $numbers = $metrics->forPosts($company, $posts);

        return response()->json([
            'series' => OfferSeries::where('company_id', $company->id)->with(['groups', 'company', 'coupon'])->latest('id')->get()
                ->map(fn (OfferSeries $s) => $this->seriesPayload($s))->values(),
            'shared_products' => $company->products()->where('share_in_offers', true)->count(),
            'ai_enabled' => app(OfferTextAi::class)->isConfigured(),
            'summary' => $metrics->summary($company),
            'sales_window_hours' => OfferMetrics::SALES_WINDOW_HOURS,
            'posts' => $posts->map(fn (OfferPost $p) => $this->postPayload($p, $numbers))->values(),
        ]);
    }

    /**
     * GET /offers/posts?type=store|affiliate&page=N — histórico de envios de uma aba (ofertas da loja ou achadinhos),
     * 10 por página, com cliques e pedidos de cada envio.
     */
    public function posts(Request $request, OfferMetrics $metrics)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $data = $request->validate([
            'type' => ['required', Rule::in(['store', 'affiliate'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $company = $request->user()->company;

        $page = OfferPost::where('company_id', $company->id)
            ->where('origin', $data['type'] === 'affiliate' ? 'like' : 'not like', 'affiliate%')
            ->with('deliveries')
            ->latest('id')
            ->paginate(\App\Http\Controllers\Api\AffiliateOfferController::PER_PAGE, ['*'], 'page', (int) ($data['page'] ?? 1));
        $posts = collect($page->items());
        $numbers = $metrics->forPosts($company, $posts);

        return response()->json([
            'posts' => $posts->map(fn (OfferPost $p) => $this->postPayload($p, $numbers))->values(),
            'pagination' => \App\Http\Controllers\Api\AffiliateOfferController::pagination($page),
        ]);
    }

    private function postPayload(OfferPost $p, array $numbers): array
    {
        return [
            'id' => $p->id,
            'product_name' => $p->product_name,
            'origin' => $p->origin,
            'created_at' => $p->created_at?->toIso8601String(),
            'metrics' => $numbers[$p->id] ?? null,
            'deliveries' => $p->deliveries->map(fn ($d) => [
                'target' => $d->target_label,
                'status' => $d->status,
                'error' => $d->error,
                'sent_at' => $d->sent_at?->toIso8601String(),
            ])->values(),
        ];
    }

    /** Canais que a loja já administra no WhatsApp (pra usar um existente em vez de criar outro). */
    public function channels(Request $request, WahaClient $waha)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $session = $this->manager->ensureConnected($request->user()->company);

        return response()->json($waha->listOwnChannels($session));
    }

    public function store(Request $request)
    {
        $this->requirePro($request, 'Grupos de ofertas');

        // Telegram: grupo ou canal que a loja já tem, com o bot dela como administrador
        if ($request->input('platform') === OfferSeries::PLATFORM_TELEGRAM) {
            $data = $request->validate([
                'purpose' => ['sometimes', Rule::in([OfferSeries::PURPOSE_STORE, OfferSeries::PURPOSE_AFFILIATE])],
                'telegram_chat_id' => ['required', 'integer'],
                'name' => ['nullable', 'string', 'max:60'],
                'description' => ['nullable', 'string', 'max:500'],
            ], ['telegram_chat_id.required' => 'Escolha o grupo ou canal do Telegram.']);

            return response()->json($this->seriesPayload($this->manager->createTelegram($request->user()->company, $data)->load('company')), 201);
        }

        $data = $request->validate([
            'kind' => ['required', Rule::in([OfferSeries::KIND_GROUP, OfferSeries::KIND_CHANNEL])],
            // Produtos da loja ou achadinhos (links de afiliado) — uma série recebe só o seu tipo
            'purpose' => ['sometimes', Rule::in([OfferSeries::PURPOSE_STORE, OfferSeries::PURPOSE_AFFILIATE])],
            'name' => ['required', 'string', 'min:3', 'max:60'],
            'description' => ['nullable', 'string', 'max:500'],
            'capacity' => ['nullable', 'integer', 'min:50', 'max:1000'],
            'backup_admin_phone' => ['nullable', 'string', 'max:30', 'regex:/^[\d\s()+\-]{10,}$/'],
            'channel_jid' => ['nullable', 'string', 'max:100'],
        ], [
            'backup_admin_phone.regex' => 'Informe o WhatsApp do segundo administrador com DDD.',
            'capacity.max' => 'O WhatsApp aceita no máximo 1.024 pessoas por grupo — use até 1.000.',
        ]);

        $series = $this->manager->create($request->user()->company, $data);

        return response()->json($this->seriesPayload($series), 201);
    }

    /** Muda o que vale daqui pra frente: descrição e capacidade dos próximos grupos, segundo admin, pausa. */
    public function update(Request $request, OfferSeries $series)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $this->authorizeSeries($request, $series);

        $data = $request->validate([
            // Nome do link (/ofertas/{slug}): letras minúsculas, números e hífens
            'slug' => ['sometimes', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('offer_series', 'slug')->ignore($series->id)],
            'capacity' => ['sometimes', 'integer', 'min:50', 'max:1000'],
            'backup_admin_phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[\d\s()+\-]{10,}$/'],
            'active' => ['sometimes', 'boolean'],
            // Novo nome: os grupos viram "Nome #1", "#2"... no WhatsApp
            'name' => ['sometimes', 'string', 'min:3', 'max:60'],
            // Foto padrão de todos os grupos (atuais e os próximos) ou só do atual
            'image_all_groups' => ['sometimes', 'boolean'],
            // Cupom exclusivo da série (vai em cada oferta); null tira
            'coupon_id' => ['sometimes', 'nullable', 'integer', Rule::exists('coupons', 'id')->where('company_id', $series->company_id)],
            // Achadinhos: linha "Link de afiliado" no fim de cada oferta
            'affiliate_disclosure' => ['sometimes', 'boolean'],
        ], [
            'slug.regex' => 'Use só letras minúsculas, números e hífens (ex: grupo-ofertas).',
            'slug.unique' => 'Esse endereço já está em uso. Escolha outro.',
        ]);

        // Cupom da loja só faz sentido nos grupos da loja (o achadinho leva o cupom da loja de origem)
        abort_if($series->isAffiliate() && ! empty($data['coupon_id']), 422, 'Grupo de achadinhos não usa cupom da loja.');

        $renamed = null;
        if (isset($data['name']) && trim($data['name']) !== $series->name) {
            $renamed = $this->manager->rename($series->load(['company', 'groups']), trim($data['name']));
        }
        unset($data['name']);

        $series->update($data);

        // Passou a ser a foto de todos os grupos: aplica nos que ainda não têm
        $picture = null;
        if ($series->wasChanged('image_all_groups') && $series->image_all_groups && $series->image_path) {
            $picture = $this->manager->applyPicture($series->load(['company', 'groups']));
        }

        // Segundo admin informado/trocado: o número novo entra em todos os grupos (o anterior, se havia,
        // continua admin no WhatsApp até alguém tirar pelo celular)
        if ($series->wasChanged('backup_admin_phone') && $series->backup_admin_phone) {
            $series->groups()->update(['backup_admin_added' => false]);
            $this->manager->addBackupAdminToGroups($series->load('company'));
        }

        return response()->json($this->seriesPayload($series->fresh('groups')) + array_filter([
            'renamed' => $renamed && array_sum($renamed) > 0 ? ['ok' => $renamed[0], 'failed' => $renamed[1]] : null,
            'picture' => $picture ? ['ok' => $picture[0], 'failed' => $picture[1]] : null,
        ]));
    }

    /** Foto dos grupos (só grupos — a do canal se troca pelo celular). */
    public function uploadImage(Request $request, OfferSeries $series)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $this->authorizeSeries($request, $series);
        abort_if($series->isChannel(), 422, 'A foto do canal se troca pelo celular, no próprio canal.');

        $data = $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'all_groups' => ['required', 'boolean'],
        ], [
            'image.max' => 'A imagem pode ter até 5 MB.',
            'image.image' => 'Envie uma imagem (JPG, PNG ou WEBP).',
            'image.mimes' => 'Envie uma imagem (JPG, PNG ou WEBP).',
        ]);

        $series->load(['company', 'groups']);
        $this->manager->ensureConnected($series->company);
        $this->manager->storePicture($series, $request->file('image'));
        $series->update(['image_all_groups' => (bool) $data['all_groups']]);
        [$ok, $failed] = $this->manager->applyPicture($series->fresh(['company', 'groups']));

        return response()->json($this->seriesPayload($series->fresh('groups')) + ['picture' => ['ok' => $ok, 'failed' => $failed]]);
    }

    public function destroyImage(Request $request, OfferSeries $series)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $this->authorizeSeries($request, $series);

        $this->manager->removePicture($series->load(['company', 'groups']));

        return response()->json($this->seriesPayload($series->fresh('groups')));
    }

    /** Para de usar a série no sistema. Os grupos/canal continuam existindo no WhatsApp. */
    public function destroy(Request $request, OfferSeries $series)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $this->authorizeSeries($request, $series);
        // O que ainda estava na fila pra este destino não sai mais
        \App\Models\OfferDelivery::where('offer_series_id', $series->id)->where('status', \App\Models\OfferDelivery::STATUS_PENDING)->delete();
        $series->delete();

        return response()->json(['message' => $series->isTelegram()
            ? 'Removido do sistema. O grupo/canal continua no Telegram.'
            : 'Removido do sistema. Os grupos/canal continuam no WhatsApp.']);
    }

    /** Botão "Atualizar": confere a lotação agora (e abre o próximo grupo, se precisar). */
    public function check(Request $request, OfferSeries $series)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $this->authorizeSeries($request, $series);
        $this->manager->checkGroups($series->load(['company', 'groups']));

        return response()->json($this->seriesPayload($series->fresh('groups')));
    }

    /** "Enviar agora": o produto entra na fila de todos os grupos/canais ativos. */
    public function post(Request $request)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $data = $request->validate(['product_id' => ['required', 'integer']]);
        $company = $request->user()->company;
        $product = $company->products()->findOrFail($data['product_id']);

        abort_unless($product->active && $product->show_in_catalog, 422, 'Só dá pra divulgar produto ativo e visível no catálogo (o link da oferta leva pra ele).');

        $count = $this->publisher->queue($company, $product);
        abort_if($count === 0, 422, 'Crie um grupo ou canal de ofertas antes de divulgar.');

        return response()->json([
            'deliveries' => $count,
            'message' => $count === 1 ? 'Oferta na fila — sai em até 1 minuto.' : "Oferta na fila — sai um grupo/canal por minuto ({$count} no total).",
        ]);
    }

    /** Redes sociais nos grupos: texto pronto (com as redes cadastradas no catálogo) e os grupos/canais ativos. */
    public function social(Request $request)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $company = $request->user()->company;

        return response()->json([
            'text' => $this->publisher->socialMessage($company),
            'targets' => $this->publisher->allTargets($company)->map(fn ($t) => [
                'key' => $t['key'],
                'label' => $t['label'],
                'series' => $t['series']->name,
                'kind' => $t['series']->kind,
                'purpose' => $t['series']->purpose,
            ])->values(),
        ]);
    }

    /** Manda o texto (editado na tela) pros grupos/canais escolhidos — sem escolha, todos. */
    public function postSocial(Request $request)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $data = $request->validate([
            'text' => ['required', 'string', 'max:3000'],
            'targets' => ['nullable', 'array'],
            'targets.*' => ['string', 'max:20'],
        ], ['text.required' => 'Escreva a mensagem.']);
        $company = $request->user()->company;

        $all = $this->publisher->allTargets($company);
        $targets = empty($data['targets']) ? $all : $all->whereIn('key', $data['targets'])->values();
        abort_if($all->isEmpty(), 422, 'Crie um grupo ou canal de ofertas antes de enviar.');
        abort_if($targets->isEmpty(), 422, 'Escolha pelo menos um grupo ou canal.');

        $count = $this->publisher->queueMessage($company, trim($data['text']), $targets, 'Redes sociais');

        return response()->json([
            'deliveries' => $count,
            'message' => $count === 1 ? 'Mensagem na fila — sai em até 1 minuto.' : "Mensagem na fila — sai um grupo/canal por minuto ({$count} no total).",
        ]);
    }

    /** Liga/desliga o produto na divulgação das ofertas. */
    public function toggleProduct(Request $request, Product $product)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        abort_unless($product->company_id === $request->user()->company_id, 404);
        $data = $request->validate(['share' => ['required', 'boolean']]);

        abort_if(
            $data['share'] && ! ($product->active && $product->show_in_catalog),
            422,
            'Só dá pra divulgar produto ativo e visível no catálogo (o link da oferta leva pra ele).'
        );

        $product->forceFill(['share_in_offers' => $data['share']])->saveQuietly();

        return response()->json(['share_in_offers' => $product->share_in_offers]);
    }

    /** Texto próprio da oferta do produto (em branco = usa um trecho da descrição). */
    public function updateProductText(Request $request, Product $product)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        abort_unless($product->company_id === $request->user()->company_id, 404);
        $data = $request->validate(['offer_text' => ['nullable', 'string', 'max:700']]);

        $product->forceFill(['offer_text' => trim((string) ($data['offer_text'] ?? '')) ?: null])->saveQuietly();

        return response()->json(['offer_text' => $product->offer_text]);
    }

    /** Como a oferta vai sair no WhatsApp (com o texto ainda não salvo, pra revisar). */
    public function preview(Request $request)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'offer_text' => ['nullable', 'string', 'max:700'],
        ]);
        $company = $request->user()->company;
        $product = $company->products()->findOrFail($data['product_id']);

        return response()->json([
            'message' => $this->publisher->message($company, $product, null, array_key_exists('offer_text', $data) ? (string) $data['offer_text'] : null),
        ]);
    }

    /** Gera um texto de oferta pela IA (n8n). Não salva: o lojista revisa e salva. */
    public function aiText(Request $request, OfferTextAi $ai)
    {
        $this->requirePro($request, 'Grupos de ofertas');
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'instructions' => ['nullable', 'string', 'max:300'],
        ]);
        $company = $request->user()->company;
        $product = $company->products()->findOrFail($data['product_id']);

        return response()->json(['text' => $ai->generate($company, $product, $data['instructions'] ?? null)]);
    }

    /** O catálogo aberto pelo link de uma oferta (?o=CODIGO) avisa o clique. */
    public function publicClick(Request $request, string $code, OfferMetrics $metrics)
    {
        if (! $request->header('X-No-Track')) {
            $metrics->recordClick($code, $request);
        }

        return response()->noContent();
    }

    /** Agenda do envio automático, com o próximo horário e os produtos que vão nele. */
    public function schedule(Request $request, OfferScheduler $scheduler)
    {
        $this->requirePro($request, 'Grupos de ofertas');

        return response()->json($this->schedulePayload($request->user()->company, $scheduler, $this->schedulePurpose($request)));
    }

    /** Qual agenda: a dos produtos da loja (padrão) ou a dos achadinhos (?purpose=affiliate). */
    private function schedulePurpose(Request $request): string
    {
        $purpose = (string) $request->input('purpose', OfferSeries::PURPOSE_STORE);
        abort_unless(in_array($purpose, [OfferSeries::PURPOSE_STORE, OfferSeries::PURPOSE_AFFILIATE], true), 422, 'Agenda inválida.');

        return $purpose;
    }

    public function updateSchedule(Request $request, OfferScheduler $scheduler)
    {
        $this->requirePro($request, 'Grupos de ofertas');

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'days' => ['required', 'array', 'min:1', 'max:7'],
            'days.*' => ['integer', 'between:1,7', 'distinct'],
            'times' => ['required', 'array', 'min:1', 'max:6'],
            'times.*' => ['string', 'date_format:H:i', 'distinct'],
            'products_per_run' => ['required', 'integer', 'min:1', 'max:10'],
            'only_in_stock' => ['required', 'boolean'],
        ], [
            'days.min' => 'Escolha pelo menos um dia.',
            'times.min' => 'Informe pelo menos um horário.',
            'times.max' => 'No máximo 6 horários por dia.',
            'times.*.distinct' => 'Há horários repetidos.',
        ]);

        $company = $request->user()->company;
        $purpose = $this->schedulePurpose($request);
        $schedule = $scheduler->forCompany($company, $purpose);

        $data['days'] = collect($data['days'])->map(fn ($d) => (int) $d)->sort()->values()->all();
        $data['times'] = collect($data['times'])->sort()->values()->all();
        $schedule->fill($data);

        // Salvar a agenda nunca dispara um horário que acabou de passar (só os próximos)
        $schedule->last_slot = $scheduler->dueSlot($schedule, now($company->timezone ?: 'America/Sao_Paulo')) ?? $schedule->last_slot;

        $schedule->save();

        return response()->json($this->schedulePayload($company, $scheduler, $purpose));
    }

    private function schedulePayload(Company $company, OfferScheduler $scheduler, string $purpose = OfferSeries::PURPOSE_STORE): array
    {
        $schedule = $scheduler->forCompany($company, $purpose);
        $affiliate = $purpose === OfferSeries::PURPOSE_AFFILIATE;
        // Achadinhos na rodada viram o mesmo formato da lista de produtos (id, name, last_sent_at)
        $eligible = $affiliate
            ? $scheduler->eligibleAffiliates($company)->map(fn ($o) => (object) ['id' => $o->id, 'name' => $o->title, 'offers_last_sent_at' => $o->last_sent_at])
            : $scheduler->eligibleProducts($company, $schedule);
        $next = $scheduler->nextRun($schedule, now($company->timezone ?: 'America/Sao_Paulo'));

        return [
            'enabled' => $schedule->enabled,
            'days' => $schedule->days,
            'times' => $schedule->times,
            'products_per_run' => $schedule->products_per_run,
            'only_in_stock' => $schedule->only_in_stock,
            'next_run_at' => $next?->toIso8601String(),
            'eligible_count' => $eligible->count(),
            // Quem vai no próximo envio (rodízio: nunca divulgados primeiro, depois os mais antigos)
            'next_products' => $eligible->take($schedule->products_per_run)->map(fn (object $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'last_sent_at' => $p->offers_last_sent_at?->toIso8601String(),
            ])->values(),
        ];
    }

    /** Link fixo público (/ofertas/{slug}): leva ao grupo com vaga, ou ao canal. */
    public function publicShow(Request $request, string $slug)
    {
        $series = OfferSeries::where('slug', $slug)->where('active', true)
            ->whereHas('company', fn ($q) => $q->active()->where('plan', Company::PLAN_PRO))
            ->with('company')
            ->first();

        // Aberto num domínio de loja: a série tem de ser dessa loja (um domínio não abre ofertas de outra)
        $host = strtolower((string) $request->query('host'));
        if ($series && $host !== '') {
            $series = in_array($host, [$series->company->offers_domain, $series->company->custom_domain], true) ? $series : null;
        }
        abort_unless($series, 404, 'Este link de ofertas não está mais disponível.');

        return response()->json([
            'name' => $series->name,
            'store' => $series->company->name,
            'logo_url' => $series->company->logo_url,
            'kind' => $series->kind,
            'url' => $series->isChannel() ? $series->channel_invite : $series->currentGroup()?->invite_url,
        ]);
    }

    private function seriesPayload(OfferSeries $series): array
    {
        return [
            'id' => $series->id,
            'platform' => $series->platform ?? OfferSeries::PLATFORM_WHATSAPP,
            // Telegram: grupo, supergrupo ou canal (pra tela dizer o que é)
            'telegram_type' => $series->isTelegram()
                ? \App\Models\TelegramChat::where('company_id', $series->company_id)->where('chat_id', (int) $series->channel_jid)->value('type')
                : null,
            'kind' => $series->kind,
            'purpose' => $series->purpose,
            'affiliate_disclosure' => $series->affiliate_disclosure,
            'name' => $series->name,
            'description' => $series->description,
            'image_url' => $series->image_path ? Storage::disk('public')->url($series->image_path) : null,
            'image_all_groups' => $series->image_all_groups,
            'capacity' => $series->capacity,
            'backup_admin_phone' => $series->backup_admin_phone,
            'active' => $series->active,
            'slug' => $series->slug,
            // Domínio das ofertas → do catálogo → do app (ver Company::offersOrigin)
            'public_url' => $series->company->offersOrigin().'/ofertas/'.$series->slug,
            'channel_invite' => $series->channel_invite,
            // Cupom do grupo e quanto vendeu com ele (pedidos não cancelados/recusados)
            'coupon' => $series->coupon ? [
                'id' => $series->coupon->id,
                'code' => $series->coupon->code,
                'label' => $series->coupon->label(),
                'unavailable' => app(Coupons::class)->unavailableReason($series->coupon, null, customerKnown: false),
                'orders' => $series->coupon->usedQuotes()->count(),
                'revenue' => round((float) $series->coupon->usedQuotes()->sum('final_price'), 2),
            ] : null,
            'groups' => $series->groups->map(fn (OfferGroup $g) => [
                'id' => $g->id,
                'number' => $g->number,
                'name' => $series->groupName($g->number),
                'invite_url' => $g->invite_url,
                'participants_count' => $g->participants_count,
                'full' => $g->full_at !== null,
                'backup_admin_added' => $g->backup_admin_added,
                'has_picture' => $g->has_picture,
                'checked_at' => $g->participants_checked_at?->toIso8601String(),
            ])->values(),
        ];
    }

    private function authorizeSeries(Request $request, OfferSeries $series): void
    {
        abort_unless($series->company_id === $request->user()->company_id, 404);
    }
}
