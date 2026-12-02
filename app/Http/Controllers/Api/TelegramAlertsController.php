<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Telegram\TelegramAlerts;
use Illuminate\Http\Request;

/** Integrações → Avisos no Telegram (Pro, só o dono): liga o Telegram do dono ao bot da plataforma. */
class TelegramAlertsController extends Controller
{
    use EnforcesPlanLimits;

    public function __construct(private TelegramAlerts $alerts) {}

    public function show(Request $request)
    {
        $this->requirePro($request, 'Avisos no Telegram');

        return response()->json($this->status($request->user()->company));
    }

    /** Gera o link do bot com o código da loja (vale 15 min). */
    public function link(Request $request)
    {
        $this->requirePro($request, 'Avisos no Telegram');
        abort_unless($this->alerts->available(), 422, 'Os avisos no Telegram ainda não estão disponíveis.');

        return response()->json(['url' => $this->alerts->linkUrl($request->user()->company)] + $this->status($request->user()->company));
    }

    /** "Já conectei": sem webhook, lê agora quem apertou "Iniciar"; com webhook, só confere. */
    public function check(Request $request)
    {
        $this->requirePro($request, 'Avisos no Telegram');
        $this->alerts->poll();

        return response()->json($this->status($request->user()->company->fresh()));
    }

    public function test(Request $request)
    {
        $this->requirePro($request, 'Avisos no Telegram');
        $company = $request->user()->company;
        abort_unless($this->alerts->linked($company), 422, 'Conecte o seu Telegram primeiro.');

        $sent = $this->alerts->send($company, '🔔 Aviso de teste: é assim que os avisos da loja vão chegar aqui.');
        abort_unless($sent, 422, 'Não foi possível mandar agora. Se você bloqueou o bot ou apagou a conversa, conecte de novo.');

        return response()->json(['sent' => true]);
    }

    public function destroy(Request $request)
    {
        $this->requirePro($request, 'Avisos no Telegram');
        $this->alerts->unlink($request->user()->company);

        return response()->json($this->status($request->user()->company->fresh()));
    }

    private function status(Company $company): array
    {
        return [
            'available' => $this->alerts->available(),
            'linked' => $this->alerts->linked($company),
            'name' => $company->telegram_alerts_name,
            'linked_at' => $company->telegram_alerts_linked_at?->toIso8601String(),
            'bot_username' => $this->alerts->available() ? $this->alerts->username() : null,
        ];
    }
}
