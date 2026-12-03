<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Postagem automática nas redes sociais (ver SocialScheduler): nos dias e horários, um produto em rodízio. */
class SocialSchedule extends Model
{
    public const TYPE_FEED = 'feed';

    public const TYPE_STORY = 'story';

    public const TYPE_BOTH = 'both';

    /** Padrão: seg, qua e sex às 18h, post no feed do Instagram. */
    public const DEFAULTS = [
        'enabled' => false,
        'days' => [1, 3, 5],
        'times' => ['18:00'],
        'type' => self::TYPE_FEED,
        'networks' => [SocialAccount::INSTAGRAM],
        'only_in_stock' => true,
        'ai_caption' => false,
    ];

    protected $fillable = ['company_id', 'enabled', 'days', 'times', 'type', 'networks', 'only_in_stock', 'ai_caption', 'last_slot', 'updated_by'];

    protected $casts = [
        'enabled' => 'boolean',
        'days' => 'array',
        'times' => 'array',
        'networks' => 'array',
        'only_in_stock' => 'boolean',
        'ai_caption' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Tipos de post que cada horário gera. */
    public function postTypes(): array
    {
        return match ($this->type) {
            self::TYPE_BOTH => [SocialPost::TYPE_FEED, SocialPost::TYPE_STORY],
            self::TYPE_STORY => [SocialPost::TYPE_STORY],
            default => [SocialPost::TYPE_FEED],
        };
    }
}
