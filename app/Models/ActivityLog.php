<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Registro do histórico da loja (ver App\Services\StoreActivity). */
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'company_id', 'user_id', 'user_name', 'user_role', 'impersonated_by', 'action', 'subject_type', 'subject_id',
        'subject_label', 'changes', 'meta', 'ip', 'created_at',
    ];

    protected $casts = [
        'changes' => 'array',
        'meta' => 'array',
        'created_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
