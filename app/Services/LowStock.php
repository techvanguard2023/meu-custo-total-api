<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Quote;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Estoque mínimo dos produtos: o que chegou no mínimo (estoque ≤ mínimo), com a venda dos últimos 30 dias, para quantos
 * dias o estoque ainda dá e quanto repor (até o dobro do mínimo, ou o que vende em 30 dias, o que for maior).
 * Produto com variações é conferido por variação; sem variações, pelo próprio produto. Só produtos ativos.
 */
class LowStock
{
    public const SALES_DAYS = 30;

    /** @return Collection<int, array> */
    public function items(Company $company): Collection
    {
        $products = Product::where('company_id', $company->id)
            ->where('active', true)
            ->with(['images', 'variations' => fn ($q) => $q->where('active', true)])
            ->get(['id', 'name', 'sku', 'image_path', 'stock_quantity', 'min_stock', 'made_to_order', 'low_stock_notified_at']);

        $sold = $this->soldLast30Days($company);
        $rows = collect();

        foreach ($products as $product) {
            if ($product->variations->isNotEmpty()) {
                foreach ($product->variations as $variation) {
                    if ($variation->min_stock !== null && $variation->stock_quantity <= $variation->min_stock) {
                        $rows->push($this->row($product, $variation, (int) ($sold["{$product->id}-{$variation->id}"] ?? 0)));
                    }
                }
            } elseif ($product->min_stock !== null && $product->stock_quantity <= $product->min_stock) {
                $rows->push($this->row($product, null, (int) ($sold["{$product->id}-"] ?? 0)));
            }
        }

        // Primeiro os zerados, depois os que acabam mais rápido
        return $rows->sortBy([
            fn ($a, $b) => ($a['stock'] > 0) <=> ($b['stock'] > 0),
            fn ($a, $b) => ($a['days_left'] ?? PHP_INT_MAX) <=> ($b['days_left'] ?? PHP_INT_MAX),
            fn ($a, $b) => strcmp($a['name'], $b['name']),
        ])->values();
    }

    public function count(Company $company): int
    {
        $simple = Product::where('company_id', $company->id)->where('active', true)
            ->whereNotNull('min_stock')->whereColumn('stock_quantity', '<=', 'min_stock')
            ->whereDoesntHave('variations', fn ($q) => $q->where('active', true))
            ->count();
        $variations = ProductVariation::whereHas('product', fn ($q) => $q->where('company_id', $company->id)->where('active', true))
            ->where('active', true)
            ->whereNotNull('min_stock')->whereColumn('stock_quantity', '<=', 'min_stock')
            ->count();

        return $simple + $variations;
    }

    /** Repôs (ou tirou o mínimo): o aviso volta a valer para a próxima vez que chegar no mínimo. */
    public function resetNotified(Company $company): void
    {
        foreach ([Product::class, ProductVariation::class] as $model) {
            $query = $model::query()->whereNotNull('low_stock_notified_at')
                ->where(fn ($q) => $q->whereNull('min_stock')->orWhereColumn('stock_quantity', '>', 'min_stock'));
            $model === Product::class
                ? $query->where('company_id', $company->id)
                : $query->whereHas('product', fn ($q) => $q->where('company_id', $company->id));
            // Sem eventos: não limpa o cache do catálogo à toa
            $query->toBase()->update(['low_stock_notified_at' => null]);
        }
    }

    private function row(Product $product, ?ProductVariation $variation, int $sold): array
    {
        $stock = (int) ($variation ? $variation->stock_quantity : $product->stock_quantity);
        $min = (int) ($variation ? $variation->min_stock : $product->min_stock);
        $perDay = $sold / self::SALES_DAYS;
        $target = max($min * 2, $sold, $min + 1);

        return [
            'key' => $product->id.'-'.($variation?->id ?? ''),
            'product_id' => $product->id,
            'variation_id' => $variation?->id,
            'name' => $product->name,
            'variation' => $variation?->display_name,
            'sku' => $variation?->sku ?: $product->sku,
            'image_url' => $product->image_url,
            'made_to_order' => (bool) $product->made_to_order,
            'stock' => $stock,
            'min_stock' => $min,
            'sold_30d' => $sold,
            'days_left' => $perDay > 0 ? (int) floor($stock / $perDay) : null,
            'suggested' => max(1, $target - $stock),
            'notified' => ($variation ?? $product)->low_stock_notified_at !== null,
        ];
    }

    /** Unidades vendidas nos últimos 30 dias por "produto-variação" (vendas aprovadas). */
    private function soldLast30Days(Company $company): array
    {
        return DB::table('quote_items')
            ->join('quotes', 'quotes.id', '=', 'quote_items.quote_id')
            ->where('quotes.company_id', $company->id)
            ->where('quotes.status', Quote::STATUS_APPROVED)
            ->where('quote_items.type', 'product')
            ->whereNotNull('quote_items.product_id')
            ->whereRaw('COALESCE(quotes.approved_at, quotes.created_at) >= ?', [now()->subDays(self::SALES_DAYS)])
            ->groupBy('quote_items.product_id', 'quote_items.product_variation_id')
            ->selectRaw('quote_items.product_id, quote_items.product_variation_id, SUM(quote_items.quantity) as qty')
            ->get()
            ->mapWithKeys(fn ($r) => ["{$r->product_id}-".($r->product_variation_id ?? '') => (int) $r->qty])
            ->all();
    }
}
