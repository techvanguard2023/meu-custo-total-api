<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\OfferSeries;
use App\Models\TelegramChat;
use App\Services\Telegram\TelegramBot;
use Illuminate\Http\Request;

/**
 * Integrações → Telegram (Pro, só o dono): conecta o bot da loja (chave do @BotFather) e lista os grupos e canais
 * em que ele está — os que podem receber as ofertas.
 */
class TelegramController extends Controller
{
    use EnforcesPlanLimits;

    public function __construct(private TelegramBot $bot) {}

    public function show(Request $request)
    {
        $this->requirePro($request, 'Telegram');

        return response()->json($this->status($request->user()->company));
    }

    public function connect(Request $request)
    {
        $this->requirePro($request, 'Telegram');
        $data = $request->validate(['token' => ['required', 'string', 'max:200']]);

        $company = $this->bot->connect($request->user()->company, $data['token']);

        return response()->json($this->status($company));
    }

    public function destroy(Request $request)
    {
        $this->requirePro($request, 'Telegram');
        $this->bot->disconnect($request->user()->company);

        return response()->json($this->status($request->user()->company->fresh()));
    }

    /** "Procurar": lê as novidades do bot e devolve os grupos e canais em que ele está. */
    public function chats(Request $request)
    {
        $this->requirePro($request, 'Telegram');
        $company = $request->user()->company;

        return response()->json($this->chatsPayload($company, $this->bot->syncChats($company)));
    }

    /** Canal/grupo público pelo @: pra quando o bot entrou há mais de 24h (o Telegram já não avisa). */
    public function lookup(Request $request)
    {
        $this->requirePro($request, 'Telegram');
        $data = $request->validate(['username' => ['required', 'string', 'max:100']]);
        $company = $request->user()->company;

        $chat = $this->bot->lookup($company, $data['username']);

        return response()->json($this->chatsPayload($company, collect([$chat]))[0]);
    }

    private function status(Company $company): array
    {
        return self::attendancePayload($company);
    }

    /** Situação do bot da loja, com o atendimento pelo bot (fase 5). */
    public static function attendancePayload(Company $company): array
    {
        $attendance = app(\App\Services\Telegram\TelegramAttendance::class);

        return [
            // o fluxo do bot (n8n) está configurado na plataforma
            'attendance_available' => $attendance->configured(),
            'attendance' => $attendance->enabled($company),
            'connected' => (bool) $company->telegram_bot_token,
            'username' => $company->telegram_bot_username,
            'name' => $company->telegram_bot_name,
            'url' => $company->telegram_bot_username ? "https://t.me/{$company->telegram_bot_username}" : null,
        ];
    }

    private function chatsPayload(Company $company, $chats): array
    {
        $used = OfferSeries::where('company_id', $company->id)->where('platform', OfferSeries::PLATFORM_TELEGRAM)->pluck('channel_jid')->all();

        return $chats->map(fn (TelegramChat $c) => [
            'id' => $c->id,
            'type' => $c->type,
            'title' => $c->title,
            'username' => $c->username,
            'bot_status' => $c->bot_status,
            'can_post' => $c->usable(),
            'in_use' => in_array((string) $c->chat_id, $used, true),
        ])->values()->all();
    }
}
