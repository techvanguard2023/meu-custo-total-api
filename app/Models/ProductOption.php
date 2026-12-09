<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma opção da grade: soma price_delta ao preço e cost_delta ao custo de cada unidade vendida (charge "unit") ou
 * uma vez no pedido (charge "order", ex: criação da arte — vira uma linha própria no pedido).
 */
class ProductOption extends Model
{
    public const CHARGE_UNIT = 'unit';

    public const CHARGE_ORDER = 'order';

    public const CHARGES = [self::CHARGE_UNIT, self::CHARGE_ORDER];

    protected $fillable = ['product_option_group_id', 'name', 'price_delta', 'cost_delta', 'charge', 'active', 'position'];

    protected $casts = [
        'price_delta' => 'decimal:2',
        'cost_delta' => 'decimal:2',
        'active' => 'boolean',
        'position' => 'integer',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(ProductOptionGroup::class, 'product_option_group_id');
    }
}
