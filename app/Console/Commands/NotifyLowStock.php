<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Services\LowStock;
use App\Services\WhatsAppMessenger;
use App\Support\Delivery;
use Illuminate\Console\Command;

/**
 * Estoque mínimo: avisa no WhatsApp da loja (Pro, conectado) os produtos que chegaram no mínimo — uma mensagem por
 * rodada com os novos, cada produto uma vez até repor. Roda a cada 30 minutos, das 8h às 20h (Brasília). Antes, libera
 * o aviso de quem já foi reposto (vale para todas as lojas).
 */
class NotifyLowStock extends Command
{
    protected $signature = 'stock:notify-low';

    protected $description = 'Avisa no WhatsApp da loja os produtos que chegaram no estoque mínimo';

    private const MAX_LINES = 15;

    public function handle(LowStock $lowStock, WhatsAppMessenger $messenger): int
    {
        // Lojas com mínimo cadastrado ou com aviso pendente de liberar (tiraram o mínimo depois do aviso)
        $companyIds = Product::where(fn ($q) => $q->whereNotNull('min_stock')->orWhereNotNull('low_stock_notified_at'))->distinct()->pluck('company_id')
            ->merge(ProductVariation::where(fn ($q) => $q->whereNotNull('product_variations.min_stock')->orWhereNotNull('product_variations.low_stock_notified_at'))
                ->join('products', 'products.id', '=', 'product_variations.product_id')->distinct()->pluck('products.company_id'))
            ->unique();
        $companies = Company::whereIn('id', $companyIds)->get();

        foreach ($companies as $company) {
            $lowStock->resetNotified($company);
        }

        $hour = (int) now(Delivery::TZ)->format('G');
        if ($hour < 8 || $hour >= 20) {
            return self::SUCCESS;
        }

        foreach ($companies->filter(fn (Company $c) => $c->isPro() && $c->whatsapp_session_name) as $company) {
            $new = $lowStock->items($company)->where('notified', false)->values();
            if ($new->isEmpty()) {
                continue;
            }

            $lines = $new->take(self::MAX_LINES)->map(function (array $i) {
                $name = $i['name'].($i['variation'] ? " ({$i['variation']})" : '');
                $state = $i['stock'] <= 0 ? '*acabou*' : "{$i['stock']} em estoque (mínimo {$i['min_stock']})";

                return "• {$name}: {$state}";
            })->implode("\n");
            $more = $new->count() > self::MAX_LINES ? "\n…e mais ".($new->count() - self::MAX_LINES).' produto(s).' : '';
            $message = "📦 Hora de repor o estoque\n{$lines}{$more}\n\nVeja tudo em Produtos → Repor estoque. (Meu Custo Total)";

            if (! $messenger->notifyStore($company, $message)) {
                continue;
            }
            $productIds = $new->whereNull('variation_id')->pluck('product_id');
            $variationIds = $new->whereNotNull('variation_id')->pluck('variation_id');
            // Sem eventos: não limpa o cache do catálogo à toa
            if ($productIds->isNotEmpty()) {
                Product::whereIn('id', $productIds)->toBase()->update(['low_stock_notified_at' => now()]);
            }
            if ($variationIds->isNotEmpty()) {
                ProductVariation::whereIn('id', $variationIds)->toBase()->update(['low_stock_notified_at' => now()]);
            }
            $this->line("Loja #{$company->id}: {$new->count()} produto(s) para repor");
        }

        return self::SUCCESS;
    }
}
