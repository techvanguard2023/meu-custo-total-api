<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Telegram\TelegramAlerts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook do bot da plataforma (avisos no Telegram). O Telegram manda o segredo no cabeçalho
 * X-Telegram-Bot-Api-Secret-Token (registrado pelo telegram:set-webhook); sem ele, a chamada é recusada.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramAlerts $alerts)
    {
        $secret = (string) config('services.telegram.webhook_secret');
        abort_if($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        try {
            $alerts->handle($request->all());
        } catch (\Throwable $e) {
            // Responde 200 mesmo assim: o Telegram repetiria a mesma atualização sem parar
            Log::warning("Telegram webhook: atualização ignorada: {$e->getMessage()}");
        }

        return response()->json(['ok' => true]);
    }
}
