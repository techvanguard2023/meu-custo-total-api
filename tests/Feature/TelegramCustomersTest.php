<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\TelegramCustomerLink;
use App\Models\User;
use App\Services\WhatsAppMessenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Telegram, fase 3: o cliente liga o Telegram ao telefone e recebe lá os avisos que a loja manda pelo WhatsApp. */
class TelegramCustomersTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'segredo-do-webhook_123';

    private const CHAT = 555444333;

    private const PHONE = '(21) 97527-8220';

    private Company $company;

    private Customer $customer;

    private string $panelToken;

    private string $portalToken;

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
        ]);
        $this->company = Company::create(['name' => 'Loja Cliente TG', 'slug' => 'loja-cliente-tg', 'plan' => Company::PLAN_PRO]);
        $this->company->forceFill(['catalog_enabled' => true, 'catalog_token' => Str::random(20), 'whatsapp_session_name' => 'loja-cliente-tg'])->save();
        $this->customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Bruna Silva', 'phone' => self::PHONE]);

        $user = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_OWNER]);
        $this->panelToken = $user->createToken('api')->plainTextToken;

        $this->portalToken = Str::random(64);
        DB::table('customer_portal_sessions')->insert([
            'company_id' => $this->company->id,
            'scope' => 'customer',
            'phone_key' => Customer::phoneKey(self::PHONE),
            'token_hash' => hash('sha256', $this->portalToken),
            'expires_at' => now()->addDay(),
            'last_used_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->responses = [
            'sendMessage' => ['ok' => true, 'result' => ['message_id' => 1]],
            'sendPhoto' => ['ok' => true, 'result' => ['message_id' => 2]],
            'getUpdates' => ['ok' => true, 'result' => []],
        ];
        Http::fake(function (HttpRequest $request) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $body = $this->responses[$method] ?? ['ok' => false, 'error_code' => 404, 'description' => 'Not Found'];

            return Http::response($body, $body['ok'] ? 200 : $body['error_code']);
        });
    }

    private function portal()
    {
        return $this->withHeaders(['X-Customer-Token' => $this->portalToken]);
    }

    private function messages(string $method = 'sendMessage'): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => basename(parse_url($pair[0]->url(), PHP_URL_PATH)) === $method)
            ->map(fn ($pair) => $method === 'sendMessage' ? json_decode($pair[0]->body(), true) : $pair[0]->body())
            ->values()->all();
    }

    private function last(): array
    {
        $all = $this->messages();

        return $all[count($all) - 1] ?? [];
    }

    private function start(string $code, int $updateId = 1)
    {
        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->postJson('/api/v1/telegram/webhook', [
            'update_id' => $updateId,
            'message' => [
                'chat' => ['id' => self::CHAT, 'type' => 'private'],
                'from' => ['id' => self::CHAT, 'first_name' => 'Bruna'],
                'text' => "/start {$code}",
            ],
        ])->assertOk();
    }

    private function linkFromPortal(): void
    {
        $url = $this->portal()->postJson("/api/v1/public/catalog/{$this->company->slug}/account/telegram/link")->assertOk()->json('url');
        $this->assertStringStartsWith('https://t.me/MeuCustoTotalBot?start=c_', $url);
        $this->start(substr($url, strpos($url, '=') + 1));
    }

    public function test_cliente_liga_o_telegram_pelo_meus_pedidos(): void
    {
        $this->portal()->getJson("/api/v1/public/catalog/{$this->company->slug}/account/telegram")
            ->assertOk()->assertJson(['available' => true, 'linked' => false, 'bot_username' => 'MeuCustoTotalBot']);

        $this->linkFromPortal();

        $link = TelegramCustomerLink::first();
        $this->assertSame(Customer::phoneKey(self::PHONE), $link->phone_key);
        $this->assertSame(self::CHAT, (int) $link->chat_id);
        $this->assertStringContainsString('Loja Cliente TG', $this->last()['text']);

        $this->portal()->getJson("/api/v1/public/catalog/{$this->company->slug}/account/telegram")
            ->assertOk()->assertJson(['linked' => true, 'name' => 'Bruna'])->assertJsonMissing(['chat_id' => self::CHAT]);

        // Sem sessão do "Meus pedidos": nada feito
        $this->withHeaders(['X-Customer-Token' => 'invalido'])->postJson("/api/v1/public/catalog/{$this->company->slug}/account/telegram/link")->assertStatus(401);

        $this->portal()->deleteJson("/api/v1/public/catalog/{$this->company->slug}/account/telegram")->assertOk()->assertJson(['linked' => false]);
        $this->assertSame(0, TelegramCustomerLink::count());
    }

    public function test_avisos_ao_cliente_chegam_no_telegram_mesmo_sem_whatsapp(): void
    {
        $messenger = app(WhatsAppMessenger::class);
        // Ainda não ligou: o WhatsApp (desconectado aqui) é o único caminho
        $this->assertFalse($messenger->deliver($this->company, self::PHONE, 'Seu pedido está *pronto*')['sent']);
        $this->assertCount(0, $this->messages());

        $this->linkFromPortal();
        // Outro formato do mesmo número (com DDI) também encontra o cliente
        $result = $messenger->deliver($this->company, '5521975278220', 'Seu pedido está *pronto*');
        $this->assertTrue($result['sent']);
        $last = $this->last();
        $this->assertSame(self::CHAT, (int) $last['chat_id']);
        $this->assertStringContainsString('<b>pronto</b>', $last['text']);
        $this->assertStringContainsString('Loja Cliente TG', $last['text']);

        // Pix: QR Code (imagem) e depois o código
        $sent = $messenger->deliverMessages($this->company, self::PHONE, [
            ['type' => 'image', 'data' => base64_encode('png-bytes'), 'mimetype' => 'image/png', 'filename' => 'pix.png', 'caption' => 'QR Code do Pix'],
            ['type' => 'text', 'text' => '00020126codigo'],
        ]);
        $this->assertTrue($sent['sent']);
        $this->assertCount(1, $this->messages('sendPhoto'));
        $this->assertStringContainsString('00020126codigo', $this->last()['text']);

        // Loja fora do Pro: não manda
        $this->company->update(['plan' => Company::PLAN_FREE]);
        $before = count($this->messages());
        $this->assertFalse($messenger->deliver($this->company->fresh(), self::PHONE, 'oi')['sent']);
        $this->assertCount($before, $this->messages());
    }

    public function test_cliente_que_bloqueou_o_bot_e_desligado(): void
    {
        $this->linkFromPortal();
        $this->responses['sendMessage'] = ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'];

        $this->assertFalse(app(WhatsAppMessenger::class)->deliver($this->company, self::PHONE, 'oi')['sent']);
        $this->assertSame(0, TelegramCustomerLink::count());
    }

    public function test_parar_desliga_os_avisos_do_cliente(): void
    {
        $this->linkFromPortal();
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->postJson('/api/v1/telegram/webhook', [
            'update_id' => 2,
            'message' => ['chat' => ['id' => self::CHAT, 'type' => 'private'], 'from' => ['id' => self::CHAT], 'text' => '/parar'],
        ])->assertOk();

        $this->assertSame(0, TelegramCustomerLink::count());
        $this->assertStringContainsString('pedidos pararam', $this->last()['text']);
    }

    public function test_link_expirado_ou_inventado_nao_liga(): void
    {
        $this->start('c_codigoQueNaoExisteAqui123456');

        $this->assertSame(0, TelegramCustomerLink::count());
        $this->assertStringContainsString('expirou', $this->last()['text']);
    }

    public function test_loja_manda_convite_pelo_perfil_do_cliente(): void
    {
        $this->withToken($this->panelToken)->getJson("/api/v1/customers/{$this->customer->id}/telegram")
            ->assertOk()->assertJson(['available' => true, 'linked' => false]);

        $res = $this->withToken($this->panelToken)->postJson("/api/v1/customers/{$this->customer->id}/telegram-invite", ['send' => true])
            ->assertOk()->assertJson(['sent' => false, 'reason' => 'not_connected']);
        $this->assertStringContainsString($res->json('url'), $res->json('message'));
        $this->assertStringContainsString('Bruna', $res->json('message'));

        // O convite liga o telefone do cliente
        $url = $res->json('url');
        $this->start(substr($url, strpos($url, '=') + 1));
        $this->assertSame(1, TelegramCustomerLink::where('phone_key', Customer::phoneKey(self::PHONE))->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($this->panelToken)->getJson("/api/v1/customers/{$this->customer->id}/telegram")->assertOk()->assertJson(['linked' => true]);

        // Cliente sem telefone e loja sem o bot da plataforma
        $semTelefone = Customer::create(['company_id' => $this->company->id, 'name' => 'Sem Fone']);
        $this->withToken($this->panelToken)->postJson("/api/v1/customers/{$semTelefone->id}/telegram-invite")->assertStatus(422);
        config(['services.telegram.platform_token' => null]);
        $this->withToken($this->panelToken)->postJson("/api/v1/customers/{$this->customer->id}/telegram-invite")->assertStatus(422);

        // Cliente de outra loja
        $outra = Company::create(['name' => 'Outra', 'slug' => 'outra-tg3', 'plan' => Company::PLAN_PRO]);
        $alheio = Customer::create(['company_id' => $outra->id, 'name' => 'Alheio', 'phone' => '11999998888']);
        $this->withToken($this->panelToken)->getJson("/api/v1/customers/{$alheio->id}/telegram")->assertNotFound();
    }
}
