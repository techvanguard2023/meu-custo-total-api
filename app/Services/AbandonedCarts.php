<?php

namespace App\Services;

use App\Models\CatalogCart;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductOption;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Carrinho abandonado: o catálogo guarda o carrinho enquanto o cliente escolhe (com o telefone quando ele está logado
 * em "Meus pedidos" ou digitou o WhatsApp no carrinho). Quem não envia o pedido aparece em Vendas → Carrinhos
 * abandonados e pode receber um lembrete pelo WhatsApp da loja, com o link que abre o mesmo carrinho.
 */
class AbandonedCarts
{
    public const MAX_LINES = 60;

    public const PLACEHOLDERS = [
        '{cliente}' => 'Primeiro nome do cliente',
        '{loja}' => 'Nome da sua empresa',
        '{itens}' => 'Itens do carrinho (sozinho numa linha vira lista)',
        '{total}' => 'Valor do carrinho',
        '{link}' => 'Link que abre o catálogo com o mesmo carrinho',
    ];

    public const DEFAULT_MESSAGE = "Olá, {cliente}!\nVi que você deixou alguns itens no carrinho da {loja}:\n{itens}\n\nTotal: {total}\nPara finalizar, é só abrir o link e enviar o pedido:\n{link}\n\nFicou alguma dúvida? É só responder aqui.";

    public function __construct(private WhatsAppMessenger $messenger) {}

    /** Lembrete ligado, horas de espera e o texto (o padrão quando a loja não escreveu um). */
    public static function settingsFor(Company $company): array
    {
        $setting = $company->setting;
        $message = trim((string) ($setting?->abandoned_cart_message ?? ''));

        return [
            'enabled' => (bool) ($setting?->abandoned_cart_reminder ?? false),
            'hours' => (int) ($setting?->abandoned_cart_hours ?: 2),
            'message' => $message !== '' ? $message : self::DEFAULT_MESSAGE,
            'default_message' => self::DEFAULT_MESSAGE,
            'placeholders' => self::PLACEHOLDERS,
        ];
    }

    /** O lembrete automático pode rodar: Pro, WhatsApp da loja conectado e a loja ligou. */
    public static function autoReminderOn(Company $company): bool
    {
        return $company->isPro() && (bool) $company->whatsapp_session_name && self::settingsFor($company)['enabled'];
    }

    /**
     * Grava o carrinho como está agora. Carrinho vazio apaga o registro (o cliente limpou). Linhas de produtos que
     * não estão mais no catálogo são descartadas. Carrinho já enviado não volta: o catálogo troca de chave ao enviar.
     *
     * @param  array<int, array{product_id:int, variation_id?:int|null, option_ids?:array, quantity:int, unit_price?:float}>  $lines
     */
    public function sync(Company $company, string $key, array $lines, ?int $customerId, ?string $phone, ?string $name): ?CatalogCart
    {
        $cart = CatalogCart::where('company_id', $company->id)->where('cart_key', $key)->first();
        if ($cart && $cart->status === CatalogCart::STATUS_SENT) {
            return $cart;
        }

        $items = $this->snapshot($company, $lines);
        if ($items === []) {
            $cart?->delete();

            return null;
        }

        $phone = $phone !== null ? Str::limit(preg_replace('/[^\d+()\s-]/', '', $phone), 20, '') : null;
        $phoneDigits = preg_replace('/\D/', '', (string) $phone);
        // Digitou o WhatsApp e já é cliente da loja: liga ao cadastro (o nome e o telefone vêm de lá)
        if (! $customerId && strlen($phoneDigits) >= 10) {
            $phoneKey = Customer::phoneKey($phone);
            $customerId = $company->customers()->whereNotNull('phone')->get(['id', 'phone'])
                ->first(fn (Customer $c) => Customer::phoneKey($c->phone) === $phoneKey)?->id;
        }

        $cart ??= new CatalogCart(['company_id' => $company->id, 'cart_key' => $key]);
        $cart->fill([
            'items' => $items,
            'item_count' => array_sum(array_column($items, 'quantity')),
            'total' => round(array_sum(array_map(fn ($i) => $i['unit_price'] * $i['quantity'], $items)), 2),
            'last_activity_at' => now(),
        ]);
        if ($customerId) {
            $cart->customer_id = $customerId;
        }
        if ($phone !== null) {
            $cart->phone = strlen($phoneDigits) >= 10 ? $phone : null;
        }
        if ($name !== null) {
            $cart->name = Str::limit(trim(strip_tags($name)), 60, '') ?: null;
        }
        $cart->save();

        return $cart;
    }

    /** O cliente tocou em "Enviar pedido pelo WhatsApp". */
    public function markSent(Company $company, string $key): void
    {
        CatalogCart::where('company_id', $company->id)
            ->where('cart_key', $key)
            ->where('status', CatalogCart::STATUS_ACTIVE)
            ->update(['status' => CatalogCart::STATUS_SENT, 'sent_at' => now(), 'updated_at' => now()]);
    }

    /** Linhas pra montar o carrinho de novo (link do lembrete aberto em outro navegador). */
    public function restoreLines(Company $company, string $key): ?array
    {
        $cart = CatalogCart::where('company_id', $company->id)->where('cart_key', $key)->first();
        if (! $cart) {
            return null;
        }

        return array_map(fn ($i) => [
            'product_id' => (int) $i['product_id'],
            'variation_id' => $i['variation_id'] ?? null,
            'option_ids' => array_values(array_map('intval', $i['option_ids'] ?? [])),
            'quantity' => (int) $i['quantity'],
        ], $cart->items ?? []);
    }

    public function link(CatalogCart $cart): string
    {
        return $cart->company->catalogUrl().'?carrinho='.urlencode($cart->cart_key);
    }

    public function message(CatalogCart $cart): string
    {
        $company = $cart->company;
        $template = self::settingsFor($company)['message'];
        $firstName = trim(explode(' ', trim((string) $cart->contactName()))[0] ?? '');
        $bullets = collect($cart->items)->map(fn ($i) => '• '.self::itemLabel($i))->implode("\n");
        $inline = collect($cart->items)->map(fn ($i) => self::itemLabel($i))->implode(', ');

        // {itens} sozinho na linha vira lista; no meio da frase, separado por vírgula
        $text = preg_replace('/^[ \t]*\{itens\}[ \t]*$/m', str_replace(['\\', '$'], ['\\\\', '\$'], $bullets), $template);
        $text = strtr($text, [
            '{cliente}' => $firstName,
            '{loja}' => $company->name,
            '{itens}' => $inline,
            '{total}' => self::brl((float) $cart->total),
            '{link}' => $this->link($cart),
        ]);
        // "Olá, !" quando não sabemos o nome
        $text = preg_replace('/,\s*!/u', '!', $text);

        return trim($text);
    }

    /** wa.me com a mensagem pronta (a loja manda do próprio celular). */
    public function whatsappUrl(CatalogCart $cart): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $cart->contactPhone());
        if (strlen($digits) < 10) {
            return null;
        }
        if (strlen($digits) <= 11) {
            $digits = '55'.$digits;
        }

        return 'https://wa.me/'.$digits.'?text='.rawurlencode($this->message($cart));
    }

    /**
     * Manda o lembrete pelo WhatsApp conectado da loja.
     *
     * @return array{sent: bool, reason: string|null}
     */
    public function remind(CatalogCart $cart, string $by): array
    {
        $result = $this->messenger->deliver($cart->company, $cart->contactPhone(), $this->message($cart));
        if ($result['sent']) {
            $cart->forceFill(['reminded_at' => now(), 'reminded_by' => $by])->save();
        }

        return ['sent' => $result['sent'], 'reason' => $result['reason']];
    }

    /** O cliente enviou outro pedido depois de largar este carrinho (não faz sentido lembrar). */
    public function boughtAfter(CatalogCart $cart): bool
    {
        $query = CatalogCart::where('company_id', $cart->company_id)
            ->where('id', '!=', $cart->id)
            ->where('status', CatalogCart::STATUS_SENT)
            ->where('sent_at', '>=', $cart->last_activity_at);

        if ($cart->customer_id) {
            if ((clone $query)->where('customer_id', $cart->customer_id)->exists()) {
                return true;
            }
            if ($cart->customer?->quotes()->where('created_at', '>=', $cart->last_activity_at)->exists()) {
                return true;
            }
        }
        $phoneKey = Customer::phoneKey($cart->contactPhone());

        return $phoneKey !== null && $query->whereNotNull('phone')->get(['id', 'phone'])
            ->contains(fn (CatalogCart $c) => Customer::phoneKey($c->phone) === $phoneKey);
    }

    public function payload(CatalogCart $cart): array
    {
        $abandoned = $cart->status === CatalogCart::STATUS_ACTIVE
            && $cart->last_activity_at->lte(now()->subMinutes(CatalogCart::ABANDON_MINUTES));

        return [
            'id' => $cart->id,
            'status' => $cart->status === CatalogCart::STATUS_SENT ? ($cart->isRecovered() ? 'recovered' : 'sent') : ($abandoned ? 'abandoned' : 'active'),
            'customer_id' => $cart->customer_id,
            'name' => $cart->contactName(),
            'phone' => $cart->contactPhone(),
            'items' => array_map(fn ($i) => [
                'product_id' => (int) $i['product_id'],
                'label' => self::itemLabel($i),
                'quantity' => (int) $i['quantity'],
                'unit_price' => (float) $i['unit_price'],
            ], $cart->items ?? []),
            'item_count' => $cart->item_count,
            'total' => (float) $cart->total,
            'last_activity_at' => $cart->last_activity_at?->toIso8601String(),
            'sent_at' => $cart->sent_at?->toIso8601String(),
            'reminded_at' => $cart->wasReminded() ? $cart->reminded_at->toIso8601String() : null,
            'reminded_by' => $cart->wasReminded() ? $cart->reminded_by : null,
            'whatsapp_url' => $cart->status === CatalogCart::STATUS_ACTIVE ? $this->whatsappUrl($cart) : null,
        ];
    }

    /** "2x Chaveiro (Azul) + Argola" */
    public static function itemLabel(array $item): string
    {
        $label = ((int) $item['quantity']).'x '.$item['name'];
        if (! empty($item['variation'])) {
            $label .= ' ('.$item['variation'].')';
        }
        if (! empty($item['options'])) {
            $label .= ' + '.implode(', ', $item['options']);
        }

        return $label;
    }

    public static function brl(float $value): string
    {
        return 'R$ '.number_format($value, 2, ',', '.');
    }

    /** Linhas do navegador → itens com nome, variação e opções conferidos no banco (só produtos do catálogo). */
    private function snapshot(Company $company, array $lines): array
    {
        $lines = array_slice($lines, 0, self::MAX_LINES);
        $productIds = collect($lines)->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values();
        if ($productIds->isEmpty()) {
            return [];
        }

        /** @var Collection<int, Product> $products */
        $products = Product::where('company_id', $company->id)
            ->whereIn('id', $productIds)
            ->where('active', true)
            ->where('show_in_catalog', true)
            ->with(['variations', 'optionGroups.options'])
            ->get()
            ->keyBy('id');

        $items = [];
        foreach ($lines as $line) {
            $product = $products->get((int) ($line['product_id'] ?? 0));
            $quantity = (int) ($line['quantity'] ?? 0);
            if (! $product || $quantity < 1) {
                continue;
            }
            $variationId = isset($line['variation_id']) ? (int) $line['variation_id'] : null;
            $variation = $variationId ? $product->variations->firstWhere('id', $variationId) : null;
            if ($variationId && ! $variation) {
                continue;
            }
            /** @var Collection<int, ProductOption> $options */
            $options = $product->optionGroups->flatMap->options->keyBy('id');
            $optionIds = collect($line['option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn ($id) => $options->has($id))->unique()->sort()->values()->all();

            $items[] = [
                'product_id' => $product->id,
                'variation_id' => $variation?->id,
                'option_ids' => $optionIds,
                'quantity' => min($quantity, 9999),
                'name' => Str::limit($product->name, 80, ''),
                'variation' => $variation ? Str::limit((string) $variation->display_name, 60, '') : null,
                'options' => array_map(fn ($id) => Str::limit((string) $options->get($id)->name, 40, ''), $optionIds),
                // Preço que o cliente viu no carrinho (com promoções e regras de volume) — só pra mostrar
                'unit_price' => round(max(0, min((float) ($line['unit_price'] ?? 0), 999999)), 2),
            ];
        }

        return $items;
    }
}
