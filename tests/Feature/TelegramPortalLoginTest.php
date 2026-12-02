<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\TelegramCustomerLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Telegram, fase 4: entrar no "Meus pedidos" pelo Telegram, com o contato compartilhado no bot. */
class TelegramPortalLoginTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'segredo-do-webhook_123';

    private const CHAT = 777666555;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.api_url' => 'https://tg.test',
            'services.telegram.platform_token' => '222222222:PLATFORMfakeTokenForTests_abcdefghij',
            'services.telegram.platform_username' => 'MeuCustoTotalBot',
            'services.telegram.webhook_secret' => self::SECRET,
            'services.waha.url' => null,
        ]);
        $this->company = Company::create(['name' => 'Loja Login TG', 'slug' => 'loja-login-tg', 'plan' => Company::PLAN_PRO]);
        $this->company->forceFill(['catalog_enabled' => true, 'catalog_token' => Str::random(20), 'whatsapp_session_name' => 'loja-login-tg'])->save();
        Customer::create(['company_id' => $this->company->id, 'name' => 'Carla Souza', 'phone' => '(21) 97527-8220']);

        Http::fake(fn (HttpRequest $request) => Http::response(['ok' => true, 'result' => basename(parse_url($request->url(), PHP_URL_PATH)) === 'getUpdates' ? [] : ['message_id' => 1]]));
    }

    private function base(): string
    {
        return "/api/v1/public/catalog/{$this->company->slug}/account/telegram-login";
    }

    private function update(array $message, int $id = 1): void
    {
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->postJson('/api/v1/telegram/webhook', [
            'update_id' => $id,
            'message' => ['chat' => ['id' => self::CHAT, 'type' => 'private'], 'from' => ['id' => self::CHAT, 'first_name' => 'Carla']] + $message,
        ])->assertOk();
    }

    private function lastMessage(): array
    {
        $sent = collect(Http::recorded())
            ->filter(fn ($pair) => basename(parse_url($pair[0]->url(), PHP_URL_PATH)) === 'sendMessage')
            ->map(fn ($pair) => json_decode($pair[0]->body(), true))
            ->values();

        return $sent->last() ?? [];
    }

    private function startLogin(): string
    {
        $res = $this->postJson($this->base())->assertOk();
        $this->assertStringStartsWith('https://t.me/MeuCustoTotalBot?start=l_', $res->json('url'));
        $code = $res->json('code');
        $this->update(['text' => "/start {$code}"]);

        return $code;
    }

    public function test_entra_no_meus_pedidos_com_o_contato_do_telegram(): void
    {
        $code = $this->startLogin();
        $ask = $this->lastMessage();
        $this->assertStringContainsString('Loja Login TG', $ask['text']);
        $this->assertTrue($ask['reply_markup']['keyboard'][0][0]['request_contact']);
        $this->getJson("{$this->base()}/{$code}")->assertOk()->assertJson(['status' => 'pending']);

        // Número no formato do Telegram (com DDI, sem o +)
        $this->update(['contact' => ['phone_number' => '5521975278220', 'first_name' => 'Carla', 'user_id' => self::CHAT]], 2);
        $this->assertTrue($this->lastMessage()['reply_markup']['remove_keyboard']);

        $token = $this->getJson("{$this->base()}/{$code}")->assertOk()->assertJson(['status' => 'approved'])->json('token');
        $this->assertNotEmpty($token);
        // O token vale no "Meus pedidos" e só é entregue uma vez
        $this->withHeaders(['X-Customer-Token' => $token])->getJson("/api/v1/public/catalog/{$this->company->slug}/account/orders")
            ->assertOk()->assertJson(['customer_name' => 'Carla']);
        $this->getJson("{$this->base()}/{$code}")->assertOk()->assertJson(['status' => 'expired']);

        // Os avisos dos pedidos passam a chegar nessa conversa
        $this->assertSame(self::CHAT, (int) TelegramCustomerLink::where('phone_key', Customer::phoneKey('21975278220'))->value('chat_id'));
    }

    public function test_contato_de_outra_pessoa_nao_vale(): void
    {
        $code = $this->startLogin();
        $this->update(['contact' => ['phone_number' => '5521975278220', 'first_name' => 'Carla', 'user_id' => 123]], 2);

        $this->getJson("{$this->base()}/{$code}")->assertOk()->assertJson(['status' => 'pending']);
        $this->assertStringContainsString('seu próprio número', $this->lastMessage()['text']);
        $this->assertSame(0, TelegramCustomerLink::count());
    }

    public function test_numero_sem_pedidos_na_loja_nao_entra(): void
    {
        $code = $this->startLogin();
        $this->update(['contact' => ['phone_number' => '5511988887777', 'user_id' => self::CHAT]], 2);

        $this->getJson("{$this->base()}/{$code}")->assertOk()->assertJson(['status' => 'not_customer'])->assertJsonMissing(['token']);
        $this->assertStringContainsString('não tem pedidos', $this->lastMessage()['text']);
    }

    public function test_contato_sem_login_pendente_e_codigo_invalido(): void
    {
        $this->update(['contact' => ['phone_number' => '5521975278220', 'user_id' => self::CHAT]]);
        $this->assertStringContainsString('Entrar pelo Telegram', $this->lastMessage()['text']);

        $this->getJson("{$this->base()}/l_".str_repeat('a', 30))->assertOk()->assertJson(['status' => 'expired']);
        $this->getJson("{$this->base()}/qualquer")->assertNotFound();
    }

    public function test_indisponivel_sem_o_bot_da_plataforma(): void
    {
        $this->getJson("/api/v1/public/catalog/{$this->company->slug}")->assertOk()->assertJson(['customer_telegram_login' => true]);

        config(['services.telegram.platform_token' => null]);
        $this->postJson($this->base())->assertStatus(422);
    }
}
