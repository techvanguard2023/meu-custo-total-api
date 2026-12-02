<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cliente que conversa com o bot da loja no Telegram, com o telefone que ele compartilhou (ver TelegramAttendance). */
class TelegramBotContact extends Model
{
    protected $fillable = ['company_id', 'chat_id', 'phone', 'name', 'username'];
}
