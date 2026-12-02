<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\TelegramBotContact;
use App\Models\TelegramChat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Telegram, fase 5: atendimento pelo bot da loja com o mesmo fluxo do n8n do WhatsApp. */
class TelegramAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private const BOT_TOKEN = '123456789:STOREbotFakeTokenForTests_abcdefghij';

    private const N8N = 'https://n8n.test/webhook/whatsapp';

    private const WAHA_KEY = 'waha-key-de-teste';

    private const CHAT = 99887766;

    private Company $company;

    private string $panelToken;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://api.test',
            'services.telegram.api_url' => 'https://tg.test',
            'services.n8n.bot_webhook' => self::N8N,
            'services.waha.url' => null,
            'services.waha.api_key' => self::WAHA_KEY,
            'services.bot.service_token' => 'bot-service-token-de-teste',
        ]);
        $this->company = Company::create(['name' => 'Loja Atende TG', 'slug' => 'loja-atende-tg', 'plan' => Company::PLAN_PRO]);
        $this->company->forceFill(['telegram_bot_token' => self::BOT_TOKEN, 'telegram_bot_id' => 123456789, 'telegram_bot_username' => 'LojaAtendeBot'])->save();
        $user = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_OWNER]);
        $this->panelToken = $user->createToken('api')->plainTextToken;

        Http::fake(function (HttpRequest $request) {
            if (str_starts_with($request->url(), self::N8N)) {
                return Http::response(['message' => 'Workflow got started.']);
            }
            $method = basename(parse_url($request->url(), PHP_URL_PATH));

            return Http::response(match ($method) {
                'getFile' => ['ok' => true, 'result' => ['file_path' => 'voice/file_1.oga']],
                'getUpdates' => ['ok' => true, 'result' => []],
                default => ['ok' => true, 'result' => ['message_id' => 10]],
            });
        });
    }

    private function enable(): string
    {
        $this->withToken($this->panelToken)->postJson('/api/v1/telegram/attendance')->assertOk()->assertJson(['attendance' => true]);

        return (string) $this->company->fresh()->telegram_webhook_secret;
    }

    private function update(string $secret, array $message, int $id = 1)
    {
        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $secret])->postJson("/api/v1/telegram/bots/{$this->company->id}/webhook", [
            'update_id' => $id,
            'message' => ['message_id' => $id, 'chat' => ['id' => self::CHAT, 'type' => 'private'], 'from' => ['id' => self::CHAT, 'first_name' => 'Diego', 'username' => 'diego']] + $message,
        ]);
    }

    private function recorded(string $what): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => $what === 'n8n' ? str_starts_with($pair[0]->url(), self::N8N) : basename(parse_url($pair[0]->url(), PHP_URL_PATH)) === $what)
            ->map(fn ($pair) => json_decode($pair[0]->body(), true) ?? $pair[0]->body())
            ->values()->all();
    }

    public function test_ligar_registra_o_webhook_do_bot_da_loja(): void
    {
        $this->withToken($this->panelToken)->getJson('/api/v1/telegram')->assertOk()->assertJson(['attendance_available' => true, 'attendance' => false]);

        $secret = $this->enable();
        $hook = $this->recorded('setWebhook')[0];
        $this->assertSame("https://api.test/api/v1/telegram/bots/{$this->company->id}/webhook", $hook['url']);
        $this->assertSame($secret, $hook['secret_token']);
        $this->assertContains('message', $hook['allowed_updates']);
        $this->withToken($this->panelToken)->getJson('/api/v1/telegram')->assertOk()->assertJsonMissing(['telegram_webhook_secret' => $secret]);

        // Segredo errado: recusado
        $this->update('errado', ['text' => 'oi'])->assertForbidden();

        $this->withToken($this->panelToken)->deleteJson('/api/v1/telegram/attendance')->assertOk()->assertJson(['attendance' => false]);
        $this->assertCount(1, $this->recorded('deleteWebhook'));
        $this->assertNull($this->company->fresh()->telegram_webhook_secret);
    }

    public function test_primeira_conversa_pede_o_contato_e_depois_repassa_ao_fluxo_no_formato_do_waha(): void
    {
        $secret = $this->enable();

        $this->update($secret, ['text' => 'Oi, quero um chaveiro'])->assertOk();
        $this->assertCount(0, $this->recorded('n8n'));
        $ask = collect($this->recorded('sendMessage'))->last();
        $this->assertTrue($ask['reply_markup']['keyboard'][0][0]['request_contact']);
        $this->assertStringContainsString('Loja Atende TG', $ask['text']);

        // Contato de outra pessoa não vale
        $this->update($secret, ['contact' => ['phone_number' => '5521911112222', 'user_id' => 5]], 2)->assertOk();
        $this->assertSame(0, TelegramBotContact::count());

        $this->update($secret, ['contact' => ['phone_number' => '+55 21 97527-8220', 'user_id' => self::CHAT]], 3)->assertOk();
        $this->assertSame('5521975278220', TelegramBotContact::first()->phone);

        // A mensagem guardada vai para o fluxo, no formato do WAHA
        $sent = $this->recorded('n8n');
        $this->assertCount(1, $sent);
        $this->assertSame('message', $sent[0]['event']);
        $this->assertSame('loja-atende-tg', $sent[0]['session']);
        $this->assertSame('tg:'.self::CHAT, $sent[0]['payload']['from']);
        $this->assertSame('Oi, quero um chaveiro', $sent[0]['payload']['body']);
        $this->assertFalse($sent[0]['payload']['fromMe']);
        $this->assertSame('5521975278220', $sent[0]['payload']['_data']['Info']['SenderAlt']);
        $this->assertSame('Diego', $sent[0]['payload']['_data']['Info']['PushName']);
        $this->assertStringStartsWith("tg:{$this->company->id}:".self::CHAT.':', $sent[0]['payload']['id']);

        // Áudio: vai com um link assinado que o fluxo consegue baixar
        $this->update($secret, ['voice' => ['file_id' => 'AwACAgEAAxk-voz_1', 'mime_type' => 'audio/ogg']], 4)->assertOk();
        $audio = $this->recorded('n8n')[1]['payload'];
        $this->assertTrue($audio['hasMedia']);
        $this->assertSame('audio/ogg', $audio['media']['mimetype']);
        $path = substr($audio['media']['url'], strlen('https://api.test'));
        $this->get($path)->assertOk();
        $this->get(preg_replace('/signature=[^&]+/', 'signature=errada', $path))->assertForbidden();
    }

    public function test_fluxo_responde_pelo_endpoint_com_o_corpo_do_waha(): void
    {
        $this->enable();
        TelegramBotContact::create(['company_id' => $this->company->id, 'chat_id' => self::CHAT, 'phone' => '5521975278220']);
        $body = ['session' => 'loja-atende-tg', 'chatId' => 'tg:'.self::CHAT, 'text' => 'Temos sim! O *chaveiro* sai por R$ 12,00'];

        // Sem a chave: recusado
        $this->postJson('/api/v1/bot/telegram/sendText', $body)->assertUnauthorized();

        $this->withHeaders(['X-Api-Key' => self::WAHA_KEY])->postJson('/api/v1/bot/telegram/sendText', $body)->assertOk()->assertJson(['sent' => true]);
        $msg = collect($this->recorded('sendMessage'))->last();
        $this->assertSame(self::CHAT, (int) $msg['chat_id']);
        $this->assertStringContainsString('<b>chaveiro</b>', $msg['text']);

        // Foto do produto por URL (enviar_foto) e QR Code do Pix em base64
        $this->withHeaders(['X-Api-Key' => self::WAHA_KEY])->postJson('/api/v1/bot/telegram/sendImage', [
            'session' => 'loja-atende-tg', 'chatId' => 'tg:'.self::CHAT,
            'file' => ['mimetype' => 'image/jpeg', 'filename' => 'produto', 'url' => 'https://cdn.test/foto.jpg'], 'caption' => 'Chaveiro — R$ 12,00',
        ])->assertOk();
        $photo = collect($this->recorded('sendPhoto'))->last();
        $this->assertSame('https://cdn.test/foto.jpg', $photo['photo']);

        $this->withToken('bot-service-token-de-teste')->postJson('/api/v1/bot/telegram/sendImage', [
            'session' => 'loja-atende-tg', 'chatId' => 'tg:'.self::CHAT,
            'file' => ['mimetype' => 'image/png', 'filename' => 'pix.png', 'data' => base64_encode('png')], 'caption' => 'QR Code do Pix',
        ])->assertOk();
        $this->assertCount(2, $this->recorded('sendPhoto'));

        // Conversa que não é deste bot, ou atendimento desligado: não envia
        $this->withHeaders(['X-Api-Key' => self::WAHA_KEY])->postJson('/api/v1/bot/telegram/sendText', ['chatId' => 'tg:1'] + $body)->assertNotFound();
        $this->withHeaders(['X-Api-Key' => self::WAHA_KEY])->postJson('/api/v1/bot/telegram/sendText', ['chatId' => '5521975278220@c.us'] + $body)->assertStatus(422);
        $this->company->forceFill(['telegram_bot_attendance' => false])->save();
        $this->withHeaders(['X-Api-Key' => self::WAHA_KEY])->postJson('/api/v1/bot/telegram/sendText', $body)->assertNotFound();
    }

    public function test_loja_sem_whatsapp_e_achada_pelo_slug_no_fluxo(): void
    {
        $this->withToken('bot-service-token-de-teste')->withHeaders(['X-Bot-Session' => 'loja-atende-tg'])
            ->getJson('/api/v1/whatsapp/settings')->assertOk();
    }

    public function test_com_atendimento_ligado_os_grupos_chegam_pelo_webhook(): void
    {
        $secret = $this->enable();

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $secret])->postJson("/api/v1/telegram/bots/{$this->company->id}/webhook", [
            'update_id' => 7,
            'my_chat_member' => ['chat' => ['id' => -100555, 'type' => 'channel', 'title' => 'Ofertas da Loja'], 'new_chat_member' => ['status' => 'administrator', 'can_post_messages' => true]],
        ])->assertOk();
        $this->assertTrue(TelegramChat::where('chat_id', -100555)->value('can_post'));

        // "Procurar" não usa getUpdates (não funciona junto com o webhook)
        $this->withToken($this->panelToken)->getJson('/api/v1/telegram/chats')->assertOk()->assertJsonCount(1);
        $this->assertCount(0, $this->recorded('getUpdates'));
    }

    public function test_indisponivel_sem_o_fluxo_configurado(): void
    {
        config(['services.n8n.bot_webhook' => null]);
        $this->withToken($this->panelToken)->getJson('/api/v1/telegram')->assertOk()->assertJson(['attendance_available' => false]);
        $this->withToken($this->panelToken)->postJson('/api/v1/telegram/attendance')->assertStatus(422);
    }
}
