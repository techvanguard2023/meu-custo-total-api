<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Display;
use App\Models\Material;
use App\Models\Printer;
use App\Models\SalesChannel;
use App\Models\Setting;

class QuoteCalculatorService
{
    /**
     * Calcula o breakdown completo de custo e preço de um orçamento.
     *
     * @param  array{
     *     quantity: int,
     *     print_time_minutes?: int|null,
     *     setup_minutes?: int,
     *     postprocess_minutes?: int,
     *     extra_costs?: float,
     *     failure_rate_percent?: float|null,
     *     markup_percent?: float|null,
     *     discount_amount?: float,
     *     coupon?: Coupon|null,
     * }  $data
     * @param  array<int, array{material: Material, weight: float}>  $materialLines
     * @param  array<int, array{product: \App\Models\Product, quantity: int}>  $productLines
     */
    public function calculate(array $data, array $materialLines, ?Printer $printer, ?Setting $setting, array $productLines = [], ?SalesChannel $channel = null, ?Display $display = null): array
    {
        $quantity = max(1, (int) ($data['quantity'] ?? 1));
        $printTimeHours = ((int) ($data['print_time_minutes'] ?? 0)) / 60;
        $setupMinutes = (int) ($data['setup_minutes'] ?? 0);
        $postprocessMinutes = (int) ($data['postprocess_minutes'] ?? 0);
        $extraCosts = (float) ($data['extra_costs'] ?? 0);
        $discount = (float) ($data['discount_amount'] ?? 0);

        $failureRate = $data['failure_rate_percent'] ?? $setting?->default_failure_rate ?? 0;
        $markup = $data['markup_percent'] ?? $setting?->default_markup ?? 0;
        $electricityRate = $setting?->electricity_rate_kwh ?? 0;
        // "Pela hora de trabalho": a hora vira o custo/hora da folha (Setting::effectiveLaborRate)
        $laborRate = $setting?->effectiveLaborRate() ?? 0;
        // Imposto sobre a venda e rateio "% do faturamento" entram por dentro no preço calculado
        $taxRate = $setting?->taxRate() ?? 0.0;
        $fixedCostsPercent = $setting?->fixedCostsPercent() ?? 0.0;
        $priceDivisor = $setting?->priceDivisor() ?? 1.0;

        // Cada material consumido (principal + insumos extras) soma ao custo,
        // multiplicado pela quantidade do pedido (mesma fórmula para todos).
        //
        // Material vendido direto ao cliente (tem preço de venda no cadastro): o custo continua no custo do pedido,
        // mas o cliente paga o preço de venda — sem markup e sem taxa de falha em cima dele.
        $materialLinesOut = [];
        $materialCost = 0.0;
        $soldMaterialsCost = 0.0;
        $soldMaterialsTotal = 0.0;
        // Acabamento e embalagem (caixa, sacola, argola, tinta): só vão na peça boa, então ficam fora da taxa de falha
        $finishingCost = 0.0;
        $finishingNoFailureCost = 0.0;
        foreach ($materialLines as $line) {
            $material = $line['material'];
            $weight = (float) $line['weight'];
            $lineCost = $weight * (float) $material->cost_per_g * $quantity;
            $materialCost += $lineCost;
            $sold = $material->isSoldDirectly();
            $finishing = $material->isFinishing();
            if ($finishing) {
                $finishingCost += $lineCost;
                if (! $sold) {
                    $finishingNoFailureCost += $lineCost;
                }
            }
            $linePrice = $sold ? round($weight * (float) $material->sale_price_per_unit * $quantity, 2) : null;
            if ($sold) {
                $soldMaterialsCost += $lineCost;
                $soldMaterialsTotal += $linePrice;
            }
            $materialLinesOut[] = [
                'material_id' => $material->id,
                'name' => $material->name,
                'weight' => $weight,
                'unit_cost' => (float) $material->cost_per_g,
                'line_total' => round($lineCost, 2),
                // Preço de venda por g/un e o total da linha (null = material consumido, entra no custo + markup)
                'unit_price' => $sold ? (float) $material->sale_price_per_unit : null,
                'line_price' => $linePrice,
                'finishing' => $finishing,
            ];
        }

        $energyCost = $printer
            ? ((float) $printer->power_watts / 1000) * $printTimeHours * (float) $electricityRate * $quantity
            : 0;

        $depreciationCost = 0;
        if ($printer && $printer->lifespan_hours > 0) {
            $depreciationCost = ((float) $printer->purchase_price / $printer->lifespan_hours) * $printTimeHours * $quantity;
            $depreciationCost += $depreciationCost * ((float) $printer->maintenance_percent / 100);
        }

        // setup é feito uma vez por pedido; postprocess é por peça
        $setupCost = ($setupMinutes / 60) * (float) $laborRate;
        $postprocessCost = ($postprocessMinutes / 60) * (float) $laborRate * $quantity;
        $laborCost = $setupCost + $postprocessCost;

        $subtotalCost = $materialCost + $energyCost + $depreciationCost + $laborCost + $extraCosts;

        // Material vendido como está não leva taxa de falha
        // nem acabamento/embalagem
        $failureCost = ($subtotalCost - $soldMaterialsCost - $finishingNoFailureCost) * ((float) $failureRate / 100);

        $totalCost = $subtotalCost + $failureCost;

        // Produtos prontos: sem taxa de falha (já foram produzidos).
        // Preço unitário = sale_price quando definido; senão custo + markup do orçamento.
        //
        // Preço por volume (Pro): faixa por quantidade do produto + desconto por valor do pedido.
        // Fica de fora das vendas de expositor (preço fixo combinado com a loja parceira).
        $volumeActive = $display === null
            && $productLines !== []
            && (bool) ($productLines[0]['product']->company?->isPro());

        // Variações do mesmo produto somam quantidade pra atingir a faixa.
        $quantityByProduct = [];
        foreach ($productLines as $line) {
            $id = $line['product']->id;
            $quantityByProduct[$id] = ($quantityByProduct[$id] ?? 0) + max(1, (int) $line['quantity']);
        }

        $pricedLines = [];
        // Opções "uma vez no pedido" (ex: criação da arte): uma vez por produto, mesmo em várias linhas (cores)
        $fees = [];
        foreach ($productLines as $line) {
            $product = $line['product'];
            $variation = $line['variation'] ?? null;
            $lineQty = max(1, (int) $line['quantity']);

            // Opções (acabamento, embalagem...): as "cada unidade" somam ao preço e ao custo de cada unidade; as
            // "uma vez no pedido" viram uma linha própria (fora das vendas de expositor, que têm preço fixo)
            $options = $line['options'] ?? [];
            $optionsPrice = OptionPicker::priceDelta($options);
            if ($display === null) {
                foreach (OptionPicker::orderOptions($options) as $option) {
                    $fees[$product->id.':'.$option['id']] ??= ['product' => $product, 'option' => $option];
                }
            }

            // Preço e custo saem da variação quando houver; em branco lá, herdam do produto.
            $unitCost = ($variation ? $variation->effectiveCost($product) : (float) $product->cost) + OptionPicker::costDelta($options);
            $definedPrice = $variation ? $variation->effectivePrice($product) : ($product->sale_price !== null ? (float) $product->sale_price : null);
            $basePrice = $definedPrice ?? round($unitCost * (1 + ((float) $markup / 100)) / $priceDivisor, 2);

            // Desconto é sempre do produto (nunca da variação) e vale mesmo quando a
            // variação tem preço próprio — mesmo critério do catálogo público. Sem isso,
            // Caixa, pedido externo (WhatsApp) e conferência de expositor cobravam o
            // preço cheio mesmo com promoção ativa no catálogo.
            $inPromotion = $product->discount_percent !== null;
            $unitPrice = $inPromotion
                ? round($basePrice * (1 - (float) $product->discount_percent / 100), 2)
                : $basePrice;

            // Faixa por quantidade e promoção não se somam: vale o menor preço.
            $volumeApplied = false;
            if ($volumeActive) {
                $tier = VolumePricing::productTier($product->price_tiers, $quantityByProduct[$product->id]);
                if ($tier) {
                    $tierPrice = VolumePricing::tierUnitPrice($tier, $basePrice);
                    if ($tierPrice < $unitPrice) {
                        $unitPrice = $tierPrice;
                        $volumeApplied = true;
                    }
                }
            }

            // As opções entram depois da faixa/promoção (não levam desconto de faixa) e antes do desconto do pedido
            $unitPrice = round($unitPrice + $optionsPrice, 2);

            $pricedLines[] = compact('product', 'variation', 'lineQty', 'unitCost', 'basePrice', 'unitPrice', 'inPromotion', 'volumeApplied', 'options', 'optionsPrice');
        }

        // Desconto por valor do pedido: o limite conta o total dos produtos (já com os preços por
        // quantidade), mas o desconto só incide nos itens que não estão em promoção.
        $orderDiscountPercent = 0.0;
        $orderDiscountMinTotal = null;
        if ($volumeActive) {
            $subtotal = collect($pricedLines)->sum(fn ($l) => $l['unitPrice'] * $l['lineQty'])
                + collect($fees)->sum(fn ($f) => round((float) $f['option']['price_delta'], 2));
            $orderTier = VolumePricing::orderTier($setting?->order_discount_tiers, $subtotal);
            if ($orderTier) {
                $orderDiscountPercent = (float) $orderTier['percent'];
                $orderDiscountMinTotal = (float) $orderTier['min_total'];
            }
        }

        $productLinesOut = [];
        $productsCost = 0.0;
        $productsTotal = 0.0;
        $orderDiscountAmount = 0.0;
        foreach ($pricedLines as $l) {
            $unitPrice = $l['unitPrice'];
            $orderDiscounted = false;
            if ($orderDiscountPercent > 0 && ! $l['inPromotion']) {
                $unitPrice = round($unitPrice * (1 - $orderDiscountPercent / 100), 2);
                $orderDiscounted = $unitPrice < $l['unitPrice'];
                $orderDiscountAmount += ($l['unitPrice'] - $unitPrice) * $l['lineQty'];
            }

            $lineCost = $l['unitCost'] * $l['lineQty'];
            $lineTotal = $unitPrice * $l['lineQty'];
            $productsCost += $lineCost;
            $productsTotal += $lineTotal;
            $productLinesOut[] = [
                'product_id' => $l['product']->id,
                'product_variation_id' => $l['variation']?->id,
                // Produto vendido por pacote leva "pacote com 10" no nome, e as opções escolhidas ("Acabamento: Fosco"),
                // pra o pedido, o PDF e as mensagens dizerem exatamente o que foi vendido
                'name' => ($l['variation'] ? "{$l['product']->name} ({$l['variation']->display_name})" : $l['product']->name)
                    .($l['product']->sale_unit_label ? " — {$l['product']->sale_unit_label}" : '')
                    .(OptionPicker::text($l['options']) !== '' ? ' — '.OptionPicker::text($l['options']) : ''),
                'options' => $l['options'],
                'quantity' => $l['lineQty'],
                // Pedido mínimo do produto (as variações somam) — as telas avisam quando a venda fica abaixo
                'min_quantity' => $l['product']->minimumQuantity(),
                'product_quantity' => $quantityByProduct[$l['product']->id],
                'unit_cost' => round($l['unitCost'], 2),
                'unit_price' => round($unitPrice, 2),
                // Preço sem nenhuma regra de volume (só a promoção do produto, se houver) — pra a tela mostrar o desconto
                'regular_unit_price' => round(($l['inPromotion'] ? $l['basePrice'] * (1 - (float) $l['product']->discount_percent / 100) : $l['basePrice']) + $l['optionsPrice'], 2),
                'volume_applied' => $l['volumeApplied'] || $orderDiscounted,
                'line_cost' => round($lineCost, 2),
                'line_total' => round($lineTotal, 2),
                'stock_quantity' => (int) ($l['variation'] ? $l['variation']->stock_quantity : $l['product']->stock_quantity),
            ];
        }

        // Taxas "uma vez no pedido": sem faixa por quantidade, mas com o desconto por valor do pedido
        $feeLinesOut = [];
        foreach ($fees as $fee) {
            $regular = round((float) $fee['option']['price_delta'], 2);
            $price = $orderDiscountPercent > 0 ? round($regular * (1 - $orderDiscountPercent / 100), 2) : $regular;
            $orderDiscountAmount += $regular - $price;
            $cost = round((float) $fee['option']['cost_delta'], 2);
            $productsCost += $cost;
            $productsTotal += $price;
            $feeLinesOut[] = [
                'product_id' => $fee['product']->id,
                'option' => $fee['option'],
                'name' => "{$fee['option']['name']} ({$fee['product']->name})",
                'quantity' => 1,
                'unit_cost' => $cost,
                'unit_price' => $price,
                'regular_unit_price' => $regular,
                'volume_applied' => $price < $regular,
                'line_cost' => $cost,
                'line_total' => $price,
            ];
        }

        // Atingiu a faixa mas todos os itens estavam em promoção: nenhum desconto de pedido foi dado.
        if ($orderDiscountAmount <= 0) {
            $orderDiscountPercent = 0.0;
            $orderDiscountMinTotal = null;
        }

        // Desconto aplicado após o markup, sobre o total combinado.
        // O material vendido direto sai da base do markup e entra pelo preço de venda dele
        $printPrice = ($totalCost - $soldMaterialsCost) * (1 + ((float) $markup / 100)) / $priceDivisor + $soldMaterialsTotal;

        // Rateio "por pedido": folha (+ imposto fixo) ÷ pedidos por mês, somado ao total do pedido (não ao preço
        // unitário). Fica de fora da ficha técnica do produto (preço de uma unidade) e das vendas de expositor.
        $orderFixedCost = 0.0;
        $orderFixedCharge = 0.0;
        if ($setting && $display === null && ($data['include_order_fixed_costs'] ?? true) && ($totalCost > 0 || $productLines !== [])) {
            $orderFixedCost = $setting->fixedCostPerOrder();
            // O imposto sobre a venda também incide sobre esse valor
            $orderFixedCharge = $orderFixedCost / (1 - min(Setting::MAX_INSIDE_PERCENT, $taxRate) / 100);
        }

        $finalPrice = max(0, $printPrice + $productsTotal + $orderFixedCharge - $discount);

        // Cupom (Pro, um por pedido): as regras de uso já foram conferidas por quem chama; aqui sai o valor.
        // Item com desconto (promoção ou preço por quantidade) só entra se o cupom permitir. Fora de
        // marketplace e expositor.
        $coupon = $data['coupon'] ?? null;
        $couponAmount = 0.0;
        $couponNote = null;
        if ($coupon instanceof Coupon) {
            if ($channel !== null || $display !== null) {
                $couponNote = 'Cupom não vale para vendas em marketplace ou expositor.';
            } else {
                [$couponAmount, $couponNote] = $coupon->discountFor(
                    [
                        ...array_map(fn ($l, $out) => [
                            'product' => $l['product'],
                            'line_total' => $out['line_total'],
                            'discounted' => $l['inPromotion'] || $out['volume_applied'],
                        ], $pricedLines, $productLinesOut),
                        // Taxa "uma vez no pedido" conta como do produto dela
                        ...array_map(fn ($fee, $out) => [
                            'product' => $fee['product'],
                            'line_total' => $out['line_total'],
                            'discounted' => $out['volume_applied'],
                        ], array_values($fees), $feeLinesOut),
                    ],
                    $printPrice,
                );
                $couponAmount = round(min($couponAmount, $finalPrice), 2);
                $finalPrice = max(0, $finalPrice - $couponAmount);
            }
        }

        if ($setting && $finalPrice < (float) $setting->minimum_order_price) {
            $finalPrice = (float) $setting->minimum_order_price;
        }

        // Cashback do cliente (Pro): $data['cashback_amount'] é o saldo que ele quer usar. Cobre até X% do
        // pedido e não vale para item já com desconto (promoção ou preço por quantidade) — "não soma".
        // Fora de marketplace e expositor. O saldo em si é conferido por quem chama.
        $cashbackRequested = max(0, (float) ($data['cashback_amount'] ?? 0));
        $cashbackApplied = 0.0;
        $cashbackMax = 0.0;
        if ($cashbackRequested > 0 && $channel === null && $display === null) {
            // Itens em promoção ou com desconto por quantidade/pedido não entram na base
            $discountedLinesTotal = 0.0;
            foreach ($pricedLines as $i => $l) {
                if ($l['inPromotion'] || $productLinesOut[$i]['volume_applied']) {
                    $discountedLinesTotal += $productLinesOut[$i]['line_total'];
                }
            }
            foreach ($feeLinesOut as $out) {
                if ($out['volume_applied']) {
                    $discountedLinesTotal += $out['line_total'];
                }
            }
            $eligible = max(0, $finalPrice - $discountedLinesTotal);
            $cashbackMax = round($eligible * (float) ($setting?->cashback_max_redeem_percent ?? 30) / 100, 2);
            $cashbackApplied = round(min($cashbackRequested, $cashbackMax), 2);
            $finalPrice = max(0, $finalPrice - $cashbackApplied);
        }

        // Vendendo por um canal (Mercado Livre, Shopee...) que desconta comissão +
        // taxa fixa do valor recebido: o preço de tabela sobe o suficiente pra sobrar,
        // líquido, o mesmo que uma venda direta — a margem não muda, só o preço exibido.
        // Imposto e custos fixos de cada venda, sobre o que a loja fatura (antes da taxa do canal): saem do lucro
        $taxAmount = round($finalPrice * $taxRate / 100, 2);
        $fixedCostsAmount = round($finalPrice * $fixedCostsPercent / 100 + $orderFixedCost, 2);

        $channelFeeAmount = 0.0;
        if ($channel) {
            $commissionPercent = min(99.99, max(0, (float) $channel->commission_percent));
            $fixedFee = max(0, (float) $channel->fixed_fee);
            $priceWithChannel = ($finalPrice + $fixedFee) / (1 - $commissionPercent / 100);
            $channelFeeAmount = round($priceWithChannel - $finalPrice, 2);
            $finalPrice = round($priceWithChannel, 2);
        }

        // Venda apurada num expositor em consignação: o preço ao consumidor é fixo
        // (não sobe pra compensar, diferente do canal de marketplace) — a comissão do
        // parceiro só sai do seu lucro.
        $displayCommissionAmount = 0.0;
        if ($display) {
            $commissionPercent = min(99.99, max(0, (float) $display->commission_percent));
            $displayCommissionAmount = round($finalPrice * $commissionPercent / 100, 2);
        }

        // Embalagem do pedido (sacola, caixa de envio...): uma vez por pedido, só no custo — o preço que o cliente vê
        // (catálogo, Caixa, bot) não muda. Fica de fora da ficha do produto e das vendas de expositor.
        $orderPackaging = [];
        $orderPackagingCost = 0.0;
        if ($setting && $display === null && ($data['include_order_packaging'] ?? true) && ($totalCost > 0 || $productLines !== [])) {
            foreach ($setting->orderPackagingLines() as $line) {
                $lineCost = round($line['quantity'] * (float) $line['material']->cost_per_g, 2);
                $orderPackagingCost += $lineCost;
                $orderPackaging[] = [
                    'material_id' => $line['material']->id,
                    'name' => $line['material']->name,
                    'quantity' => $line['quantity'],
                    'unit_cost' => (float) $line['material']->cost_per_g,
                    'line_total' => $lineCost,
                ];
            }
        }

        $grandTotalCost = $totalCost + $productsCost + $orderPackagingCost;

        $unitPrice = $finalPrice / $quantity;
        // Lucro é sobre o que fica depois da taxa do canal e da comissão do expositor.
        // Imposto e rateio dos custos fixos (folha) também saem do lucro.
        $profitAmount = ($finalPrice - $channelFeeAmount) - $grandTotalCost - $displayCommissionAmount - $taxAmount - $fixedCostsAmount;

        return [
            'material_cost' => round($materialCost, 2),
            'materials' => $materialLinesOut,
            'finishing_cost' => round($finishingCost, 2),
            'order_packaging' => $orderPackaging,
            'order_packaging_cost' => round($orderPackagingCost, 2),
            'sold_materials_cost' => round($soldMaterialsCost, 2),
            'sold_materials_total' => round($soldMaterialsTotal, 2),
            'energy_cost' => round($energyCost, 2),
            'depreciation_cost' => round($depreciationCost, 2),
            'labor_cost' => round($laborCost, 2),
            'extra_costs' => round($extraCosts, 2),
            'subtotal_cost' => round($subtotalCost, 2),
            'failure_rate_percent' => round((float) $failureRate, 2),
            'failure_cost' => round($failureCost, 2),
            'print_total_cost' => round($totalCost, 2),
            'products' => $productLinesOut,
            // Opções cobradas uma vez no pedido (ex: criação da arte): já somadas em products_total/products_cost
            'fees' => $feeLinesOut,
            'products_cost' => round($productsCost, 2),
            'products_total' => round($productsTotal, 2),
            // Desconto por valor do pedido (Pro): % da faixa atingida e quanto saiu do total
            'order_discount_percent' => round($orderDiscountPercent, 2),
            'order_discount_min_total' => $orderDiscountMinTotal,
            'order_discount_amount' => round($orderDiscountAmount, 2),
            'total_cost' => round($grandTotalCost, 2),
            'discount_amount' => round($discount, 2),
            'cashback_amount' => round($cashbackApplied, 2),
            'coupon_id' => $couponAmount > 0 ? $coupon->id : null,
            'coupon_code' => $couponAmount > 0 ? $coupon->code : null,
            'coupon_amount' => $couponAmount,
            // Cupom informado que não deu desconto neste pedido: o motivo (pedido mínimo, só itens em promoção...)
            'coupon_note' => $couponNote,
            // Teto do cashback neste pedido (X% do que não está em promoção) — a tela mostra "até R$ ..."
            'cashback_max' => round($cashbackMax, 2),
            'markup_percent' => round((float) $markup, 2),
            'final_price' => round($finalPrice, 2),
            'quantity' => $quantity,
            'unit_price' => round($unitPrice, 2),
            'profit_amount' => round($profitAmount, 2),
            'sales_channel_id' => $channel?->id,
            'sales_channel_name' => $channel?->name,
            'channel_fee_amount' => round($channelFeeAmount, 2),
            'display_id' => $display?->id,
            'display_commission_amount' => round($displayCommissionAmount, 2),
            // Funcionários e impostos (Parâmetros de Precificação)
            'tax_percent' => round($taxRate, 2),
            'tax_amount' => $taxAmount,
            'fixed_costs_mode' => $setting?->fixedCostsMode() ?? Setting::FIXED_COSTS_NONE,
            'fixed_costs_percent' => round($fixedCostsPercent, 2),
            'order_fixed_cost' => round($orderFixedCharge, 2),
            'fixed_costs_amount' => $fixedCostsAmount,
        ];
    }
}
