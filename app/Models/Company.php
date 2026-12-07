<?php

namespace App\Models;

use App\Models\Concerns\BustsCatalogCache;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Laravel\Cashier\Billable;

class Company extends Model
{
    use Billable;
    use BustsCatalogCache;

    /** Catálogo público da própria loja (cache limpo ao gravar). */
    public function catalogCompanyId(): ?int
    {
        return $this->id;
    }

    protected static function booted(): void
    {
        // Domínio próprio é do plano Pro. Ao sair dele (assinatura suspensa, cancelada, fim do teste), os domínios
        // ficam guardados e parados (hasActive...() e PublicCatalogController::byDomain exigem o Pro): voltando ao
        // Pro, voltam a valer sozinhos. Fora do Pro por mais de 30 dias, domains:release-suspended os libera.
        static::updated(function (Company $company) {
            if (! $company->wasChanged('plan')) {
                return;
            }
            $hasDomain = collect(self::DOMAIN_COLUMNS)->contains(fn ($column) => (bool) $company->{$column});
            $suspend = $company->plan !== self::PLAN_PRO && $hasDomain;
            // Já parados (troca entre planos sem Pro) mantém a data de quando saiu do Pro
            if ($suspend === ($company->domains_suspended_at !== null)) {
                return;
            }
            $company->forceFill(['domains_suspended_at' => $suspend ? now() : null])->saveQuietly();
        });
    }

    /** Nicho da empresa: muda o vocabulário das telas e as categorias padrão. */
    public const SEGMENT_3D = '3d_printing';
    public const SEGMENTS = [self::SEGMENT_3D, 'crafts', 'stationery', 'bakery', 'other'];

    /** Layouts do catálogo público (o front tem um componente para cada). Padrão: vitrine, o visual de sempre. */
    public const CATALOG_LAYOUT_DEFAULT = 'vitrine';

    /**
     * vitrine: grade de cards (o de sempre) · cardapio: lista em seções, como um cardápio impresso ·
     * atelie: mural de fotos grandes com etiqueta de preço · oficina: catálogo de peças técnicas com ficha ·
     * galeria: loja de museu (pedestal + etiqueta) · mostruario: cartela de cores com filtro por cor ·
     * estudio: sala escura com as fotos em caixas de luz
     */
    public const CATALOG_LAYOUTS = [self::CATALOG_LAYOUT_DEFAULT, 'cardapio', 'atelie', 'oficina', 'galeria', 'mostruario', 'estudio'];

    /** Tamanho da logo no cabeçalho do catálogo e do nome grande da página (hidden só vale para o nome). */
    public const CATALOG_LOGO_SIZES = ['small', 'medium', 'large', 'xlarge'];
    public const CATALOG_TITLE_SIZES = ['hidden', 'small', 'medium', 'large'];

    public const PLAN_FREE = 'free';
    public const PLAN_ESSENTIAL = 'essential';
    public const PLAN_PRO = 'pro';

    /** Limites do plano Grátis (Essencial e Pro são ilimitados) — ver EnforcesPlanLimits. */
    public const FREE_LIMITS = [
        'printers' => 1,
        'products' => 5,
        'customers' => 10,
        'quotes_per_month' => 10,
    ];

    protected $fillable = [
        'name', 'slug', 'plan', 'segment', 'email', 'phone', 'currency', 'timezone',
        'receipt_tax_id', 'receipt_address', 'receipt_city', 'receipt_signature_path', 'receipt_signature_enabled',
        'receipt_signer_type', 'receipt_signer_name', 'receipt_signer_role', 'receipt_signer_tax_id',
        'slip_paper_width', 'slip_footer', 'slip_show_qr', 'slip_auto_print', 'slip_auto_send',
        'catalog_token', 'catalog_enabled', 'catalog_whatsapp', 'catalog_disclaimer', 'logo_path',
        'catalog_instagram_url', 'catalog_facebook_url', 'catalog_youtube_url',
        'catalog_tiktok_url', 'catalog_linkedin_url',
        'catalog_about', 'catalog_address', 'catalog_hours', 'catalog_email',
        'catalog_accent_color', 'catalog_layout', 'catalog_show_logo', 'catalog_logo_size', 'catalog_show_name', 'catalog_title_size', 'catalog_secondary_color', 'catalog_background_color', 'catalog_text_color', 'catalog_header_color', 'custom_domain', 'custom_domain_verified_at',
        'partner_domain', 'partner_domain_verified_at', 'offers_domain', 'offers_domain_verified_at',
        'whatsapp_session_name', 'whatsapp_bot_enabled', 'whatsapp_webhook_url', 'whatsapp_webhook_events',
        'whatsapp_chat_filters', 'whatsapp_status_notifications', 'whatsapp_bot_prompt', 'whatsapp_payment_link', 'whatsapp_pix_key', 'whatsapp_bot_payment',
        'art_approval_terms', 'art_brief_questions',
    ];

    protected $casts = [
        'receipt_signature_enabled' => 'boolean',
        'slip_show_qr' => 'boolean',
        'slip_auto_print' => 'boolean',
        'slip_auto_send' => 'boolean',
        'art_brief_questions' => 'array',
        // Chave do bot do Telegram da loja (Integrações → Telegram): guardada criptografada
        'telegram_bot_token' => 'encrypted',
        'telegram_alerts_linked_at' => 'datetime',
        'telegram_bot_attendance' => 'boolean',
        'catalog_enabled' => 'boolean',
        'catalog_show_logo' => 'boolean',
        'catalog_show_name' => 'boolean',
        'whatsapp_bot_enabled' => 'boolean',
        'whatsapp_webhook_events' => 'array',
        'whatsapp_chat_filters' => 'array',
        'whatsapp_status_notifications' => 'array',
        'custom_domain_verified_at' => 'datetime',
        'partner_domain_verified_at' => 'datetime',
        'offers_domain_verified_at' => 'datetime',
        'domains_suspended_at' => 'datetime',
        'deletion_scheduled_for' => 'datetime',
        'blocked_at' => 'datetime',
        'comp_until' => 'date:Y-m-d',
        'admin_discount' => 'array',
        'pro_trial_started_at' => 'datetime',
        'pro_trial_ends_at' => 'datetime',
        'pro_trial_ended_at' => 'datetime',
        'pro_trial_notices' => 'array',
        'payment_failed_at' => 'datetime',
        'payment_failed_attempts' => 'integer',
        'signup_attribution' => 'array',
        'deletion_paused_subscription' => 'boolean',
        'deletion_by_admin' => 'boolean',
        'referral_rewarded_at' => 'datetime',
        'referral_reward' => 'array',
    ];

    protected $appends = ['logo_url'];

    /**
     * Fora do JSON que vai pro navegador (/me, login...): anotações internas da plataforma e dados técnicos
     * (webhook, token antigo do catálogo, Stripe). As telas que precisam deles têm rota própria.
     */
    protected $hidden = [
        'art_brief_questions', 'referral_reward', 'referred_by_company_id', 'referral_rewarded_at',
        'admin_notes', 'comp_note', 'admin_discount', 'pro_trial_notices', 'signup_attribution',
        'whatsapp_webhook_url', 'whatsapp_webhook_events', 'catalog_token',
        'telegram_bot_token', 'telegram_updates_offset', 'telegram_alerts_chat_id', 'telegram_webhook_secret',
        'stripe_id', 'pm_type', 'pm_last_four', 'trial_ends_at', 'deletion_paused_subscription',
    ];

    /** Quantas pessoas (contando o dono) o plano comporta. */
    public const USER_LIMITS = [
        self::PLAN_FREE => 1,
        self::PLAN_ESSENTIAL => 2,
        self::PLAN_PRO => 5,
    ];

    public function userLimit(): int
    {
        return self::USER_LIMITS[$this->plan] ?? 1;
    }

    /** Exclusão da conta pedida e ainda no prazo de desistência: painel, catálogo e bot ficam fora do ar. */
    public function isPendingDeletion(): bool
    {
        return $this->deletion_scheduled_for !== null;
    }

    /**
     * Só lojas ativas — catálogo, área do parceiro, QR, "Meus pedidos" e envios automáticos somem durante o
     * prazo de exclusão e enquanto a loja estiver bloqueada pela plataforma.
     */
    public function scopeActive($query)
    {
        return $query->whereNull('deletion_scheduled_for')->whereNull('blocked_at');
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    /** Plano de cortesia valendo hoje (sem data = sem prazo). */
    public function activeCompPlan(): ?string
    {
        if (! $this->comp_plan || ($this->comp_until && $this->comp_until->lt(now()->startOfDay()))) {
            return null;
        }

        return $this->comp_plan;
    }

    /**
     * Plano que a loja deve ter: o da assinatura Stripe ou o de cortesia, o maior dos dois. Usado pelo
     * webhook da Stripe e pelo plan:sync — assim a sincronização nunca desfaz uma cortesia.
     */
    public function planFromBilling(): string
    {
        $rank = [self::PLAN_FREE => 0, self::PLAN_ESSENTIAL => 1, self::PLAN_PRO => 2];
        $plan = self::planForSubscription($this->subscription('default'), allowPastDue: ! $this->paymentRetriesExhausted());
        $comp = $this->activeCompPlan();
        if ($comp && $rank[$comp] > $rank[$plan]) {
            $plan = $comp;
        }

        // Teste grátis do Pro valendo: Pro até o fim, mesmo que já tenha assinado o Essencial no meio
        return $this->onProTrial() ? self::PLAN_PRO : $plan;
    }

    /** Tentativas de cobrança recusadas antes de suspender (como fazem os SaaS: tenta de novo, depois suspende). */
    public const PAYMENT_MAX_ATTEMPTS = 3;

    /** Limite de segurança: recusada há mais que isso, suspende mesmo sem saber das tentativas. */
    public const PAYMENT_GRACE_DAYS = 21;

    /** As tentativas de cobrar a assinatura acabaram (3 recusas ou 21 dias desde a primeira): hora de suspender. */
    public function paymentRetriesExhausted(): bool
    {
        return $this->payment_failed_attempts >= self::PAYMENT_MAX_ATTEMPTS
            || ($this->payment_failed_at !== null && $this->payment_failed_at->lt(now()->subDays(self::PAYMENT_GRACE_DAYS)));
    }

    /** Cobrança recusada (attempt_count da fatura na Stripe): conta a tentativa e reavalia o plano. */
    public function recordPaymentFailure(int $attempts): void
    {
        $this->forceFill([
            'payment_failed_at' => $this->payment_failed_at ?? now(),
            'payment_failed_attempts' => min(255, max((int) $this->payment_failed_attempts, $attempts, 1)),
        ])->save();
        $this->update(['plan' => $this->planFromBilling()]);
    }

    /** Fatura paga (ou assinatura de volta a ativa): zera as recusas e reavalia o plano. */
    public function clearPaymentFailure(): void
    {
        if ($this->payment_failed_at !== null || $this->payment_failed_attempts > 0) {
            $this->forceFill(['payment_failed_at' => null, 'payment_failed_attempts' => 0])->save();
        }
        $this->update(['plan' => $this->planFromBilling()]);
    }

    /** Teste grátis do Pro (sem cartão) valendo agora. */
    public function onProTrial(): bool
    {
        return $this->pro_trial_ends_at !== null && $this->pro_trial_ends_at->isFuture();
    }

    /** Já usou o teste (um por loja). */
    public function hadProTrial(): bool
    {
        return $this->pro_trial_started_at !== null;
    }

    /** Dias que faltam do teste, arredondando pra cima (termina hoje à noite = 1). */
    public function proTrialDaysLeft(): int
    {
        return $this->onProTrial() ? (int) ceil(now()->diffInSeconds($this->pro_trial_ends_at) / 86400) : 0;
    }

    /** Começa o teste grátis do Pro (uma vez por loja) e já passa a loja pro Pro. */
    public function startProTrial(int $days, string $source): bool
    {
        if ($days < 1 || $this->hadProTrial()) {
            return false;
        }

        $this->forceFill([
            'pro_trial_started_at' => now(),
            // 14 dias contando hoje, até 23:59 de Brasília do último (sem acabar no meio da tarde; a faixa começa em "faltam 14")
            'pro_trial_ends_at' => now('America/Sao_Paulo')->addDays($days - 1)->endOfDay()->utc(),
            'pro_trial_ended_at' => null,
            'pro_trial_source' => $source,
        ])->save();
        $this->update(['plan' => $this->planFromBilling()]);

        return true;
    }

    protected function logoUrl(): Attribute
    {
        return Attribute::get(
            fn () => $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null
        );
    }

    public function isPro(): bool
    {
        return $this->plan === self::PLAN_PRO;
    }

    /** Domínio próprio do catálogo em uso: Pro, com o DNS já apontando certo. */
    public function hasActiveCustomDomain(): bool
    {
        return $this->isPro() && $this->custom_domain && $this->custom_domain_verified_at !== null;
    }

    /** Raiz dos links públicos da loja (catálogo, avaliação): o domínio próprio quando ativo, senão o do app. */
    public function publicOrigin(): string
    {
        return $this->hasActiveCustomDomain()
            ? 'https://'.$this->custom_domain
            : rtrim((string) config('services.frontend_url'), '/');
    }

    /** Endereço do catálogo: na raiz do domínio próprio, ou em /catalog/{slug} no app. */
    public function catalogUrl(): string
    {
        return $this->hasActiveCustomDomain()
            ? $this->publicOrigin()
            : $this->publicOrigin().'/catalog/'.$this->slug;
    }

    /** Domínio próprio da área do parceiro em uso (parceiro.empresa.com.br): Pro, com o DNS já apontando certo. */
    public function hasActivePartnerDomain(): bool
    {
        return $this->isPro() && $this->partner_domain && $this->partner_domain_verified_at !== null;
    }

    /**
     * Área do parceiro (lojas com expositor): no domínio próprio dela quando ativo; senão em /parceiro do
     * domínio do catálogo; senão no app.
     */
    public function partnerPortalUrl(): string
    {
        if ($this->hasActivePartnerDomain()) {
            return 'https://'.$this->partner_domain;
        }

        return $this->hasActiveCustomDomain()
            ? $this->publicOrigin().'/parceiro'
            : $this->publicOrigin().'/parceiro/'.$this->slug;
    }

    /** Domínios próprios da loja (cada um com a coluna "{coluna}_verified_at"). Um endereço serve a uma coisa só. */
    public const DOMAIN_COLUMNS = ['custom_domain', 'partner_domain', 'offers_domain'];

    public function hasActiveOffersDomain(): bool
    {
        return $this->isPro() && $this->offers_domain && $this->offers_domain_verified_at !== null;
    }

    /**
     * Onde ficam os links fixos das ofertas (/ofertas/{slug}): no domínio próprio das ofertas quando ativo;
     * senão no domínio do catálogo; senão no app.
     */
    public function offersOrigin(): string
    {
        return $this->hasActiveOffersDomain() ? 'https://'.$this->offers_domain : $this->publicOrigin();
    }

    /** Essencial ou Pro — os dois planos pagos, usado pelos recursos que não são exclusivos do topo. */
    public function hasEssential(): bool
    {
        return in_array($this->plan, [self::PLAN_ESSENTIAL, self::PLAN_PRO], true);
    }

    /** Catálogo público só fica de fato acessível se estiver ligado E a empresa ainda for Essencial/Pro. */
    public function hasCatalogActive(): bool
    {
        return $this->catalog_enabled && $this->catalog_token && $this->hasEssential();
    }

    /**
     * Pedido fechado pelo bot: o cliente paga em "Meus pedidos" (e não pelo Pix e link mandados na conversa).
     * Só vale com o catálogo no ar — sem ele não há "Meus pedidos", e o bot volta a cobrar pelo WhatsApp.
     */
    public function botPaysInPortal(): bool
    {
        return $this->whatsapp_bot_payment === 'portal' && $this->hasCatalogActive();
    }

    /** Endereço de "Meus pedidos" do catálogo (o cliente entra com o número de WhatsApp). */
    public function ordersPortalUrl(): string
    {
        return rtrim($this->catalogUrl(), '/').'/meus-pedidos';
    }

    /**
     * Qual plano corresponde à assinatura Stripe local — usada pelo webhook e pelo
     * comando plan:sync, pra nunca rebaixar quem tem assinatura ativa num preço que
     * a gente não reconhece (ex: criado direto no painel da Stripe).
     */
    /**
     * Plano de uma assinatura. $allowPastDue: cobrança recusada com a Stripe ainda tentando de novo (past_due)
     * mantém o plano — quem decide até quando é paymentRetriesExhausted().
     */
    public static function planForSubscription(?\Laravel\Cashier\Subscription $subscription, bool $allowPastDue = false): string
    {
        $retrying = $allowPastDue && $subscription?->stripe_status === \Stripe\Subscription::STATUS_PAST_DUE;
        if (! $subscription || (! $subscription->valid() && ! $retrying)) {
            return self::PLAN_FREE;
        }

        return match ($subscription->stripe_price) {
            config('services.stripe.price_pro') => self::PLAN_PRO,
            config('services.stripe.price_essential') => self::PLAN_ESSENTIAL,
            default => self::PLAN_PRO,
        };
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** Loja que indicou esta (programa de indicação, ver App\Services\Referrals). */
    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referred_by_company_id');
    }

    /** Lojas que esta indicou. */
    public function referrals(): HasMany
    {
        return $this->hasMany(self::class, 'referred_by_company_id');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }

    public function printers(): HasMany
    {
        return $this->hasMany(Printer::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }

    public function quoteRequests(): HasMany
    {
        return $this->hasMany(QuoteRequest::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function setting(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Setting::class);
    }

    public function banners(): HasMany
    {
        return $this->hasMany(CatalogBanner::class)->orderBy('position');
    }

    public function productCollections(): HasMany
    {
        return $this->hasMany(ProductCollection::class);
    }

    public function productReviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }

    public function salesChannels(): HasMany
    {
        return $this->hasMany(SalesChannel::class);
    }

    public function displays(): HasMany
    {
        return $this->hasMany(Display::class);
    }

    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class);
    }
    /** Despesas e receitas lançadas no fluxo de caixa. */
    public function salesGoals(): HasMany
    {
        return $this->hasMany(SalesGoal::class);
    }

    public function cashEntries(): HasMany
    {
        return $this->hasMany(CashEntry::class);
    }

    public function materialCategories(): HasMany
    {
        return $this->hasMany(MaterialCategory::class);
    }
}
