<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Quote;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Collection;

/**
 * Cupom não fiscal da venda (Caixa e lista de vendas): tudo o que a bobina de 58/80 mm mostra, já calculado. A tela
 * monta o cupom e imprime pelo navegador. Só preços de venda, nunca custos. Não é documento fiscal (não substitui
 * a NFC-e) — o aviso sai sempre.
 */
class SaleSlip
{
    /** Vendas num cupom só (o Caixa divide em "pronta entrega" e "sob encomenda": 2) */
    public const MAX_QUOTES = 10;

    public const WIDTHS = [58, 80];

    /** Motivo de não dar para imprimir (null = pode) */
    public function refusal(Collection $quotes): ?string
    {
        foreach ($quotes as $quote) {
            if ($quote->status === Quote::STATUS_CANCELLED || $quote->cancelled_at !== null) {
                return "A venda #{$quote->id} foi cancelada.";
            }
            if ($quote->status !== Quote::STATUS_APPROVED) {
                return "A venda #{$quote->id} ainda não foi aprovada.";
            }
        }

        return null;
    }

    /** Configuração do cupom (Configurações → Recibo e cupom) */
    public static function settings(Company $company): array
    {
        $width = (int) ($company->slip_paper_width ?: 80);

        return [
            'slip_paper_width' => in_array($width, self::WIDTHS, true) ? $width : 80,
            'slip_footer' => $company->slip_footer,
            'slip_show_qr' => (bool) $company->slip_show_qr,
            'slip_auto_print' => (bool) $company->slip_auto_print,
        ];
    }

    public function data(Collection $quotes): array
    {
        $quotes = $quotes->unique('id')->sortBy('id')->values();
        $quotes->each->loadMissing(['company', 'customer', 'items']);
        $first = $quotes->first();
        $company = $first->company;
        $tz = $company->timezone ?: 'America/Sao_Paulo';

        $lines = [];
        $discount = $coupon = $cashback = $total = $paid = 0.0;
        $couponCodes = [];
        $methods = [];
        $courtesy = true;
        foreach ($quotes as $q) {
            foreach ($q->soldLines() as $line) {
                $lines[] = [
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'unit_price' => (float) $line['unit_price'],
                    'amount' => (float) $line['amount'],
                ];
            }
            $discount += (float) $q->discount_amount;
            $coupon += (float) $q->coupon_amount;
            $cashback += (float) $q->cashback_amount;
            $total += (float) $q->final_price;
            if ($q->coupon_code) {
                $couponCodes[] = $q->coupon_code;
            }
            if (! $q->is_courtesy) {
                $courtesy = false;
                $paid += (float) $q->amount_paid;
                if ($q->payment_method && (float) $q->amount_paid > 0) {
                    $methods[] = PaymentReceipts::METHOD_LABELS[$q->payment_method] ?? 'Pagamento';
                }
            }
        }
        $total = round($total, 2);
        $paid = round($paid, 2);
        $date = $quotes->map(fn (Quote $q) => $q->approved_at ?? $q->created_at)->filter()->min() ?? now();
        $catalogUrl = $company->hasCatalogActive() ? $company->catalogUrl() : null;
        $settings = self::settings($company);

        return [
            'number' => $quotes->pluck('id')->implode(' + '),
            'issued_at' => $date->copy()->timezone($tz)->format('d/m/Y H:i'),
            'store' => [
                'name' => $company->name,
                'tax_id' => PaymentReceipts::formatTaxId($company->receipt_tax_id),
                'address' => trim((string) ($company->receipt_address ?: $company->catalog_address)) ?: null,
                'city' => trim((string) $company->receipt_city) ?: null,
                'phone' => $company->phone ?: $company->catalog_whatsapp,
            ],
            'customer' => $first->customer ? trim((string) $first->customer->name) : null,
            'lines' => $lines,
            'subtotal' => round($total + $discount + $coupon + $cashback, 2),
            'discount' => round($discount, 2),
            'coupon' => round($coupon, 2),
            'coupon_code' => $couponCodes ? implode(', ', array_unique($couponCodes)) : null,
            'cashback' => round($cashback, 2),
            'total' => $total,
            'courtesy' => $courtesy,
            'paid' => $paid,
            'remaining' => $courtesy ? 0 : max(0, round($total - $paid, 2)),
            'payment_methods' => array_values(array_unique($methods)),
            // Troco: a tela pergunta quanto o cliente deu (só em dinheiro); não fica gravado
            'cash' => in_array(Quote::PAYMENT_CASH, $quotes->pluck('payment_method')->all(), true),
            'catalog_url' => $catalogUrl,
            'qr' => $settings['slip_show_qr'] && $catalogUrl ? $this->qr($catalogUrl) : null,
            ...$settings,
        ];
    }

    /** QR Code do catálogo em SVG (data URL) — impressora térmica imprime bem preto puro */
    private function qr(string $url): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd)))->writeString($url);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
