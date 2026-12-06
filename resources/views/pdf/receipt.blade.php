<?php
/**
 * Recibo de pagamento (App\Services\PaymentReceipts). O dompdf não entende flex: o layout é feito com tabelas.
 */
$brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Recibo {{ $number }}</title>
<style>
    @page { margin: 32px 40px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #1e293b; line-height: 1.45; }
    table { width: 100%; border-collapse: collapse; }
    .muted { color: #64748b; }
    .header td { vertical-align: top; }
    .logo { max-height: 56px; max-width: 120px; margin-right: 12px; }
    .issuer-name { font-size: 15px; font-weight: bold; }
    .title { font-size: 22px; font-weight: bold; color: #4f46e5; letter-spacing: 2px; text-align: right; }
    .number { font-size: 11px; color: #64748b; text-align: right; }
    .amount-cell { text-align: right; }
    .amount-box { margin-top: 6px; display: inline-block; border: 2px solid #4f46e5; border-radius: 6px; padding: 6px 14px; font-size: 16px; font-weight: bold; color: #4f46e5; }
    .rule { border: 0; border-top: 2px solid #4f46e5; margin: 16px 0 18px; }
    .statement { font-size: 12.5px; line-height: 1.7; }
    .section { font-size: 9.5px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.6px; color: #64748b; margin: 18px 0 6px; }
    .items td { padding: 3px 0; border-bottom: 1px dotted #cbd5e1; }
    .order { margin-bottom: 10px; }
    .order-head td { border-bottom: 1px solid #cbd5e1; padding-top: 4px; }
    .indent { padding-left: 12px !important; }
    .grid th { font-size: 9px; text-transform: uppercase; color: #64748b; text-align: left; padding: 5px 6px; background: #f1f5f9; }
    .grid td { padding: 6px; border-bottom: 1px solid #e2e8f0; }
    .right, .grid th.right { text-align: right; }
    .negative { color: #be123c; }
    .summary { width: 52%; margin-left: 48%; margin-top: 10px; }
    .summary td { padding: 4px 6px; }
    .summary .strong td { font-weight: bold; border-top: 1px solid #cbd5e1; }
    .badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 10px; font-weight: bold; }
    .badge-ok { background: #dcfce7; color: #166534; }
    .place { margin-top: 26px; font-size: 12px; }
    .signature { width: 60%; margin: 52px auto 0; text-align: center; border-top: 1px solid #1e293b; padding-top: 6px; }
    .signature-img { margin-top: 22px; text-align: center; }
    .signature-img img { max-height: 64px; max-width: 55%; }
    .signature.signed { margin-top: 2px; }
    .footer { position: fixed; bottom: -8px; left: 0; right: 0; font-size: 9px; color: #94a3b8; border-top: 1px solid #e2e8f0; padding-top: 6px; }
</style>
</head>
<body>
    <table class="header">
        <tr>
            <td style="width: 62%;">
                <table>
                    <tr>
                        @if($issuer['logo'])
                            <td style="width: 1%; padding-right: 12px;"><img src="{{ $issuer['logo'] }}" class="logo" alt=""></td>
                        @endif
                        <td>
                            <div class="issuer-name">{{ $issuer['name'] }}</div>
                            @if($issuer['tax_id'])<div>{{ $issuer['tax_id'] }}</div>@endif
                            @if($issuer['address'])<div class="muted">{{ $issuer['address'] }}</div>@endif
                            @if($issuer['phone'] || $issuer['email'])
                                <div class="muted">{{ collect([$issuer['phone'], $issuer['email']])->filter()->implode(' · ') }}</div>
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
            <td class="amount-cell">
                <div class="title">RECIBO</div>
                <div class="number">{{ $multiple ? 'Vendas '.$orders_label : 'Nº '.$number }}</div>
                <div class="amount-box">{{ $brl($amount) }}</div>
            </td>
        </tr>
    </table>

    <hr class="rule">

    <p class="statement">
        Recebemos de <strong>{{ $payer['name'] }}</strong>@if($payer['tax_id']), {{ $payer['tax_id'] }}@endif,
        a importância de <strong>{{ $brl($amount) }}</strong> ({{ $amount_words }}),
        @if($multiple)
            referente ao pagamento dos <strong>pedidos {{ $orders_label }}</strong>, com os itens abaixo.
        @else
            referente {{ $single && $remaining > 0 ? 'a pagamento parcial' : ($single ? 'a pagamento' : 'ao pagamento') }}
            do <strong>pedido nº {{ $quote_id }}</strong>, com os itens abaixo.
        @endif
    </p>

    @if($multiple)
        <div class="section">Pedidos</div>
        @foreach($orders as $order)
            <table class="items order">
                <tr class="order-head">
                    <td><strong>Pedido nº {{ $order['id'] }}</strong> <span class="muted">· {{ $order['date'] }}</span></td>
                    <td class="right">
                        <span class="muted">pago</span> {{ $brl($order['paid_total']) }} <span class="muted">de {{ $brl($order['final_price']) }}</span>
                    </td>
                </tr>
                @foreach($order['lines'] as $line)
                    <tr>
                        <td class="indent">{{ $line['quantity'] }}× {{ $line['description'] }}</td>
                        <td class="right">{{ $brl($line['amount']) }}</td>
                    </tr>
                @endforeach
                @if($order['more_lines'] > 0)
                    <tr><td colspan="2" class="muted indent">e mais {{ $order['more_lines'] }} {{ $order['more_lines'] === 1 ? 'item' : 'itens' }}</td></tr>
                @endif
            </table>
        @endforeach
    @else
        <div class="section">Itens do pedido</div>
        <table class="items">
            @foreach($lines as $line)
                <tr>
                    <td>{{ $line['quantity'] }}× {{ $line['description'] }}</td>
                    <td class="right">{{ $brl($line['amount']) }}</td>
                </tr>
            @endforeach
            @if($more_lines > 0)
                <tr><td colspan="2" class="muted">e mais {{ $more_lines }} {{ $more_lines === 1 ? 'item' : 'itens' }}</td></tr>
            @endif
        </table>
    @endif

    <div class="section">{{ $single ? 'Pagamento' : 'Pagamentos recebidos' }}</div>
    <table class="grid">
        <thead>
            <tr><th>Data</th>@if($multiple)<th>Pedido</th>@endif<th>Forma de pagamento</th><th class="right">Valor</th></tr>
        </thead>
        <tbody>
            @foreach($rows as $row)
                <tr>
                    <td>{{ $row['date'] }}</td>
                    @if($multiple)<td>#{{ $row['order'] }}</td>@endif
                    <td>{{ $row['method'] }}@if($row['note']) <span class="muted">· {{ $row['note'] }}</span>@endif</td>
                    <td class="right {{ $row['amount'] < 0 ? 'negative' : '' }}">{{ $row['amount'] < 0 ? '− ' : '' }}{{ $brl(abs($row['amount'])) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary">
        <tr><td class="muted">{{ $multiple ? 'Valor dos pedidos' : 'Valor do pedido' }}</td><td class="right">{{ $brl($final_price) }}</td></tr>
        <tr><td class="muted">Total pago até agora</td><td class="right">{{ $brl($paid_total) }}</td></tr>
        <tr class="strong">
            <td>{{ $remaining > 0 ? 'Saldo a pagar' : 'Situação' }}</td>
            <td class="right">
                @if($remaining > 0)
                    {{ $brl($remaining) }}
                @else
                    <span class="badge badge-ok">{{ $multiple ? 'Pedidos quitados' : 'Pedido quitado' }}</span>
                @endif
            </td>
        </tr>
    </table>

    <p class="place">Para clareza, firmamos o presente recibo.<br>{{ $place_date }}.</p>

    @if(! empty($issuer['signature']))
        <div class="signature-img"><img src="{{ $issuer['signature'] }}" alt=""></div>
    @endif
    <div class="signature{{ ! empty($issuer['signature']) ? ' signed' : '' }}">
        <strong>{{ $signer['name'] }}</strong>
        @foreach($signer['lines'] as $line)<br><span class="muted">{{ $line }}</span>@endforeach
    </div>

    <div class="footer">
        Recibo emitido em {{ $issued_at }} pelo Meu Custo Total. Este documento comprova o pagamento e não substitui a nota fiscal.
    </div>
</body>
</html>
