<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\TelegramBotContact;
use App\Services\Telegram\TelegramAttendance;
use App\Services\Telegram\TelegramException;
use Illuminate\Http\Request;

/**
 * Envios do fluxo do bot (n8n) para conversas do Telegram, com o MESMO corpo do WAHA (/api/sendText e /api/sendImage):
 * no fluxo, os nós de envio trocam só o endereço quando o chatId começa com "tg:". Aceita a mesma chave que o fluxo já
 * usa no WAHA (X-Api-Key = WAHA_API_KEY) ou a chave do serviço do bot (Bearer BOT_SERVICE_TOKEN).
 */
class BotTelegramSendController extends Controller
{
    public function __construct(private TelegramAttendance $attendance) {}

    public function sendText(Request $request)
    {
        [$company, $chatId] = $this->target($request);
        $data = $request->validate(['text' => ['required', 'string', 'max:20000']]);

        return $this->run(fn () => $this->attendance->sendText($company, $chatId, $data['text']));
    }

    public function sendImage(Request $request)
    {
        [$company, $chatId] = $this->target($request);
        $data = $request->validate([
            'file' => ['required', 'array'],
            'file.url' => ['nullable', 'string', 'max:2000'],
            'file.data' => ['nullable', 'string'],
            'file.filename' => ['nullable', 'string', 'max:200'],
            'file.mimetype' => ['nullable', 'string', 'max:100'],
            'caption' => ['nullable', 'string', 'max:5000'],
        ]);
        abort_if(empty($data['file']['url']) && empty($data['file']['data']), 422, 'Informe file.url ou file.data.');

        return $this->run(fn () => $this->attendance->sendImage($company, $chatId, $data['file'], $data['caption'] ?? null));
    }

    /** @return array{0: Company, 1: int} */
    private function target(Request $request): array
    {
        $wahaKey = (string) config('services.waha.api_key');
        $botKey = (string) config('services.bot.service_token');
        $authorized = ($wahaKey !== '' && hash_equals($wahaKey, (string) $request->header('X-Api-Key')))
            || ($botKey !== '' && hash_equals($botKey, (string) $request->bearerToken()));
        abort_unless($authorized, 401);

        $data = $request->validate(['session' => ['required', 'string', 'max:100'], 'chatId' => ['required', 'string', 'max:40']]);
        abort_unless(preg_match('/^'.preg_quote(TelegramAttendance::CHAT_PREFIX, '/').'(-?\d+)$/', $data['chatId'], $m), 422, 'chatId do Telegram inválido.');

        $company = Company::where('whatsapp_session_name', $data['session'])->first() ?? Company::where('slug', $data['session'])->first();
        abort_unless($company && $this->attendance->enabled($company), 404, 'Atendimento pelo Telegram desligado nesta loja.');

        // Só para quem está conversando com o bot da loja
        $chatId = (int) $m[1];
        abort_unless(TelegramBotContact::where('company_id', $company->id)->where('chat_id', $chatId)->exists(), 404, 'Conversa não encontrada.');

        return [$company, $chatId];
    }

    private function run(callable $send)
    {
        try {
            $result = $send();

            return response()->json(['id' => $result['message_id'] ?? null, 'sent' => true]);
        } catch (TelegramException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() === 403 ? 410 : 502);
        }
    }
}
