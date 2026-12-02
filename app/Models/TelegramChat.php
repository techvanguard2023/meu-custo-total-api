<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Grupo ou canal do Telegram em que o bot da loja está (o bot só posta onde é administrador). */
class TelegramChat extends Model
{
    public const TYPE_CHANNEL = 'channel';

    protected $fillable = ['company_id', 'chat_id', 'type', 'title', 'username', 'bot_status', 'can_post'];

    protected $casts = [
        'chat_id' => 'integer',
        'can_post' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isChannel(): bool
    {
        return $this->type === self::TYPE_CHANNEL;
    }

    /** Dá pra mandar oferta: no canal, o bot é administrador com "Publicar mensagens"; no grupo, pode escrever. */
    public function usable(): bool
    {
        return $this->can_post;
    }
}
