<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\OfferDelivery;
use App\Models\OfferSeries;
use App\Models\Product;
use App\Models\TelegramChat;
use App\Models\User;
use App\Services\Telegram\TelegramFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Telegram, fase 1: bot da loja, grupos/canais em que ele é admin e ofertas saindo por ele (sem travar no WhatsApp). */
class TelegramOffersTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456789:AAHfakeTokenForTestsOnly_abcdefghijk';

    private const CHANNEL = -1001234567890;

    private const GROUP = -1009876543210;

    private Company $company;

    private string $token;

    /** Respostas do Telegram por método (a última chamada de cada uma fica em $this->calls). */
    private array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.api_url' => 'https://tg.test', 'services.waha.url' => null]);
        $this->company = Company::create(['name' => 'Loja TG', 'slug' => 'loja-tg', 'plan' => Company::PLAN_PRO, 'catalog_enabled' => true]);
        $this->company->setting()->create(['default_failure_rate' => 10, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $owner = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_OWNER]);
        $this->token = $owner->createToken('api')->plainTextToken;

        $this->responses = [
            'getMe' => ['ok' => true, 'result' => ['id' => 555, 'is_bot' => true, 'first_name' => 'Loja TG Bot', 'username' => 'lojatg_bot']],
            'deleteWebhook' => ['ok' => true, 'result' => true],
            'getUpdates' => ['ok' => true, 'result' => []],
            'getChat' => ['ok' => true, 'result' => ['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'Ofertas TG', 'username' => 'ofertastg']],
            'getChatMember' => ['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true]],
            'exportChatInviteLink' => ['ok' => true, 'result' => 'https://t.me/+convite'],
            'sendMessage' => ['ok' => true, 'result' => ['message_id' => 1]],
            'sendPhoto' => ['ok' => true, 'result' => ['message_id' => 2]],
        ];
        Http::fake(function (HttpRequest $request) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $body = $this->responses[$method] ?? ['ok' => false, 'error_code' => 404, 'description' => 'Not Found'];

            return Http::response($body, $body['ok'] ? 200 : ($body['error_code'] ?? 400));
        });
    }

    private function api()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token);
    }

    private function connect(): void
    {
        $this->api()->postJson('/api/v1/telegram', ['token' => self::TOKEN])->assertOk();
    }

    private function sent(string $method): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => basename(parse_url($pair[0]->url(), PHP_URL_PATH)) === $method)
            ->map(fn ($pair) => $pair[0])
            ->values()->all();
    }

    public function test_formata_o_texto_do_whatsapp_em_html_do_telegram(): void
    {
        $html = TelegramFormat::fromWhatsApp("🔥 *Caneca 3D*\nDe ~R\$ 20,00~ por *R\$ 15,00*\n_novidade_ <3 & cia\n👉 https://loja.test/p/caneca_azul_g?o=ab_c");

        $this->assertStringContainsString('<b>Caneca 3D</b>', $html);
        $this->assertStringContainsString('De <s>R$ 20,00</s> por <b>R$ 15,00</b>', $html);
        $this->assertStringContainsString('<i>novidade</i> &lt;3 &amp; cia', $html);
        // Sublinhado dentro do link não vira itálico
        $this->assertStringContainsString('https://loja.test/p/caneca_azul_g?o=ab_c', $html);
        $this->assertSame(mb_strlen("Caneca 3D"), TelegramFormat::visibleLength('<b>Caneca 3D</b>'));
    }

    public function test_conecta_o_bot_e_guarda_a_chave_criptografada(): void
    {
        $this->api()->postJson('/api/v1/telegram', ['token' => 'nao-e-chave'])->assertStatus(422)->assertJsonValidationErrors('token');

        $res = $this->api()->postJson('/api/v1/telegram', ['token' => self::TOKEN])->assertOk()
            ->assertJson(['connected' => true, 'username' => 'lojatg_bot', 'url' => 'https://t.me/lojatg_bot']);
        $this->assertStringNotContainsString(self::TOKEN, $res->getContent());

        $raw = DB::table('companies')->where('id', $this->company->id)->value('telegram_bot_token');
        $this->assertNotSame(self::TOKEN, $raw);
        $this->assertSame(self::TOKEN, $this->company->fresh()->telegram_bot_token);
        $this->assertStringNotContainsString(self::TOKEN, $this->api()->getJson('/api/v1/me')->getContent());

        // Chave revogada no @BotFather
        $this->responses['getMe'] = ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'];
        $this->api()->postJson('/api/v1/telegram', ['token' => self::TOKEN])->assertStatus(422)
            ->assertJsonValidationErrors(['token' => 'O Telegram não reconheceu essa chave']);
    }

    public function test_lista_grupos_e_canais_em_que_o_bot_entrou(): void
    {
        $this->connect();
        $this->responses['getUpdates'] = ['ok' => true, 'result' => [
            ['update_id' => 10, 'my_chat_member' => [
                'chat' => ['id' => self::CHANNEL, 'type' => 'channel', 'title' => 'Ofertas TG', 'username' => 'ofertastg'],
                'new_chat_member' => ['status' => 'administrator', 'can_post_messages' => true],
            ]],
            ['update_id' => 11, 'my_chat_member' => [
                'chat' => ['id' => self::GROUP, 'type' => 'supergroup', 'title' => 'Clientes VIP'],
                'new_chat_member' => ['status' => 'member'],
            ]],
            // Canal em que o bot entrou sem poder publicar
            ['update_id' => 12, 'my_chat_member' => [
                'chat' => ['id' => -100555, 'type' => 'channel', 'title' => 'Sem permissão'],
                'new_chat_member' => ['status' => 'administrator', 'can_post_messages' => false],
            ]],
        ]];

        $chats = $this->api()->getJson('/api/v1/telegram/chats')->assertOk()->json();

        $this->assertCount(3, $chats);
        $byTitle = collect($chats)->keyBy('title');
        $this->assertTrue($byTitle['Ofertas TG']['can_post']);
        $this->assertTrue($byTitle['Clientes VIP']['can_post']);
        $this->assertFalse($byTitle['Sem permissão']['can_post']);
        $this->assertSame(13, (int) $this->company->fresh()->telegram_updates_offset);

        // Próxima leitura continua de onde parou
        $this->api()->getJson('/api/v1/telegram/chats')->assertOk();
        $reads = $this->sent('getUpdates');
        $this->assertSame(13, json_decode(end($reads)->body(), true)['offset']);
    }

    public function test_cria_a_divulgacao_no_telegram_e_a_oferta_sai_pelo_bot(): void
    {
        $this->connect();
        $chat = TelegramChat::create(['company_id' => $this->company->id, 'chat_id' => self::CHANNEL, 'type' => 'channel', 'title' => 'Ofertas TG', 'username' => 'ofertastg', 'bot_status' => 'administrator', 'can_post' => true]);

        $series = $this->api()->postJson('/api/v1/offers', ['platform' => 'telegram', 'telegram_chat_id' => $chat->id])
            ->assertCreated()
            ->assertJson(['platform' => 'telegram', 'telegram_type' => 'channel', 'name' => 'Ofertas TG', 'channel_invite' => 'https://t.me/ofertastg'])
            ->json();
        $this->assertSame((string) self::CHANNEL, OfferSeries::find($series['id'])->channel_jid);

        // O mesmo canal não entra duas vezes
        $this->api()->postJson('/api/v1/offers', ['platform' => 'telegram', 'telegram_chat_id' => $chat->id])->assertStatus(422);

        // Um canal do WhatsApp (desconectado) na mesma loja: não pode travar o Telegram
        $wa = OfferSeries::create(['company_id' => $this->company->id, 'kind' => 'channel', 'name' => 'Canal WA', 'slug' => 'canal-wa', 'channel_jid' => '123@newsletter', 'active' => true]);

        $product = Product::create(['company_id' => $this->company->id, 'name' => 'Caneca Azul', 'sku' => 'C1', 'cost' => 10, 'sale_price' => 49.9, 'stock_quantity' => 5, 'active' => true, 'show_in_catalog' => true]);
        $this->api()->postJson('/api/v1/offers/post', ['product_id' => $product->id])->assertOk()->assertJson(['deliveries' => 2]);

        $this->artisan('offers:send')->assertSuccessful();

        $tg = OfferDelivery::where('offer_series_id', $series['id'])->first();
        $this->assertSame(OfferDelivery::STATUS_SENT, $tg->status, (string) $tg->error);
        $this->assertSame('Ofertas TG (Telegram)', $tg->target_label);
        $this->assertSame(OfferDelivery::STATUS_PENDING, OfferDelivery::where('offer_series_id', $wa->id)->value('status'));

        $message = json_decode($this->sent('sendMessage')[0]->body(), true);
        $this->assertSame(self::CHANNEL, (int) $message['chat_id']);
        $this->assertSame('HTML', $message['parse_mode']);
        $this->assertStringContainsString('<b>Caneca Azul</b>', $message['text']);
        $this->assertStringContainsString('<b>R$ 49,90</b>', $message['text']);
    }

    public function test_muitas_mensagens_no_telegram_deixa_a_entrega_na_fila(): void
    {
        $this->connect();
        $series = OfferSeries::create(['company_id' => $this->company->id, 'platform' => 'telegram', 'kind' => 'channel', 'name' => 'TG', 'slug' => 'tg', 'channel_jid' => (string) self::CHANNEL, 'active' => true]);
        $product = Product::create(['company_id' => $this->company->id, 'name' => 'Vaso', 'sku' => 'V1', 'cost' => 10, 'sale_price' => 30, 'stock_quantity' => 5, 'active' => true, 'show_in_catalog' => true]);
        $this->api()->postJson('/api/v1/offers/post', ['product_id' => $product->id])->assertOk();

        $this->responses['sendMessage'] = ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 5', 'parameters' => ['retry_after' => 5]];
        $this->artisan('offers:send')->assertSuccessful();
        $this->assertSame(OfferDelivery::STATUS_PENDING, OfferDelivery::where('offer_series_id', $series->id)->value('status'));

        // Chave revogada: falha, e o erro não leva a chave
        $this->responses['sendMessage'] = ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'];
        $this->artisan('offers:send')->assertSuccessful();
        $delivery = OfferDelivery::where('offer_series_id', $series->id)->first();
        $this->assertSame(OfferDelivery::STATUS_FAILED, $delivery->status);
        $this->assertStringNotContainsString(self::TOKEN, (string) $delivery->error);
    }

    public function test_desconectar_pausa_as_divulgacoes_do_telegram(): void
    {
        $this->connect();
        $series = OfferSeries::create(['company_id' => $this->company->id, 'platform' => 'telegram', 'kind' => 'channel', 'name' => 'TG', 'slug' => 'tg', 'channel_jid' => (string) self::CHANNEL, 'active' => true]);

        $this->api()->deleteJson('/api/v1/telegram')->assertOk()->assertJson(['connected' => false]);

        $this->assertFalse($series->fresh()->active);
        $this->assertNull($this->company->fresh()->telegram_bot_token);
    }

    public function test_so_o_pro_conecta_o_telegram(): void
    {
        $this->company->update(['plan' => Company::PLAN_ESSENTIAL]);
        $this->api()->getJson('/api/v1/telegram')->assertStatus(403);
    }
}
