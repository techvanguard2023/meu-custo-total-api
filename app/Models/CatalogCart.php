<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Carrinho do catálogo público guardado enquanto o cliente monta o pedido (ver App\Services\AbandonedCarts).
 * items: [{product_id, variation_id, option_ids, quantity, name, variation, options, unit_price}]
 */
class CatalogCart extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SENT = 'sent';

    /** Sem mexer no carrinho por esse tempo, ele conta como abandonado. */
    public const ABANDON_MINUTES = 60;

    public const REMINDED_BY = ['manual', 'auto'];

    protected $fillable = [
        'company_id', 'cart_key', 'customer_id', 'name', 'phone', 'items', 'item_count', 'total', 'status',
        'last_activity_at', 'sent_at', 'reminded_at', 'reminded_by',
    ];

    protected $casts = [
        'items' => 'array',
        'total' => 'decimal:2',
        'last_activity_at' => 'datetime',
        'sent_at' => 'datetime',
        'reminded_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function scopeAbandoned(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->where('item_count', '>', 0)
            ->where('last_activity_at', '<=', now()->subMinutes(self::ABANDON_MINUTES));
    }

    /** Telefone pra falar com o cliente: o do cadastro (login em "Meus pedidos") ou o que ele digitou no carrinho. */
    public function contactPhone(): ?string
    {
        return $this->customer?->phone ?: $this->phone;
    }

    public function contactName(): ?string
    {
        return $this->customer?->name ?: $this->name;
    }

    /** Lembrete mandado de verdade (pela tela ou automático) — "skipped" é só o automático desistindo do carrinho. */
    public function wasReminded(): bool
    {
        return $this->reminded_at !== null && in_array($this->reminded_by, self::REMINDED_BY, true);
    }

    /** Enviado depois de um lembrete = carrinho recuperado. */
    public function isRecovered(): bool
    {
        return $this->status === self::STATUS_SENT && $this->wasReminded() && $this->sent_at !== null
            && $this->sent_at->greaterThanOrEqualTo($this->reminded_at);
    }
}
