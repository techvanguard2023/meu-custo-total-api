<?php

namespace App\Models;

use App\Models\Concerns\BustsCatalogCache;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Product extends Model
{
    use BustsCatalogCache;

    /** Catálogo público que mostra este registro (cache limpo ao gravar). */
    public function catalogCompanyId(): ?int
    {
        return $this->company_id;
    }

    /**
     * Slug único por empresa (não globalmente) — duas lojas podem ter cada uma o seu "vaso-azul". Gerado uma vez,
     * no cadastro, e nunca regerado (senão os links já compartilhados quebrariam). Produto e categoria dividem o
     * mesmo espaço de nomes na URL do catálogo, então nenhum pode repetir o slug do outro dentro da empresa.
     */
    public static function uniqueSlug(string $name, int $companyId, ?callable $taken = null): string
    {
        // $taken: quem grava em lote (importação) confere numa lista em memória em vez de consultar o banco a cada slug
        $taken ??= fn (string $slug) => self::slugTaken($slug, $companyId);
        $base = Str::slug($name) ?: 'produto';
        $slug = $base;

        for ($suffix = 2; $taken($slug); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }

    private static function slugTaken(string $slug, int $companyId): bool
    {
        return self::where('company_id', $companyId)->where('slug', $slug)->exists()
            || ProductCategory::visibleTo($companyId)->where('slug', $slug)->exists();
    }

    protected $fillable = [
        'company_id', 'name', 'slug', 'sku', 'description', 'category_id', 'image_path', 'model_3d_url',
        'marketplace_mercado_livre_url', 'marketplace_shopee_url', 'marketplace_amazon_url',
        'cost', 'auto_cost', 'auto_price', 'print_time_minutes', 'postprocess_minutes', 'printer_id', 'sale_price', 'stock_quantity', 'min_stock', 'made_to_order', 'featured', 'discount_percent', 'price_tiers', 'active', 'show_in_catalog',
        'lead_time_days', 'lead_time_days_type',
        'sale_unit', 'pack_size', 'pack_label', 'min_quantity',
        'ship_weight_g', 'ship_length_cm', 'ship_width_cm', 'ship_height_cm', 'art_brief_enabled', 'art_brief_template_id',
    ];

    protected $casts = [
        'active' => 'boolean',
        'show_in_catalog' => 'boolean',
        'min_stock' => 'integer',
        'low_stock_notified_at' => 'datetime',
        'share_in_offers' => 'boolean',
        'offers_last_sent_at' => 'datetime',
        'made_to_order' => 'boolean',
        'featured' => 'boolean',
        'auto_cost' => 'boolean',
        'auto_price' => 'boolean',
        'print_time_minutes' => 'integer',
        'postprocess_minutes' => 'integer',
        'cost' => 'decimal:2',
        'sale_price' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'price_tiers' => 'array',
        'stock_quantity' => 'integer',
        'lead_time_days' => 'integer',
        'pack_size' => 'integer',
        'min_quantity' => 'integer',
        'ship_weight_g' => 'integer',
        'art_brief_enabled' => 'boolean',
        'art_brief_template_id' => 'integer',
        'ship_length_cm' => 'integer',
        'ship_width_cm' => 'integer',
        'ship_height_cm' => 'integer',
    ];

    protected $appends = ['image_url', 'has_variations', 'total_stock', 'lead_time_label', 'sale_unit_label'];

    /**
     * Relações que acompanham o produto quando ele vai pra tela (fotos, categoria e variações; os campos
     * image_url, has_variations e total_stock dependem delas). Não ficam em $with de propósito: buscas
     * internas (baixa de estoque, cálculo de custo, travas) não precisam delas — quem devolve produto
     * pro frontend carrega explicitamente, com withDisplay() ou displayRelations('caminho').
     */
    public const DISPLAY_RELATIONS = ['images', 'category', 'variations', 'optionGroups.options'];

    /** Grades de opções (acabamento, embalagem...) com as opções de cada uma, na ordem do cadastro. */
    public function optionGroups(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductOptionGroup::class)->orderBy('position')->orderBy('id');
    }

    /** Ex.: displayRelations('items.product') → ['items.product.images', 'items.product.category', ...] */
    public static function displayRelations(string $path): array
    {
        return array_map(fn ($relation) => "{$path}.{$relation}", self::DISPLAY_RELATIONS);
    }

    public function scopeWithDisplay($query)
    {
        return $query->with(self::DISPLAY_RELATIONS);
    }

    /**
     * Produto só citado numa lista (avaliações, movimentos de insumo — carregado como product:id,name):
     * sem os campos calculados, que buscariam fotos e variações de cada um só pra mostrar o nome.
     */
    public function asReference(): static
    {
        return $this->setAppends([]);
    }

    /** Produto com variações controla estoque e preço pelas variações, não por si. */
    protected function hasVariations(): Attribute
    {
        return Attribute::get(fn () => $this->variations->isNotEmpty());
    }

    public const UNIT = 'unit';

    public const PACK = 'pack';

    public const SALE_UNITS = [self::UNIT, self::PACK];

    /** Vendido por pacote (com um tamanho de pacote informado). */
    public function isPack(): bool
    {
        return $this->sale_unit === self::PACK && (int) $this->pack_size > 1;
    }

    /** Pedido mínimo, na unidade de venda do produto (1 = sem mínimo). */
    public function minimumQuantity(): int
    {
        return max(1, (int) $this->min_quantity);
    }

    /** "pacote com 10" — só pra produto vendido por pacote; o nome do pacote é o que o lojista escolheu. */
    protected function saleUnitLabel(): Attribute
    {
        return Attribute::get(fn () => $this->isPack() ? ($this->pack_label ?: 'pacote').' com '.(int) $this->pack_size : null);
    }

    /** Como a quantidade é contada nas faixas de preço: "un", ou o nome do pacote no plural ("caixas"). */
    public function quantityUnitName(): string
    {
        return $this->isPack() ? self::pluralize(mb_strtolower($this->pack_label ?: 'pacote')) : 'un';
    }

    /** "5 pacotes" / "1 unidade" — a quantidade falada na unidade de venda do produto. */
    public function quantityText(int $quantity): string
    {
        if ($this->isPack()) {
            $label = mb_strtolower($this->pack_label ?: 'pacote');

            return $quantity.' '.($quantity === 1 ? $label : self::pluralize($label));
        }

        return $quantity.' '.($quantity === 1 ? 'unidade' : 'unidades');
    }

    private static function pluralize(string $word): string
    {
        return match (true) {
            str_ends_with($word, 'ão') => mb_substr($word, 0, -2).'ões',
            str_ends_with($word, 'm') => mb_substr($word, 0, -1).'ns',
            str_ends_with($word, 'l') => mb_substr($word, 0, -1).'is',
            (bool) preg_match('/[rzs]$/u', $word) => $word.'es',
            default => $word.'s',
        };
    }

    /**
     * Prazo de produção pronto pra exibir (ex: "5 dias úteis") — só quando o
     * produto é sob encomenda e o lojista preencheu o prazo. Usado no catálogo
     * público e pelo bot de WhatsApp pra responder sobre prazo.
     */
    protected function leadTimeLabel(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->made_to_order || ! $this->lead_time_days) {
                return null;
            }

            $unit = $this->lead_time_days_type === 'business' ? 'dia útil' : 'dia corrido';
            $unitPlural = $this->lead_time_days_type === 'business' ? 'dias úteis' : 'dias corridos';

            return $this->lead_time_days.' '.($this->lead_time_days === 1 ? $unit : $unitPlural);
        });
    }

    /**
     * Estoque disponível para venda: soma das variações ativas quando houver
     * variações, senão o estoque do próprio produto.
     */
    protected function totalStock(): Attribute
    {
        return Attribute::get(function () {
            if ($this->variations->isEmpty()) {
                return (int) $this->stock_quantity;
            }

            return (int) $this->variations->where('active', true)->sum('stock_quantity');
        });
    }

    protected function imageUrl(): Attribute
    {
        return Attribute::get(function () {
            $cover = $this->images->first();
            if ($cover) {
                return $cover->image_url;
            }

            return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function quoteItems(): HasMany
    {
        return $this->hasMany(QuoteItem::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('position');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class);
    }

    public function variations(): HasMany
    {
        return $this->hasMany(ProductVariation::class)->orderBy('position')->orderBy('id');
    }

    /** Ficha técnica — linhas comuns (sem variação) e as específicas de cada variação. */
    public function recipeLines(): HasMany
    {
        return $this->hasMany(ProductMaterial::class)->orderBy('id');
    }

    /**
     * Unidades deste produto que estão agora em expositores ativos — o preço delas está na etiqueta
     * do expositor, então mudar o preço aqui pede atenção (a tela de produtos avisa).
     */
    public function activeDisplayLines(): HasMany
    {
        return $this->hasMany(DisplayStockLine::class)
            ->where('quantity_current', '>', 0)
            ->whereHas('display', fn ($q) => $q->where('status', '!=', Display::STATUS_ENDED));
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }

    /**
     * Coleções de campanha (Natal, Réveillon...) em que o produto aparece — não faz
     * parte do $with padrão de propósito: o catálogo público expõe coleção por
     * product_ids no nível raiz, não precisa dela pendurada em cada produto.
     */
    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(ProductCollection::class, 'product_collection_product');
    }
}
