<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Quote;
use App\Models\QuotePayment;
use App\Support\MoneyInWords;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Recibo de pagamento em PDF: do total já recebido de uma venda, de um pagamento só (cada linha de QuotePayment)
 * ou de várias vendas do mesmo cliente juntas (perfil do cliente). Usa só preços de venda — nunca custos — e não
 * substitui a nota fiscal. Também manda o recibo pelo WhatsApp conectado da loja (sem conexão, a tela abre o wa.me
 * com o resumo).
 *
 * Os métodos públicos aceitam uma venda (Quote) ou uma coleção de vendas; `payment` só vale com uma venda.
 */
class PaymentReceipts
{
    public const METHOD_LABELS = [
        Quote::PAYMENT_CASH => 'Dinheiro',
        Quote::PAYMENT_PIX => 'Pix',
        Quote::PAYMENT_CREDIT => 'Cartão de crédito',
        Quote::PAYMENT_DEBIT => 'Cartão de débito',
    ];

    /** Vendas num recibo junto */
    public const MAX_QUOTES = 30;

    private const ONLINE_SOURCES = ['mercadopago' => 'Mercado Pago', 'pagbank' => 'PagBank'];

    /** Itens listados por venda (o resto vira "e mais N itens") */
    private const MAX_LINES = 8;

    /** No recibo de várias vendas, menos itens por venda para caber */
    private const MAX_LINES_COMBINED = 4;

    public function __construct(private WahaClient $waha) {}

    /** Motivo de não dar para emitir o recibo (null = pode). */
    public function refusal(Quote $quote, ?QuotePayment $payment = null): ?string
    {
        if ($quote->status === Quote::STATUS_CANCELLED || $quote->cancelled_at !== null) {
            return 'Esta venda foi cancelada.';
        }
        if ($quote->status !== Quote::STATUS_APPROVED) {
            return 'Recibo só de venda aprovada.';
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

    /** Recibo de várias vendas: o motivo da primeira que não pode entrar ("Venda #12: ..."), ou null. */
    public function refusalForMany(Collection $quotes): ?string
    {
        foreach ($quotes as $quote) {
            if ($reason = $this->refusal($quote)) {
                return "Venda #{$quote->id}: ".lcfirst(rtrim($reason, '.')).'.';
            }
        }

        return null;
    }

    public function render(Quote|Collection $quotes, ?QuotePayment $payment = null)
    {
        // Subconjunto da fonte: só os caracteres usados (o arquivo cai de ~900 KB para poucas dezenas)
        return Pdf::loadView('pdf.receipt', $this->data($quotes, $payment))->setPaper('a4')->setOption('isFontSubsettingEnabled', true);
    }

    public function filename(Quote|Collection $quotes, ?QuotePayment $payment = null): string
    {
        $quotes = $this->normalize($quotes);

        return $quotes->count() > 1
            ? 'recibo-vendas-'.$quotes->pluck('id')->implode('-').'.pdf'
            : 'recibo-'.$this->number($quotes, $payment).'.pdf';
    }

    /**
     * Botão "Enviar no WhatsApp" do recibo: o PDF vai pelo WhatsApp conectado da loja (plano Pro). Não deu? O motivo
     * volta e a tela oferece abrir o WhatsApp do lojista com o resumo pronto (summaryText).
     *
     * @return array{sent: bool, reason: string|null}  reason: no_phone | not_connected | not_on_whatsapp | failed
     */
    public function sendWhatsApp(Quote|Collection $quotes, ?QuotePayment $payment = null): array
    {
        $quotes = $this->normalize($quotes);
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
            $path = "receipts/pdf/{$first->id}-".Str::random(24).'.pdf';
            Storage::disk('public')->put($path, $this->render($quotes, $payment)->output());

            $data = $this->data($quotes, $payment);
            $what = $data['multiple'] ? "o recibo das vendas *{$data['orders_label']}*" : "o recibo *nº {$data['number']}*";
            $ref = $data['multiple'] ? '' : ", referente ao pedido *#{$first->id}*";
            $this->waha->sendFile(
                $company->whatsapp_session_name,
                $chatId,
                Storage::disk('public')->url($path),
                $this->filename($quotes, $payment),
                "Olá, {$this->firstName($first)}! Segue {$what} da {$company->name}: *{$this->brl($data['amount'])}* recebidos{$ref}. Obrigado!"
            );

            return ['sent' => true, 'reason' => null];
        } catch (\Throwable $e) {
            Log::warning("Recibo não enviado pelo WhatsApp (vendas {$quotes->pluck('id')->implode(', ')}): ".$e->getMessage());

            return ['sent' => false, 'reason' => 'failed'];
        }
    }

    /** Resumo do recibo para o WhatsApp do lojista (wa.me), quando o envio automático não dá. */
    public function summaryText(Quote|Collection $quotes, ?QuotePayment $payment = null): string
    {
        $data = $this->data($quotes, $payment);
        $first = $this->normalize($quotes)->first();

        if ($data['multiple']) {
            $lines = [
                "Olá, {$this->firstName($first)}! Segue o recibo das vendas *{$data['orders_label']}* da {$first->company->name}:",
                '',
                "Recebemos *{$this->brl($data['amount'])}* no total:",
            ];
            foreach ($data['orders'] as $order) {
                $lines[] = "• Pedido #{$order['id']}: {$this->brl($order['paid_total'])}"
                    .($order['remaining'] > 0 ? " (falta {$this->brl($order['remaining'])})" : '');
            }
        } else {
            $lines = [
                "Olá, {$this->firstName($first)}! Segue o recibo *nº {$data['number']}* da {$first->company->name}:",
                '',
                "Recebemos *{$this->brl($data['amount'])}* referente ao pedido *#{$first->id}*.",
            ];
            foreach ($data['rows'] as $row) {
                $lines[] = "• {$row['date']} — {$row['method']}: ".($row['amount'] < 0 ? '- ' : '').$this->brl(abs($row['amount']));
            }
        }
        $lines[] = '';
        $lines[] = $data['remaining'] > 0 ? "Saldo a pagar: {$this->brl($data['remaining'])}" : ($data['multiple'] ? 'Pedidos quitados.' : 'Pedido quitado.');
        $lines[] = '';
        $lines[] = 'Obrigado pela preferência!';

        return implode("\n", $lines);
    }

    /** Tudo o que o layout precisa, já formatado. */
    public function data(Quote|Collection $quotes, ?QuotePayment $payment = null): array
    {
        $quotes = $this->normalize($quotes);
        $quotes->each->loadMissing(['company', 'customer', 'items', 'payments']);
        $first = $quotes->first();
        $company = $first->company;
        $tz = $company->timezone ?: 'America/Sao_Paulo';
        $multiple = $quotes->count() > 1;
        $maxLines = $multiple ? self::MAX_LINES_COMBINED : self::MAX_LINES;

        $orders = $quotes->map(function (Quote $q) use ($tz, $maxLines) {
            $lines = $q->soldLines();
            $final = (float) $q->final_price;
            $paid = (float) $q->amount_paid;

            return [
                'id' => $q->id,
                'date' => ($q->approved_at ?? $q->created_at)?->timezone($tz)->format('d/m/Y'),
                'lines' => array_slice($lines, 0, $maxLines),
                'more_lines' => max(0, count($lines) - $maxLines),
                'final_price' => $final,
                'paid_total' => $paid,
                'remaining' => max(0, round($final - $paid, 2)),
            ];
        })->all();

        if ($payment) {
            $amount = (float) $payment->amount;
            $rows = [$this->row($payment, $tz)];
            $date = $payment->paid_at ?? $payment->created_at;
        } else {
            $amount = round((float) $quotes->sum(fn (Quote $q) => (float) $q->amount_paid), 2);
            $rows = $quotes->flatMap(fn (Quote $q) => $this->rowsOf($q, $tz))->all();
            $date = $quotes->map(fn (Quote $q) => $q->payments->last()?->paid_at ?? $q->paid_at ?? $q->updated_at)->filter()->max();
        }

        $finalPrice = round(array_sum(array_column($orders, 'final_price')), 2);
        $paidTotal = round(array_sum(array_column($orders, 'paid_total')), 2);
        $customer = $first->customer;
        $ids = $quotes->pluck('id')->all();

        return [
            'number' => $this->number($quotes, $payment),
            'single' => $payment !== null,
            'multiple' => $multiple,
            'orders' => $orders,
            'orders_label' => $this->joinIds($ids),
            'amount' => $amount,
            'amount_words' => MoneyInWords::brl($amount),
            'rows' => $rows,
            'quote_id' => $first->id,
            // Uma venda: itens e totais dela no corpo (atalhos para o layout)
            'lines' => $orders[0]['lines'],
            'more_lines' => $orders[0]['more_lines'],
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
                'signature' => self::signature($company),
            ],
            'signer' => self::signer($company),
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

    /** Vendas em ordem crescente, sem repetir */
    private function normalize(Quote|Collection $quotes): Collection
    {
        return $quotes instanceof Quote ? collect([$quotes]) : $quotes->unique('id')->sortBy('id')->values();
    }

    /**
     * Uma venda: o número dela · um pagamento: venda-ordem do pagamento (1, 2, 3... só os recebidos) ·
     * várias vendas: os números juntos com "+".
     */
    private function number(Collection $quotes, ?QuotePayment $payment): string
    {
        if ($quotes->count() > 1) {
            return $quotes->pluck('id')->implode('+');
        }
        $quote = $quotes->first();
        if (! $payment) {
            return (string) $quote->id;
        }
        $position = QuotePayment::where('quote_id', $quote->id)->where('amount', '>', 0)->where('id', '<=', $payment->id)->count();

        return "{$quote->id}-".max(1, $position);
    }

    /** "#12", "#12 e #15", "#12, #15 e #20" */
    private function joinIds(array $ids): string
    {
        $tags = array_map(fn ($id) => "#{$id}", $ids);
        $last = array_pop($tags);

        return $tags ? implode(', ', $tags)." e {$last}" : $last;
    }

    /** Linhas de pagamento de uma venda (venda paga antes do registro existir: uma linha só com o total) */
    private function rowsOf(Quote $quote, string $tz): array
    {
        $rows = $quote->payments->map(fn (QuotePayment $p) => $this->row($p, $tz))->all();
        if ($rows) {
            return $rows;
        }

        return [[
            'order' => $quote->id,
            'date' => ($quote->paid_at ?? $quote->updated_at)?->timezone($tz)->format('d/m/Y'),
            'method' => self::METHOD_LABELS[$quote->payment_method] ?? 'Pagamento',
            'note' => null,
            'amount' => (float) $quote->amount_paid,
        ]];
    }

    private function row(QuotePayment $p, string $tz): array
    {
        $method = self::METHOD_LABELS[$p->method] ?? 'Pagamento';
        if (isset(self::ONLINE_SOURCES[$p->source])) {
            $method .= ' ('.self::ONLINE_SOURCES[$p->source].')';
        }

        return [
            'order' => $p->quote_id,
            'date' => ($p->paid_at ?? $p->created_at)?->timezone($tz)->format('d/m/Y'),
            'method' => $method,
            'note' => (float) $p->amount < 0 ? ($p->note ?: 'Correção') : null,
            'amount' => (float) $p->amount,
        ];
    }

    private function firstName(Quote $quote): string
    {
        return explode(' ', trim((string) $quote->customer?->name))[0] ?: 'cliente';
    }

    private function brl(float $value): string
    {
        return 'R$ '.number_format($value, 2, ',', '.');
    }

    /** "Rio de Janeiro, 5 de dezembro de 2026" (sem cidade cadastrada, só a data) */
    private function placeDate(Company $company, ?CarbonInterface $date, string $tz): string
    {
        $text = ($date ?? now())->copy()->timezone($tz)->locale('pt_BR')->isoFormat('D [de] MMMM [de] YYYY');
        $city = trim((string) $company->receipt_city);

        return $city !== '' ? "{$city}, {$text}" : $text;
    }

    /** Logo como data URI (o dompdf não busca arquivos pela rede) */
    /**
     * Assinatura do lojista em data URL (PNG), ou null. Com $onlyEnabled, respeita a chave "assinar os recibos"
     * (o PDF); sem, devolve a guardada mesmo desligada (a prévia em Configurações).
     */
    public static function signature(Company $company, bool $onlyEnabled = true): ?string
    {
        $path = $company->receipt_signature_path;
        if (! $path || ($onlyEnabled && ! ($company->receipt_signature_enabled ?? true)) || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode(Storage::disk('local')->get($path));
    }

    /**
     * O que sai embaixo da linha de assinatura: a empresa (nome e CPF/CNPJ da loja) ou a pessoa que assina
     * (nome; cargo e empresa; CPF dela, se informado).
     *
     * @return array{name: string, lines: array<int, string>}
     */
    public static function signer(Company $company): array
    {
        if ($company->receipt_signer_type === 'person' && trim((string) $company->receipt_signer_name) !== '') {
            $role = trim((string) $company->receipt_signer_role);

            return [
                'name' => trim((string) $company->receipt_signer_name),
                'lines' => array_values(array_filter([
                    $role !== '' ? "{$role} · {$company->name}" : $company->name,
                    self::formatTaxId($company->receipt_signer_tax_id),
                ])),
            ];
        }

        return ['name' => $company->name, 'lines' => array_values(array_filter([self::formatTaxId($company->receipt_tax_id)]))];
    }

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
