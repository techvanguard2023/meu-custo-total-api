<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Quote;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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

    public function __construct(private WahaClient $waha) {}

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
            'slip_auto_send' => (bool) $company->slip_auto_send,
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

    /**
     * PDF no formato de bobina (80 mm de largura, altura do conteúdo) — o que vai pelo WhatsApp. A altura sai de
     * uma primeira passada numa folha bem comprida, medindo onde o corpo termina.
     */
    public function render(Collection $quotes): string
    {
        $data = $this->data($quotes);
        $width = 80 / 25.4 * 72;
        $pdf = function (float $height) use ($data, $width, &$measured) {
            $doc = Pdf::loadView('pdf.sale-slip', $data)->setPaper([0, 0, $width, $height])->setOption('isFontSubsettingEnabled', true);
            $doc->getDomPDF()->setCallbacks([[
                'event' => 'end_frame',
                'f' => function ($frame) use (&$measured) {
                    if (strtolower((string) $frame->get_node()->nodeName) === 'body') {
                        $box = $frame->get_border_box();
                        $measured = max((float) $measured, (float) $box['y'] + (float) $box['h']);
                    }
                },
            ]]);
            $doc->render();

            return $doc;
        };

        $measured = 0;
        $pdf(5000);
        $height = $measured > 0 ? min(5000, $measured + 6) : 5000;

        return $pdf($height)->output();
    }

    public function filename(Collection $quotes): string
    {
        return 'cupom-'.$quotes->pluck('id')->sort()->implode('-').'.pdf';
    }

    /**
     * Botão "Enviar cupom": o PDF vai pelo WhatsApp conectado da loja (plano Pro) para o cliente da venda. Não deu?
     * O motivo volta e a tela abre o WhatsApp de quem está no Caixa com o resumo (summaryText).
     *
     * @return array{sent: bool, reason: string|null}  reason: no_phone | not_connected | not_on_whatsapp | failed
     */
    public function sendWhatsApp(Collection $quotes): array
    {
        $quotes = $quotes->unique('id')->sortBy('id')->values();
        $first = $quotes->first();
        $first->loadMissing(['customer', 'company']);
        $company = $first->company;
        $digits = preg_replace('/\D/', '', (string) $first->customer?->phone);

        if ($digits === '') {
            return ['sent' => false, 'reason' => 'no_phone'];
        }
        if (! $company->isPro() || ! $company->whatsapp_session_name || ! $this->waha->isConfigured()) {
            return ['sent' => false, 'reason' => 'not_connected'];
        }

        try {
            if (($this->waha->getSession($company->whatsapp_session_name)['status'] ?? null) !== 'WORKING') {
                return ['sent' => false, 'reason' => 'not_connected'];
            }
            $chatId = $this->waha->chatIdFor($company->whatsapp_session_name, $digits);
            if ($chatId === null) {
                return ['sent' => false, 'reason' => 'not_on_whatsapp'];
            }

            // Nome aleatório: o link do PDF não dá para adivinhar trocando o número da venda
            $path = "receipts/pdf/cupom-{$first->id}-".Str::random(24).'.pdf';
            Storage::disk('public')->put($path, $this->render($quotes));
            $total = (float) $quotes->sum(fn (Quote $q) => (float) $q->final_price);
            $this->waha->sendFile(
                $company->whatsapp_session_name,
                $chatId,
                Storage::disk('public')->url($path),
                $this->filename($quotes),
                "Olá, {$this->firstName($first)}! Segue o cupom da sua compra na {$company->name}: *{$this->brl($total)}*. Obrigado pela preferência!"
            );

            return ['sent' => true, 'reason' => null];
        } catch (\Throwable $e) {
            Log::warning("Cupom não enviado pelo WhatsApp (vendas {$quotes->pluck('id')->implode(', ')}): ".$e->getMessage());

            return ['sent' => false, 'reason' => 'failed'];
        }
    }

    /** Resumo do cupom para o WhatsApp de quem está no Caixa (wa.me), quando o envio automático não dá. */
    public function summaryText(Collection $quotes): string
    {
        $d = $this->data($quotes);
        $first = $quotes->sortBy('id')->first();
        $lines = ["Olá, {$this->firstName($first)}! Segue o cupom da sua compra na {$d['store']['name']} (venda #{$d['number']}, {$d['issued_at']}):", ''];
        foreach ($d['lines'] as $line) {
            $lines[] = "• {$line['quantity']} x {$line['description']}: {$this->brl($line['amount'])}";
        }
        $lines[] = '';
        foreach (['discount' => 'Desconto', 'coupon' => 'Cupom', 'cashback' => 'Cashback'] as $key => $label) {
            if ($d[$key] > 0) {
                $lines[] = "{$label}: - {$this->brl($d[$key])}";
            }
        }
        $lines[] = "*Total: {$this->brl($d['total'])}*";
        if ($d['courtesy']) {
            $lines[] = 'Cortesia';
        } elseif ($d['paid'] > 0) {
            $lines[] = 'Pago'.($d['payment_methods'] ? ' ('.implode(' + ', $d['payment_methods']).')' : '').": {$this->brl($d['paid'])}";
        }
        if ($d['remaining'] > 0) {
            $lines[] = "A receber: {$this->brl($d['remaining'])}";
        }
        $lines[] = '';
        $lines[] = $d['slip_footer'] ?: 'Obrigado pela preferência!';
        $lines[] = '(Não é documento fiscal)';

        return implode("\n", $lines);
    }

    private function firstName(Quote $quote): string
    {
        return explode(' ', trim((string) $quote->customer?->name))[0] ?: 'cliente';
    }

    private function brl(float $value): string
    {
        return 'R$ '.number_format($value, 2, ',', '.');
    }

    /** QR Code do catálogo em SVG (data URL) — impressora térmica imprime bem preto puro */
    private function qr(string $url): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd)))->writeString($url);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
