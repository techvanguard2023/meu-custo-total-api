<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Telefone de um cliente da loja ligado a uma conversa com o bot da plataforma no Telegram (ver TelegramCustomers). */
class TelegramCustomerLink extends Model
{
    protected $fillable = ['company_id', 'phone_key', 'chat_id', 'name'];

    protected $hidden = ['chat_id'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
