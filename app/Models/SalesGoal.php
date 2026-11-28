<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Meta de vendas do mês (ver App\Services\SalesGoals). */
class SalesGoal extends Model
{
    protected $fillable = ['company_id', 'month', 'revenue_goal', 'profit_goal', 'orders_goal', 'reached_notified_at'];

    protected $casts = [
        'revenue_goal' => 'decimal:2',
        'profit_goal' => 'decimal:2',
        'orders_goal' => 'integer',
        'reached_notified_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
