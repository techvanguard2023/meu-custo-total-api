<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\CustomerPortal;
use App\Services\Telegram\TelegramAlerts;
use App\Services\Telegram\TelegramPortalLogin;

/** "Meus pedidos" → Entrar pelo Telegram (ver TelegramPortalLogin). Rotas públicas do catálogo. */
class TelegramPortalLoginController extends Controller
{
    public function __construct(private TelegramPortalLogin $login) {}

    public function start(string $token)
    {
        $company = $this->company($token);
        abort_unless($this->login->available($company), 422, 'A entrada pelo Telegram não está disponível nesta loja.');

        return response()->json($this->login->start($company));
    }

    /** A página confere a cada poucos segundos; aprovado = devolve o token da sessão (uma vez). */
    public function status(string $token, string $code, TelegramAlerts $alerts)
    {
        $company = $this->company($token);
        abort_unless(preg_match('/^'.TelegramPortalLogin::PREFIX.'[A-Za-z0-9]{30}$/', $code), 404);

        // Sem webhook (ex.: local): lê agora o que chegou no bot
        $alerts->poll();

        return response()->json($this->login->status($company, $code));
    }

    /** Mesma regra do CustomerPortalController: catálogo ligado e "Meus pedidos" disponível. */
    private function company(string $token): Company
    {
        $company = Company::active()->where(fn ($q) => $q->where('slug', $token)->orWhere('catalog_token', $token))->first();
        abort_unless($company && $company->hasCatalogActive() && CustomerPortal::isAvailable($company), 404, 'Área do cliente indisponível.');

        return $company;
    }
}
