<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\WhatsAppMessenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Telegram, fase 2: o dono liga o Telegram ao bot da plataforma e recebe os avisos da loja lá. */
class TelegramAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'segredo-do-webhook_123';

    private const CHAT = 987654321;

    private Company $company;

    private User $user;

    private string $token;

    private array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.api_url' => 'https://tg.test',
            'services.telegram.platform_token' => '222222222:PLATFORMfakeTokenForTests_abcdefghij',
            'services.telegram.platform_username' => 'MeuCustoTotalBot',
            'services.telegram.webhook_secret' => self::SECRET,
            'services.waha.url' => null,
            'services.frontend_url' => 'https://app.test',
        ]);
        $this->company = Company::create(['name' => 'Loja Aviso', 'slug' => 'loja-aviso-tg', 'plan' => Company::PLAN_PRO]);
        $this->user = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_OWNER]);
        $this->token = $this->user->createToken('api')->plainTextToken;

        $this->responses = [
            'sendMessage' => ['ok' => true, 'result' => ['message_id' => 1]],
            'getUpdates' => ['ok' => true, 'result' => []],
        ];
        Http::fake(function (HttpRequest $request) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $body = $this->responses[$method] ?? ['ok' => false, 'error_code' => 404, 'description' => 'Not Found'];

            return Http::response($body, $body['ok'] ? 200 : $body['error_code']);
        });
    }

    private function as(?string $token = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token ?? $this->token);
    }

    private function messages(): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => basename(parse_url($pair[0]->url(), PHP_URL_PATH)) === 'sendMessage')
            ->map(fn ($pair) => json_decode($pair[0]->body(), true))
            ->values()->all();
    }

    private function startUpdate(string $code, int $updateId = 1): array
    {
        return ['update_id' => $updateId, 'message' => [
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT, 'first_name' => 'Rita', 'last_name' => 'Dona'],
            'text' => "/start {$code}",
        ]];
    }

    private function link(): string
    {
        $url = $this->as()->postJson('/api/v1/telegram/alerts/link')->assertOk()->json('url');
        $this->assertStringStartsWith('https://t.me/MeuCustoTotalBot?start=', $url);

        return substr($url, strlen('https://t.me/MeuCustoTotalBot?start='));
    }

    private function linkCompany(): void
    {
        $this->company->forceFill(['telegram_alerts_chat_id' => self::CHAT, 'telegram_alerts_name' => 'Rita', 'telegram_alerts_linked_at' => now()])->save();
    }

    public function test_sem_o_bot_da_plataforma_o_cartao_fica_indisponivel(): void
    {
        config(['services.telegram.platform_token' => null]);
        $this->as()->getJson('/api/v1/telegram/alerts')->assertOk()->assertJson(['available' => false, 'linked' => false]);
        $this->as()->postJson('/api/v1/telegram/alerts/link')->assertStatus(422);
    }

    public function test_liga_pelo_webhook_com_o_codigo_do_link(): void
    {
        $code = $this->link();

        // Sem o segredo: recusado
        $this->postJson('/api/v1/telegram/webhook', $this->startUpdate($code))->assertStatus(403);
        $this->postJson('/api/v1/telegram/webhook', $this->startUpdate($code), ['X-Telegram-Bot-Api-Secret-Token' => 'errado'])->assertStatus(403);

        $this->postJson('/api/v1/telegram/webhook', $this->startUpdate($code), ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();

        $this->as()->getJson('/api/v1/telegram/alerts')->assertOk()->assertJson(['available' => true, 'linked' => true, 'name' => 'Rita Dona']);
        $this->assertStringContainsString('Pronto!', $this->messages()[0]['text']);
        $this->assertStringContainsString('<b>Loja Aviso</b>', $this->messages()[0]['text']);

        // O código vale uma vez: usado de novo, avisa que expirou
        $this->postJson('/api/v1/telegram/webhook', $this->startUpdate($code, 2), ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
        $sent = $this->messages();
        $this->assertStringContainsString('expirou', end($sent)['text']);
    }

    public function test_sem_webhook_le_as_atualizacoes_ao_clicar_ja_conectei(): void
    {
        config(['services.telegram.webhook_secret' => null]);
        $code = $this->link();
        $this->responses['getUpdates'] = ['ok' => true, 'result' => [$this->startUpdate($code, 40)]];

        $this->as()->postJson('/api/v1/telegram/alerts/check')->assertOk()->assertJson(['linked' => true]);
        $this->assertSame(self::CHAT, (int) $this->company->fresh()->telegram_alerts_chat_id);
    }

    public function test_avisos_da_loja_chegam_no_telegram_mesmo_sem_whatsapp(): void
    {
        $this->linkCompany();

        $this->assertTrue(app(WhatsAppMessenger::class)->notifyStore($this->company->fresh(), "📦 *Estoque baixo*\nCaneca: 2 de 5"));

        $message = $this->messages()[0];
        $this->assertSame(self::CHAT, (int) $message['chat_id']);
        $this->assertSame('HTML', $message['parse_mode']);
        $this->assertStringContainsString("🏪 <b>Loja Aviso</b>\n📦 <b>Estoque baixo</b>", $message['text']);

        // Fora do Pro, não manda
        Http::fake(fn () => Http::response(['ok' => true, 'result' => []]));
        $this->company->update(['plan' => Company::PLAN_ESSENTIAL]);
        $this->assertFalse(app(WhatsAppMessenger::class)->notifyStore($this->company->fresh(), 'teste'));
    }

    public function test_pedido_novo_do_bot_avisa_no_telegram(): void
    {
        $this->linkCompany();
        $productId = $this->as()->postJson('/api/v1/products', ['name' => 'Chaveiro', 'cost' => 5, 'sale_price' => 15, 'stock_quantity' => 2])->assertCreated()->json('id');

        $this->as($this->user->createToken('whatsapp-bot')->plainTextToken)->postJson('/api/v1/quotes/external-order', [
            'customer_name' => 'Ana', 'customer_phone' => '5521999990000', 'external_reference' => 'msg-1',
            'products' => [['product_id' => $productId, 'quantity' => 1]],
        ])->assertSuccessful();

        $text = collect($this->messages())->pluck('text')->first(fn ($t) => str_contains($t, 'Pedido novo'));
        $this->assertNotNull($text);
        $this->assertStringContainsString('Cliente: Ana', $text);
        $this->assertStringContainsString('https://app.test/production', $text);
    }

    public function test_bloqueou_o_bot_desliga_e_parar_tambem(): void
    {
        $this->linkCompany();
        $this->responses['sendMessage'] = ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'];
        $this->as()->postJson('/api/v1/telegram/alerts/test')->assertStatus(422);
        $this->assertNull($this->company->fresh()->telegram_alerts_chat_id);

        // "/parar" pelo próprio Telegram
        $this->linkCompany();
        $this->responses['sendMessage'] = ['ok' => true, 'result' => ['message_id' => 9]];
        $this->postJson('/api/v1/telegram/webhook', ['update_id' => 5, 'message' => [
            'chat' => ['id' => self::CHAT, 'type' => 'private'], 'from' => ['id' => self::CHAT], 'text' => '/parar',
        ]], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
        $this->assertNull($this->company->fresh()->telegram_alerts_chat_id);

        // Desconectar pelo app
        $this->linkCompany();
        $this->as()->deleteJson('/api/v1/telegram/alerts')->assertOk()->assertJson(['linked' => false]);
    }
}
