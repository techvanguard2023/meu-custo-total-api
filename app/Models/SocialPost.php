<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** Post numa rede social, publicado pelo comando social:publish quando chega o horário (agora = no próximo minuto). */
class SocialPost extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_PUBLISHING = 'publishing';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_FAILED = 'failed';

    public const TYPE_FEED = 'feed';

    /** Story: imagem 9:16, sem legenda (a API não aceita legenda, link nem figurinha); some em 24h */
    public const TYPE_STORY = 'story';

    /** Carrossel: de 2 a 10 fotos num post só do feed, com uma legenda */
    public const TYPE_CAROUSEL = 'carousel';

    /** Reels: vídeo em pé (no Facebook, Reels da Página) */
    public const TYPE_REEL = 'reel';

    public const TYPES = [self::TYPE_FEED, self::TYPE_STORY, self::TYPE_CAROUSEL, self::TYPE_REEL];

    public const CAROUSEL_MIN = 2;

    public const CAROUSEL_MAX = 10;

    /** Vídeo do Reels: tamanho máximo do arquivo (KB) */
    public const VIDEO_MAX_KB = 102400;

    /** Feito na tela ou pela postagem automática (SocialScheduler) */
    public const ORIGIN_MANUAL = 'manual';

    public const ORIGIN_AUTO = 'auto';

    public const NETWORKS = [SocialAccount::INSTAGRAM, SocialAccount::FACEBOOK];

    /** Limites do Instagram para a legenda */
    public const CAPTION_MAX = 2200;

    public const HASHTAGS_MAX = 30;

    protected $fillable = [
        'company_id', 'network', 'type', 'caption', 'media', 'product_id', 'origin', 'scheduled_at', 'status', 'container_id',
        'external_id', 'permalink', 'metrics', 'metrics_at', 'error', 'attempts', 'published_at', 'created_by',
    ];

    protected $casts = [
        'media' => 'array',
        'metrics' => 'array',
        'metrics_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'published_at' => 'datetime',
        'attempts' => 'integer',
    ];

    protected $hidden = ['container_id'];

    protected $appends = ['media_urls'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    protected function mediaUrls(): Attribute
    {
        return Attribute::get(fn () => collect($this->media ?? [])->map(fn ($path) => Storage::disk('public')->url($path))->values()->all());
    }

    public function isVideo(): bool
    {
        return $this->type === self::TYPE_REEL;
    }

    /** Story não tem legenda (regra da Meta); os outros tipos têm. */
    public function hasCaption(): bool
    {
        return $this->type !== self::TYPE_STORY;
    }

    /** Ainda dá para mudar a legenda, o horário ou excluir sem mexer no Instagram. */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_SCHEDULED, self::STATUS_FAILED], true);
    }
}
