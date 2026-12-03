<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Conta de rede social conectada pela loja (uma por rede). O token fica criptografado e nunca sai na API. */
class SocialAccount extends Model
{
    public const INSTAGRAM = 'instagram';

    public const FACEBOOK = 'facebook';

    protected $fillable = [
        'company_id', 'network', 'external_id', 'owner_external_id', 'username', 'name', 'picture_url', 'access_token', 'token_expires_at',
        'connected_by', 'connected_at', 'revoked_at', 'last_error',
    ];

    protected $hidden = ['access_token'];

    protected $casts = [
        'access_token' => 'encrypted',
        'token_expires_at' => 'datetime',
        'connected_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** Dá para publicar: acesso não retirado e token ainda dentro da validade. */
    public function isActive(): bool
    {
        return $this->revoked_at === null && ($this->token_expires_at === null || $this->token_expires_at->isFuture());
    }

    /** O que a tela mostra (sem token). */
    public function toPublic(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
            'picture_url' => $this->picture_url,
            'connected_at' => $this->connected_at?->toIso8601String(),
            'active' => $this->isActive(),
            'error' => $this->isActive() ? null : ($this->last_error ?: 'O acesso '.($this->network === self::FACEBOOK ? 'à Página do Facebook' : 'ao Instagram').' venceu. Conecte de novo para voltar a publicar.'),
        ];
    }
}
