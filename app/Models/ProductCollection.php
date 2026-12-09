<?php

namespace App\Models;

use App\Models\Concerns\BustsCatalogCache;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use App\Services\ShareImageGenerator;
use Illuminate\Support\Facades\Storage;

class ProductCollection extends Model
{
    use BustsCatalogCache;

    /** Catálogo público que mostra este registro (cache limpo ao gravar). */
    public function catalogCompanyId(): ?int
    {
        return $this->company_id;
    }

    /** Onde a coleção aparece: no catálogo e no Caixa (padrão), só no catálogo ou só no Caixa. */
    public const CHANNEL_ALL = 'all';

    public const CHANNEL_CATALOG = 'catalog';

    public const CHANNEL_CASHIER = 'cashier';

    public const CHANNELS = [self::CHANNEL_ALL, self::CHANNEL_CATALOG, self::CHANNEL_CASHIER];

    protected $fillable = ['company_id', 'name', 'slug', 'description', 'banner_path', 'active', 'channel'];

    protected $casts = [
        'active' => 'boolean',
    ];

    protected $appends = ['banner_url'];

    protected function bannerUrl(): Attribute
    {
        return Attribute::get(
            fn () => $this->banner_path ? Storage::disk('public')->url($this->banner_path) : null
        );
    }

    /** Versão leve do banner pra prévia do link (WhatsApp); null se ainda não foi gerada — aí a prévia usa o original. */
    public function shareImageUrl(): ?string
    {
        if (! $this->banner_path) {
            return null;
        }

        $path = ShareImageGenerator::pathFor($this->banner_path);

        return Storage::disk('public')->exists($path) ? Storage::disk('public')->url($path) : null;
    }

    /** Coleções que aparecem no catálogo público (página, destaque e QR Code). */
    public function scopeInCatalog($query)
    {
        return $query->whereIn('channel', [self::CHANNEL_ALL, self::CHANNEL_CATALOG]);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** Ordenados pela ordem de inclusão — sem coluna de posição dedicada (ver migration). */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_collection_product')->orderBy('product_collection_product.id');
    }
}
