<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Escolha das opções (grades) de um produto numa venda: confere o que veio (por id, ou por nome quando é o bot
 * do WhatsApp), exige as grades obrigatórias, não deixa escolher mais de uma opção numa grade "só uma" e devolve
 * a foto das opções — é o que fica guardado no item do pedido (nome e valores do momento da venda).
 */
class OptionPicker
{
    /**
     * @param  array<int, int|string>  $ids     ids de ProductOption
     * @param  array<int, string>  $labels      nomes: "Fosco" ou "Acabamento: Fosco" (sem acento, sem diferenciar maiúscula)
     * @return array<int, array{id: int, group: string, name: string, price_delta: float, cost_delta: float, charge: string}>
     *
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException 422 com o que falta (o bot lê a mensagem)
     */
    public static function resolve(Product $product, array $ids = [], array $labels = []): array
    {
        $groups = self::groups($product);

        if ($groups->isEmpty()) {
            // Produto sem grades: o que vier de opções é ignorado (o bot às vezes manda por engano)
            return [];
        }

        $chosen = collect();
        foreach ($ids as $id) {
            $option = $groups->flatMap->options->firstWhere('id', (int) $id);
            abort_unless($option, 422, "Opção inválida para o produto \"{$product->name}\". ".self::available($groups));
            $chosen->put($option->id, $option);
        }
        foreach ($labels as $label) {
            $option = self::byLabel($groups, (string) $label);
            abort_unless($option, 422, "Opção \"{$label}\" não existe em \"{$product->name}\". ".self::available($groups));
            $chosen->put($option->id, $option);
        }

        $snapshot = [];
        foreach ($groups as $group) {
            $picked = $chosen->filter(fn (ProductOption $o) => $o->product_option_group_id === $group->id)->values();

            abort_if($group->type === ProductOptionGroup::SINGLE && $picked->count() > 1, 422, "Escolha só uma opção de \"{$group->name}\" em \"{$product->name}\".");
            abort_if(
                $group->required && $picked->isEmpty(),
                422,
                "Escolha uma opção de \"{$group->name}\" para o produto \"{$product->name}\". Opções: ".$group->options->map(fn ($o) => $o->name)->implode(', ').'.'
            );

            foreach ($picked as $option) {
                $snapshot[] = [
                    'id' => $option->id,
                    'group' => $group->name,
                    'name' => $option->name,
                    'price_delta' => (float) $option->price_delta,
                    'cost_delta' => (float) $option->cost_delta,
                    'charge' => $option->charge ?: ProductOption::CHARGE_UNIT,
                ];
            }
        }

        return $snapshot;
    }

    /** Soma do que as opções "cada unidade" acrescentam por unidade (as "uma vez no pedido" ficam de fora). */
    public static function priceDelta(array $snapshot): float
    {
        return round(array_sum(array_column(self::unitOptions($snapshot), 'price_delta')), 2);
    }

    public static function costDelta(array $snapshot): float
    {
        return round(array_sum(array_column(self::unitOptions($snapshot), 'cost_delta')), 2);
    }

    /** Opções que somam a cada unidade (foto antiga, sem "charge", conta como unidade). */
    public static function unitOptions(array $snapshot): array
    {
        return array_values(array_filter($snapshot, fn ($o) => ($o['charge'] ?? ProductOption::CHARGE_UNIT) !== ProductOption::CHARGE_ORDER));
    }

    /** Opções cobradas uma vez no pedido (ex: criação da arte): viram uma linha própria (QuoteItem::TYPE_FEE). */
    public static function orderOptions(array $snapshot): array
    {
        return array_values(array_filter($snapshot, fn ($o) => ($o['charge'] ?? ProductOption::CHARGE_UNIT) === ProductOption::CHARGE_ORDER));
    }

    /**
     * "Acabamento: Fosco · Extras: Laço, Cartão" — o texto que vai no nome do item (pedido, PDF, mensagens). As opções
     * "uma vez no pedido" ficam de fora: aparecem na linha delas.
     */
    public static function text(array $snapshot): string
    {
        return collect(self::unitOptions($snapshot))
            ->groupBy('group')
            ->map(fn ($rows, $group) => $group.': '.$rows->pluck('name')->implode(', '))
            ->implode(' · ');
    }

    /** Opção ativa do produto com este nome ("Redondos" ou "MODELO: Redondos"), ou null. */
    public static function findByLabel(Product $product, string $label): ?ProductOption
    {
        return self::byLabel(self::groups($product), $label);
    }

    /**
     * O bot às vezes manda uma opção como se fosse variação (produto sem variações, "Redondos" do "MODELO" em
     * variation_label). Se o nome bate com uma opção e a grade dela ainda está sem escolha, entra como opção.
     *
     * @return array<int, int|string>  os ids de opção, com a dela no fim quando couber
     */
    public static function withVariationLabel(Product $product, array $ids, array $labels, string $variationLabel): array
    {
        $variationLabel = trim($variationLabel);
        $option = $variationLabel === '' ? null : self::findByLabel($product, $variationLabel);
        if (! $option) {
            return $ids;
        }

        $all = self::groups($product)->flatMap->options;
        $taken = collect($ids)->map(fn ($id) => $all->firstWhere('id', (int) $id))
            ->concat(collect($labels)->map(fn ($label) => self::findByLabel($product, (string) $label)))
            ->filter()
            ->contains(fn (ProductOption $o) => $o->product_option_group_id === $option->product_option_group_id);

        return $taken ? $ids : [...$ids, $option->id];
    }

    /** @return Collection<int, ProductOptionGroup> grades do produto, só com as opções ativas */
    private static function groups(Product $product): Collection
    {
        $groups = $product->relationLoaded('optionGroups') ? $product->optionGroups : $product->optionGroups()->with('options')->get();

        return $groups->each(fn (ProductOptionGroup $g) => $g->setRelation('options', $g->options->where('active', true)->values()));
    }

    private static function byLabel(Collection $groups, string $label): ?ProductOption
    {
        $normalize = fn (string $v) => mb_strtolower(trim(Str::ascii($v)));
        $wanted = $normalize($label);

        foreach ($groups as $group) {
            foreach ($group->options as $option) {
                $name = $normalize($option->name);
                $full = $normalize($group->name).': '.$name;
                $dash = $normalize($group->name).' - '.$name;
                if ($wanted === $name || $wanted === $full || $wanted === $dash) {
                    return $option;
                }
            }
        }

        return null;
    }

    private static function available(Collection $groups): string
    {
        return 'Opções: '.$groups->map(fn ($g) => $g->name.' ('.$g->options->pluck('name')->implode(', ').')')->implode('; ').'.';
    }
}
