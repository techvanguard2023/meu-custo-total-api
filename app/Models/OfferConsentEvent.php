<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Uma mudança no aceite do grupo de ofertas: a prova (quando, por onde, quem registrou e a resposta do cliente). */
class OfferConsentEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['company_id', 'customer_id', 'user_id', 'phone', 'status', 'source', 'evidence'];
}
