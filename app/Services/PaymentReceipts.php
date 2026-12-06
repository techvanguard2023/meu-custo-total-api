<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Quote;
use App\Models\QuotePayment;
use App\Support\MoneyInWords;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;

/**
 * Recibo de pagamento em PDF (tela da venda → "Recibo"): do total já recebido da venda ou de um pagamento só
 * (cada linha de QuotePayment). Usa só preços de venda — nunca custos — e não substitui a nota fiscal.
 */
class PaymentReceipts
{
    public const METHOD_LABELS = [
        Quote::PAYMENT_CASH => 'Dinheiro',
        Quote::PAYMENT_PIX => 'Pix',
        Quote::PAYMENT_CREDIT => 'Cartão de crédito',
        Quote::PAYMENT_DEBIT => 'Cartão de débito',
    ];

    private const ONLINE_SOURCES = ['mercadopago' => 'Mercado Pago', 'pagbank' => 'PagBank'];

    /** Itens listados no "referente a" (o resto vira "e mais N itens") */
    private const MAX_LINES = 8;

    /** Motivo de não dar para emitir o recibo (null = pode). */
    public function refusal(Quote $quote, ?QuotePayment $payment = null): ?string
    {
        if ($quote->status === Quote::STATUS_CANCELLED || $quote->cancelled_at !== null) {
            return 'Esta venda foi cancelada.';
        }
        if ($quote->is_courtesy) {
            return 'Venda de cortesia não tem pagamento para dar recibo.';
        }
        if ($payment) {
            if ($payment->quote_id !== $quote->id) {
                return 'Pagamento não encontrado nesta venda.';
            }

            return (float) $payment->amount > 0 ? null : 'Esta linha é uma correção de valor, não um pagamento recebido.';
        }

        return (float) $quote->amount_paid > 0 ? null : 'Esta venda ainda não tem pagamento recebido.';
    }

    public function render(Quote $quote, ?QuotePayment $payment = null)
    {
        // Subconjunto da fonte: só os caracteres usados (o arquivo cai de ~900 KB para poucas dezenas)
        return Pdf::loadView('pdf.receipt', $this->data($quote, $payment))->setPaper('a4')->setOption('isFontSubsettingEnabled', true);
    }

    public function filename(Quote $quote, ?QuotePayment $payment = null): string
    {
        return 'recibo-'.$this->number($quote, $payment).'.pdf';
    }

    /** Tudo o que o layout precisa, já formatado. */
    public function data(Quote $quote, ?QuotePayment $payment = null): array
    {
        $quote->loadMissing(['company', 'customer', 'items', 'payments']);
        $company = $quote->company;
        $tz = $company->timezone ?: 'America/Sao_Paulo';

        $finalPrice = (float) $quote->final_price;
        $paidTotal = (float) $quote->amount_paid;

        if ($payment) {
            $amount = (float) $payment->amount;
            $rows = [$this->row($payment, $tz)];
            $date = $payment->paid_at ?? $payment->created_at;
        } else {
            $amount = $paidTotal;
            $rows = $quote->payments->map(fn (QuotePayment $p) => $this->row($p, $tz))->all();
            // Venda paga antes do registro de pagamentos existir: uma linha só com o total
            if (! $rows) {
                $rows = [[
                    'date' => ($quote->paid_at ?? $quote->updated_at)?->timezone($tz)->format('d/m/Y'),
                    'method' => self::METHOD_LABELS[$quote->payment_method] ?? 'Pagamento',
                    'note' => null,
                    'amount' => $paidTotal,
                ]];
            }
            $date = $quote->payments->last()?->paid_at ?? $quote->paid_at ?? $quote->updated_at;
        }

        $lines = $quote->soldLines();
        $customer = $quote->customer;

        return [
            'number' => $this->number($quote, $payment),
            'single' => $payment !== null,
            'amount' => $amount,
            'amount_words' => MoneyInWords::brl($amount),
            'rows' => $rows,
            'quote_id' => $quote->id,
            'lines' => array_slice($lines, 0, self::MAX_LINES),
            'more_lines' => max(0, count($lines) - self::MAX_LINES),
            'final_price' => $finalPrice,
            'paid_total' => $paidTotal,
            'remaining' => max(0, round($finalPrice - $paidTotal, 2)),
            'payer' => [
                'name' => trim((string) $customer?->name) ?: 'Cliente',
                'tax_id' => self::formatTaxId($customer?->tax_id),
            ],
            'issuer' => [
                'name' => $company->name,
                'tax_id' => self::formatTaxId($company->receipt_tax_id),
                'address' => trim((string) ($company->receipt_address ?: $company->catalog_address)) ?: null,
                'phone' => $company->phone ?: $company->catalog_whatsapp,
                'email' => $company->catalog_email ?: $company->email,
                'logo' => $this->logo($company),
            ],
            'place_date' => $this->placeDate($company, $date, $tz),
            'issued_at' => now($tz)->format('d/m/Y H:i'),
        ];
    }

    /** 12345678901 → 123.456.789-01 · 12345678000190 → 12.345.678/0001-90 · outro formato fica como veio. */
    public static function formatTaxId(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $digits = preg_replace('/\D/', '', $value);

        return match (strlen($digits)) {
            11 => 'CPF '.preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $digits),
            14 => 'CNPJ '.preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $digits),
            default => $value,
        };
    }

    /** Recibo da venda: o número dela · de um pagamento: venda-ordem do pagamento (1, 2, 3... só os recebidos). */
    private function number(Quote $quote, ?QuotePayment $payment): string
    {
        if (! $payment) {
            return (string) $quote->id;
        }
        $position = QuotePayment::where('quote_id', $quote->id)->where('amount', '>', 0)->where('id', '<=', $payment->id)->count();

        return "{$quote->id}-".max(1, $position);
    }

    private function row(QuotePayment $p, string $tz): array
    {
        $method = self::METHOD_LABELS[$p->method] ?? 'Pagamento';
        if (isset(self::ONLINE_SOURCES[$p->source])) {
            $method .= ' ('.self::ONLINE_SOURCES[$p->source].')';
        }

        return [
            'date' => ($p->paid_at ?? $p->created_at)?->timezone($tz)->format('d/m/Y'),
            'method' => $method,
            'note' => (float) $p->amount < 0 ? ($p->note ?: 'Correção') : null,
            'amount' => (float) $p->amount,
        ];
    }

    /** "Rio de Janeiro, 5 de dezembro de 2026" (sem cidade cadastrada, só a data) */
    private function placeDate(Company $company, ?CarbonInterface $date, string $tz): string
    {
        $text = ($date ?? now())->copy()->timezone($tz)->locale('pt_BR')->isoFormat('D [de] MMMM [de] YYYY');
        $city = trim((string) $company->receipt_city);

        return $city !== '' ? "{$city}, {$text}" : $text;
    }

    /** Logo como data URI (o dompdf não busca arquivos pela rede) */
    private function logo(Company $company): ?string
    {
        $path = $company->logo_path;
        if (! $path || ! Storage::disk('public')->exists($path)) {
            return null;
        }
        $bytes = Storage::disk('public')->get($path);
        $mime = str_starts_with($bytes, "\x89PNG") ? 'image/png' : 'image/jpeg';

        return "data:{$mime};base64,".base64_encode($bytes);
    }
}
