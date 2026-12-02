<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Telegram\TelegramAttendance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Bot da loja no Telegram com o atendimento ligado (fase 5, ver TelegramAttendance):
 *  - webhook: o Telegram manda o segredo daquela loja no cabeçalho X-Telegram-Bot-Api-Secret-Token;
 *  - media: arquivo de uma mensagem (áudio, foto) para o fluxo do n8n baixar, por link assinado que vence em 1h.
 */
class TelegramBotWebhookController extends Controller
{
    public function __construct(private TelegramAttendance $attendance) {}

    public function webhook(Request $request, Company $company)
    {
        $secret = (string) $company->telegram_webhook_secret;
        abort_if($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        try {
            $this->attendance->handle($company, $request->all());
        } catch (\Throwable $e) {
            // Responde 200 mesmo assim: o Telegram repetiria a mesma atualização sem parar
            Log::warning("Telegram: atualização do bot da loja ignorada (empresa {$company->id}): {$e->getMessage()}");
        }

        return response()->json(['ok' => true]);
    }

    public function media(Company $company, string $file)
    {
        abort_unless($this->attendance->enabled($company), 404);
        [$bytes, $type] = $this->attendance->download($company, $file);

        return response($bytes, 200, ['Content-Type' => $type, 'Cache-Control' => 'private, no-store']);
    }
}
