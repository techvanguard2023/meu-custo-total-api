<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CatalogVisit;
use App\Services\CatalogCache;
use App\Models\Company;
use App\Models\OfferSeries;
use App\Models\Product;
use App\Models\ProductOption;
use App\Services\CustomerPortal;
use App\Models\Quote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo público de produtos — sem autenticação. Nunca expõe custo,
 * margem ou qualquer outro dado sensível da empresa; só o necessário
 * para o cliente final ver o que está disponível.
 */
class PublicCatalogController extends Controller
{
    /**
     * Qual loja é dona deste domínio? O frontend, ao abrir num domínio que não é o do app, pergunta aqui
     * pra saber qual catálogo mostrar. Chegar até aqui já prova que o DNS aponta certo, então a primeira
     * consulta também marca o domínio como ativo.
     */
    public function byDomain(string $host)
    {
        $host = strtolower($host);

        // Domínio da área do parceiro (parceiro.empresa.com.br): independe do catálogo estar ligado
        $partner = Company::active()->where('partner_domain', $host)->first();
        if ($partner) {
            abort_unless(CustomerPortal::isAvailable($partner), 404, 'Domínio não encontrado.');
            if ($partner->partner_domain_verified_at === null) {
                $partner->forceFill(['partner_domain_verified_at' => now()])->save();
            }

            return response()->json(['slug' => $partner->slug, 'kind' => 'partner']);
        }

        // Domínio dos links de ofertas (grupo.empresa.com.br): a raiz leva à série de ofertas mais recente
        $offers = Company::active()->where('offers_domain', $host)->first();
        if ($offers) {
            abort_unless($offers->isPro(), 404, 'Domínio não encontrado.');
            if ($offers->offers_domain_verified_at === null) {
                $offers->forceFill(['offers_domain_verified_at' => now()])->save();
            }

            return response()->json([
                'slug' => $offers->slug,
                'kind' => 'offers',
                'offer' => OfferSeries::where('company_id', $offers->id)->where('active', true)->latest('id')->value('slug'),
            ]);
        }

        $company = Company::active()->where('custom_domain', $host)->first();

        abort_unless($company && $company->isPro() && $company->hasCatalogActive(), 404, 'Domínio não encontrado.');

        if ($company->custom_domain_verified_at === null) {
            $company->forceFill(['custom_domain_verified_at' => now()])->save();
        }

        return response()->json(['slug' => $company->slug, 'kind' => 'catalog']);
    }

    public function show(Request $request, string $token)
    {
        // Aceita o slug da empresa (link novo, legível — ex: minha-empresa-a1b2c3), o token
        // aleatório antigo (mantido pra não quebrar links já compartilhados) e também o nome
        // da sessão do WhatsApp: o bot do n8n usa esse valor pra montar a URL do catálogo, e
        // ele é gravado uma única vez na conexão — se a loja troca o slug depois, a sessão
        // continua com o nome antigo e esse fallback evita 404 nesse fluxo.
        $company = Company::active()->where(
            fn ($q) => $q->where('slug', $token)->orWhere('catalog_token', $token)->orWhere('whatsapp_session_name', $token)
        )->first();

        // 404 tanto pra identificador inexistente quanto pra catálogo desligado/empresa
        // não-Pro — não dá pra distinguir os casos de fora.
        abort_unless($company && $company->hasCatalogActive(), 404, 'Catálogo não encontrado.');

        // A visita conta sempre; o resto é igual pra todo visitante e vem do cache (CatalogCache)
        CatalogVisit::record($company, $request);

        return response()->json(CatalogCache::remember($company->id, fn () => $this->payload($company)));
    }

    /** Tudo que o catálogo público mostra (sem nada do visitante) — guardado por CatalogCache. */
    private function payload(Company $company): array
    {
        // Preço automático: custo + margem, com imposto e rateio "% do faturamento" por dentro (Setting::autoPrice)
        $setting = $company->setting;
        $auto = fn ($cost) => $setting ? $setting->autoPrice((float) $cost) : round((float) $cost, 2);
        // Preço por quantidade e desconto por valor do pedido são do plano Pro
        $volumePricing = $company->isPro();

        // "Mais vendidos": posição (1 a 10) de cada produto pelas unidades vendidas nos últimos 180 dias.
        // Só a posição sai no catálogo público — a quantidade vendida é informação da loja, não do cliente.
        $bestSellerRank = DB::table('quote_items')
            ->join('quotes', 'quotes.id', '=', 'quote_items.quote_id')
            ->where('quotes.company_id', $company->id)
            ->where('quotes.status', Quote::STATUS_APPROVED)
            ->whereNull('quotes.cancelled_at')
            ->where('quote_items.type', 'product')
            ->whereNotNull('quote_items.product_id')
            ->whereRaw('COALESCE(quotes.approved_at, quotes.created_at) >= ?', [now()->subDays(180)])
            ->groupBy('quote_items.product_id')
            ->havingRaw('SUM(quote_items.quantity) > 0')
            ->orderByRaw('SUM(quote_items.quantity) DESC')
            ->limit(10)
            ->pluck('quote_items.product_id')
            ->values()
            ->flip()
            ->map(fn ($index) => $index + 1);

        // Depoimentos sobre a loja como um todo — de vendas sob encomenda, sem
        // produto de catálogo vinculado, então não cabem no card de um produto.
        $storeReviews = $company->productReviews()->whereNull('product_id');
        $storeRatingAvg = (clone $storeReviews)->avg('rating');
        $storeRatingCount = (clone $storeReviews)->count();
        $testimonials = (clone $storeReviews)
            ->withApprovedComment()
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn ($review) => [
                'rating' => $review->rating,
                'comment' => $review->comment,
                'reviewer_name' => $review->reviewer_first_name,
                'created_at' => $review->created_at?->toIso8601String(),
            ])
            ->values();

        // No domínio próprio (Pro) o catálogo fica na raiz; senão em /catalog/{slug}
        $catalogUrl = $company->catalogUrl();

        $products = $company->products()
            ->where('active', true)
            ->where('show_in_catalog', true)
            ->orderBy('name')
            ->with(['images', 'variations', 'category.parent', 'optionGroups.options'])
            // Uma consulta só pra média/contagem e outra pros comentários
            // aprovados — sem isso seria uma query por produto no map abaixo.
            ->withAvg('reviews as rating_avg', 'rating')
            ->withCount('reviews as rating_count')
            ->with(['reviews' => fn ($q) => $q->withApprovedComment()->latest()->limit(20)])
            ->get()
            ->map(function ($product) use ($auto, $catalogUrl, $volumePricing, $bestSellerRank) {
                $cost = (float) $product->cost;
                $regularPrice = $product->sale_price !== null
                    ? (float) $product->sale_price
                    : $auto($cost);

                $discountPercent = $product->discount_percent !== null ? (float) $product->discount_percent : null;
                $applyDiscount = fn (float $price) => $discountPercent
                    ? round($price * (1 - $discountPercent / 100), 2)
                    : null;

                $promoPrice = $applyDiscount($regularPrice);

                // Só variações ativas aparecem para o cliente. O desconto do produto
                // vale para todas — inclusive as que têm preço próprio.
                $variations = $product->variations
                    ->where('active', true)
                    ->map(function ($variation) use ($product, $auto, $applyDiscount) {
                        $variationCost = $variation->effectiveCost($product);
                        $variationPrice = $variation->effectivePrice($product)
                            ?? $auto($variationCost);
                        $variationPromo = $applyDiscount($variationPrice);

                        return [
                            'id' => $variation->id,
                            'label' => $variation->display_name,
                            'color' => $variation->color,
                            // Bolinha da cor no catálogo (uma ou mais cores, em hexadecimal)
                            'color_hexes' => $variation->color_hexes ?: [],
                            'size' => $variation->size,
                            'weight' => $variation->weight,
                            'price' => $variationPromo ?? $variationPrice,
                            'original_price' => $variationPromo ? $variationPrice : null,
                            'stock_quantity' => (int) $variation->stock_quantity,
                            'stock_status' => $this->stockStatus((int) $variation->stock_quantity),
                        ];
                    })
                    ->values();

                // Com variações, o estoque exibido é a soma das ativas e o preço do card
                // é o da variação mais barata (padrão de e-commerce: "a partir de").
                $hasVariations = $variations->isNotEmpty();
                $stock = $hasVariations ? (int) $variations->sum('stock_quantity') : (int) $product->stock_quantity;

                if ($hasVariations) {
                    $cheapest = $variations->sortBy('price')->first();
                    $promoPrice = $cheapest['original_price'] ? $cheapest['price'] : null;
                    $regularPrice = $cheapest['original_price'] ?? $cheapest['price'];
                }

                return [
                    'id' => $product->id,
                    'slug' => $product->slug,
                    'sku' => $product->sku,
                    // Link direto do produto no catálogo (mesmo formato que o app monta) — o bot do
                    // WhatsApp usa pra mandar o link certo em vez de montar a URL.
                    'url' => implode('/', array_filter([
                        $catalogUrl,
                        $product->category?->parent?->slug ?? $product->category?->slug,
                        $product->category?->parent ? $product->category->slug : null,
                        $product->slug ?: $product->id,
                    ])),
                    'name' => $product->name,
                    'description' => $product->description,
                    // A categoria do produto pode ser uma raiz (Chaveiros) ou uma subcategoria
                    // (Carros, dentro de Chaveiros). O front usa root_id/root_label pra agrupar
                    // o filtro em dois níveis e pra não confundir subcategorias homônimas de
                    // pais diferentes (ex: "Carros" em Chaveiros e "Carros" em Miniaturas).
                    'category_id' => $product->category_id,
                    'category_label' => $product->category?->name,
                    // Slugs estáveis (nunca mudam ao renomear) — usados pra montar e
                    // resolver a URL de categoria (/catalog/loja/chaveiros/carros).
                    'category_slug' => $product->category?->slug,
                    'category_root_id' => $product->category?->parent_id ?? $product->category_id,
                    'category_root_label' => $product->category?->parent?->name ?? $product->category?->name,
                    'category_root_slug' => $product->category?->parent?->slug ?? $product->category?->slug,
                    'image_url' => $product->image_url,
                    // Cópia JPEG da capa pra prévia do link no WhatsApp (as fotos do catálogo são WebP)
                    'share_image_url' => $product->images->first()?->shareUrl() ?? $product->image_url,
                    'images' => $product->images->map(fn ($image) => $image->image_url)->values(),
                    // Quando há promoção ativa, "price" já é o valor com desconto (é o que o
                    // cliente de fato paga — usado no carrinho, WhatsApp etc). O preço cheio
                    // riscado vem em "original_price", só quando aplicável.
                    'price' => $promoPrice ?? $regularPrice,
                    'original_price' => $promoPrice ? $regularPrice : null,
                    'discount_percent' => $promoPrice ? $discountPercent : null,
                    // Faixas "a partir de N un" (Pro): fixed = preço de cada unidade; percent = % sobre o preço de tabela
                    // "unit" diz como a quantidade é contada na faixa ("un" ou o nome do pacote no plural)
                    'price_tiers' => $volumePricing
                        ? array_map(fn ($tier) => $tier + ['unit' => $product->quantityUnitName()], array_values($product->price_tiers ?? []))
                        : [],
                    // Como é vendido: por pacote ("pacote com 10"; preço e estoque são do pacote) e o pedido mínimo
                    // (na unidade de venda). O carrinho do catálogo e o bot do WhatsApp respeitam o mínimo.
                    'sale_unit' => $product->isPack() ? Product::PACK : Product::UNIT,
                    'pack_size' => $product->isPack() ? (int) $product->pack_size : null,
                    'pack_label' => $product->isPack() ? ($product->pack_label ?: 'pacote') : null,
                    'sale_unit_label' => $product->sale_unit_label,
                    'min_quantity' => $product->minimumQuantity(),
                    // Grades de opções (acabamento, embalagem...): o cliente escolhe ao comprar; "price_delta" soma ao preço
                    // de cada unidade ("charge" unit) ou entra uma vez no pedido ("order", ex: criação da arte).
                    // Grade sem nenhuma opção ativa não aparece (não dá pra escolher nada nela).
                    'option_groups' => $product->optionGroups
                        ->map(fn ($group) => [
                            'id' => $group->id,
                            'name' => $group->name,
                            'type' => $group->type,
                            'required' => (bool) $group->required,
                            'options' => $group->options->where('active', true)->map(fn ($option) => [
                                'id' => $option->id,
                                'name' => $option->name,
                                'price_delta' => (float) $option->price_delta,
                                'charge' => $option->charge ?: ProductOption::CHARGE_UNIT,
                            ])->values(),
                        ])
                        ->filter(fn ($group) => $group['options']->isNotEmpty())
                        ->values(),
                    'stock_quantity' => $stock,
                    'stock_status' => $this->stockStatus($stock),
                    'made_to_order' => (bool) $product->made_to_order,
                    // Só vem preenchido quando é sob encomenda e o lojista informou o prazo —
                    // o catálogo e o bot do WhatsApp usam pra responder "qual o prazo desse item?".
                    'lead_time_label' => $product->lead_time_label,
                    'featured' => (bool) $product->featured,
                    // Pra ordenar por "mais recente" no catálogo
                    'created_at' => $product->created_at?->toIso8601String(),
                    // 1 = mais vendido; null = fora do top 10 dos últimos 180 dias
                    'best_seller_rank' => $bestSellerRank->get($product->id),
                    // Só os marketplaces que o lojista de fato preencheu — o botão
                    // "Comprar no Marketplace" some quando nenhum está configurado.
                    'marketplace_urls' => array_filter([
                        'mercado_livre' => $product->marketplace_mercado_livre_url,
                        'shopee' => $product->marketplace_shopee_url,
                        'amazon' => $product->marketplace_amazon_url,
                    ]),
                    // Média das notas + quantas avaliações — o card mostra as duas
                    // juntas, pra "5,0" com uma única avaliação não parecer consenso.
                    'rating_avg' => $product->rating_avg !== null ? round((float) $product->rating_avg, 1) : null,
                    'rating_count' => (int) $product->rating_count,
                    // Só comentários liberados pelo lojista chegam aqui.
                    'reviews' => $product->reviews->map(fn ($review) => [
                        'rating' => $review->rating,
                        'comment' => $review->comment,
                        'reviewer_name' => $review->reviewer_first_name,
                        'created_at' => $review->created_at?->toIso8601String(),
                    ])->values(),
                    'variations' => $variations,
                ];
            });

        // Arrays puros (sem Collection/Model): é o que vai pro cache
        return json_decode(json_encode([
            'company_name' => $company->name,
            'catalog_url' => $catalogUrl,
            'logo_url' => $company->logo_url,
            'whatsapp' => $company->catalog_whatsapp,
            'disclaimer' => $company->catalog_disclaimer,
            'about' => $company->catalog_about,
            // Só a cor de destaque (botões, badges, links) — fundo e texto
            // continuam neutros, pra não arriscar contraste ilegível.
            'accent_color' => $company->catalog_accent_color,
            // Layout escolhido pelo lojista (o front cai na vitrine se não conhecer o valor)
            'layout' => $company->catalog_layout ?: \App\Models\Company::CATALOG_LAYOUT_DEFAULT,
            // Marca no cabeçalho: logo (mostrar e tamanho), nome no cabeçalho e tamanho do nome grande da página
            // Paleta da loja (nulo = a cor própria do layout)
            'secondary_color' => $company->catalog_secondary_color,
            'background_color' => $company->catalog_background_color,
            'text_color' => $company->catalog_text_color,
            'header_color' => $company->catalog_header_color,
            'show_logo' => (bool) ($company->catalog_show_logo ?? true),
            'logo_size' => $company->catalog_logo_size ?: 'medium',
            'show_name' => (bool) ($company->catalog_show_name ?? true),
            'title_size' => $company->catalog_title_size ?: 'medium',
            // Nota geral da loja + depoimentos — só de vendas sem produto de
            // catálogo vinculado (o resto já aparece no card de cada produto).
            'store_rating_avg' => $storeRatingAvg !== null ? round((float) $storeRatingAvg, 1) : null,
            'store_rating_count' => $storeRatingCount,
            'testimonials' => $testimonials,
            // Só o que o dono preencheu explicitamente para ser público — o menu
            // "Contatos" some quando nada aqui foi informado.
            'contact' => array_filter([
                'address' => $company->catalog_address,
                'hours' => $company->catalog_hours,
                'email' => $company->catalog_email,
            ]),
            'social' => array_filter([
                'instagram_url' => $company->catalog_instagram_url,
                'facebook_url' => $company->catalog_facebook_url,
                'youtube_url' => $company->catalog_youtube_url,
                'tiktok_url' => $company->catalog_tiktok_url,
                'linkedin_url' => $company->catalog_linkedin_url,
            ]),
            'banners' => $company->banners->map(fn ($banner) => [
                'image_url' => $banner->image_url,
                'link_url' => $banner->link_url,
            ])->values(),
            'products' => $products,
            // "Meus pedidos" (login com código pelo WhatsApp) — só loja Pro com WhatsApp conectado
            'customer_area' => \App\Services\CustomerPortal::isAvailable($company),
            // "Entrar pelo Telegram" no "Meus pedidos" (bot da plataforma configurado, ver TelegramPortalLogin)
            'customer_telegram_login' => app(\App\Services\Telegram\TelegramPortalLogin::class)->available($company),
            // Cashback (Pro): o carrinho oferece usar o saldo de quem está logado em "Meus pedidos"
            // Todas as regras vão junto: a página "Regras do cashback" do catálogo é montada com elas
            'cashback' => \App\Services\Cashback::isActive($company) ? [
                'purchase_percent' => (float) $company->setting->cashback_purchase_percent,
                'review_percent' => (float) $company->setting->cashback_review_percent,
                'referral_percent' => (float) $company->setting->cashback_referral_percent,
                'max_redeem_percent' => (float) $company->setting->cashback_max_redeem_percent,
                'validity_months' => (int) $company->setting->cashback_validity_months,
            ] : null,
            // Cupom (Pro): o carrinho só mostra o campo "Tem cupom?" quando a loja tem algum cupom ligado
            'coupons_enabled' => $company->isPro() && $company->coupons()->where('active', true)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', now($company->timezone ?: 'America/Sao_Paulo')->toDateString()))
                ->exists(),
            // Agenda (Pro): o carrinho pergunta a data e a forma de entrega (as datas vêm de /delivery-dates)
            'delivery_booking' => \App\Services\DeliveryCalendar::customerChooses($company) ? [
                'methods' => array_values(array_intersect(\App\Support\Delivery::METHODS, \App\Services\DeliveryCalendar::rules($company)['methods'])),
            ] : null,
            // Frete (Melhor Envio): o carrinho pede o CEP e mostra as opções quando a loja ligou e conectou a conta
            'shipping_quote' => app(\App\Services\ShippingQuotes::class)->available($company),
            // Carrinho abandonado: com o lembrete ligado, o carrinho pede o WhatsApp (opcional) de quem não está logado
            'cart_reminder' => \App\Services\AbandonedCarts::autoReminderOn($company),
            // Desconto por valor do pedido (Pro): não vale para itens que já estão em promoção
            'order_discount_tiers' => $volumePricing ? array_values($company->setting?->order_discount_tiers ?? []) : [],
            // Coleções de campanha (Natal, Réveillon...) ativas e com pelo menos um
            // produto ativo — o dono liga/desliga manualmente em Configurações.
            // As marcadas "só no Caixa" ficam de fora.
            'collections' => $company->productCollections()
                ->where('active', true)
                ->inCatalog()
                ->with(['products' => fn ($q) => $q->where('active', true)->where('show_in_catalog', true)])
                ->get()
                ->filter(fn ($c) => $c->products->isNotEmpty())
                ->map(fn ($c) => [
                    'slug' => $c->slug,
                    'name' => $c->name,
                    'description' => $c->description,
                    'banner_url' => $c->banner_url,
                    // Cópia leve (1200×630) do banner, usada só na prévia do link no WhatsApp
                    'banner_share_url' => $c->shareImageUrl(),
                    'product_ids' => $c->products->pluck('id')->values(),
                ])
                ->values(),
        ]), true);
    }

    private function stockStatus(int $quantity): string
    {
        return match (true) {
            $quantity <= 0 => 'out_of_stock',
            $quantity <= 2 => 'low_stock',
            default => 'in_stock',
        };
    }
}
