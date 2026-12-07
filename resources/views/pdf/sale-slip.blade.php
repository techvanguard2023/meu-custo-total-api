<?php
/**
 * Cupom não fiscal em PDF no formato de bobina (App\Services\SaleSlip) — o que vai pelo WhatsApp. Mesmo conteúdo
 * do cupom impresso pela tela (src/lib/saleSlip.ts). O dompdf não entende flex: o layout é feito com tabelas.
 */
$brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
$qty = fn ($v) => floor((float) $v) == (float) $v ? (string) (int) $v : rtrim(rtrim(number_format((float) $v, 3, ',', '.'), '0'), ',');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Cupom {{ $number }}</title>
<style>
    @page { margin: 0; }
    body { margin: 0; padding: 14px 12px 18px; font-family: 'DejaVu Sans Mono', monospace; font-size: 9.5px; color: #000; line-height: 1.35; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: 0; vertical-align: top; }
    .center { text-align: center; }
    .right { text-align: right; white-space: nowrap; }
    .bold { font-weight: bold; }
    .big { font-size: 12px; }
    .small { font-size: 8.5px; }
    .sep { border-top: 1px dashed #000; margin: 6px 0; }
    .warn { border: 1px solid #000; padding: 3px; margin: 6px 0; font-weight: bold; text-align: center; }
    .item td { padding-bottom: 3px; }
</style>
</head>
<body>
    <div class="center bold big">{{ $store['name'] }}</div>
    @if ($store['tax_id'])<div class="center">{{ $store['tax_id'] }}</div>@endif
    @if ($store['address'] || $store['city'])
        <div class="center small">{{ collect([$store['address'], $store['city']])->filter()->implode(' · ') }}</div>
    @endif
    @if ($store['phone'])<div class="center small">{{ $store['phone'] }}</div>@endif

    <div class="warn">NÃO É DOCUMENTO FISCAL</div>

    <table><tr><td>Venda #{{ $number }}</td><td class="right">{{ $issued_at }}</td></tr></table>
    @if ($customer)<div>Cliente: {{ $customer }}</div>@endif

    <div class="sep"></div>
    <table>
        @foreach ($lines as $line)
            <tr><td colspan="2">{{ $line['description'] }}</td></tr>
            <tr class="item"><td>{{ $qty($line['quantity']) }} x {{ $brl($line['unit_price']) }}</td><td class="right">{{ $brl($line['amount']) }}</td></tr>
        @endforeach
    </table>
    <div class="sep"></div>

    <table>
        @if ($discount > 0 || $coupon > 0 || $cashback > 0)
            <tr><td>Subtotal</td><td class="right">{{ $brl($subtotal) }}</td></tr>
            @if ($discount > 0)<tr><td>Desconto</td><td class="right">- {{ $brl($discount) }}</td></tr>@endif
            @if ($coupon > 0)<tr><td>Cupom{{ $coupon_code ? ' '.$coupon_code : '' }}</td><td class="right">- {{ $brl($coupon) }}</td></tr>@endif
            @if ($cashback > 0)<tr><td>Cashback</td><td class="right">- {{ $brl($cashback) }}</td></tr>@endif
        @endif
        <tr class="bold big"><td>TOTAL</td><td class="right">{{ $brl($total) }}</td></tr>
    </table>
    <div class="sep"></div>

    <table>
        @if ($courtesy)
            <tr><td>Pagamento</td><td class="right">Cortesia</td></tr>
        @else
            @if ($paid > 0)<tr><td>{{ implode(' + ', $payment_methods) ?: 'Pago' }}</td><td class="right">{{ $brl($paid) }}</td></tr>@endif
            @if ($remaining > 0)<tr class="bold"><td>A receber</td><td class="right">{{ $brl($remaining) }}</td></tr>@endif
        @endif
    </table>
    <div class="sep"></div>

    <div class="center">{{ $slip_footer ?: 'Obrigado pela preferência!' }}</div>
    @if ($catalog_url)<div class="center small" style="margin-top: 4px;">Catálogo: {{ $catalog_url }}</div>@endif
</body>
</html>
