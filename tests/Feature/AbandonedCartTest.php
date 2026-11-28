<?php

namespace Tests\Feature;

use App\Models\CatalogCart;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use App\Services\WhatsAppMessenger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Carrinho abandonado: o catálogo guarda o carrinho, a loja vê os largados e lembra o cliente pelo WhatsApp. */
class AbandonedCartTest extends TestCase
{
    use RefreshDatabase;

    private const UA = ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Safari/604.1'];

    private Company $company;

    private Product $product;

    private string $ownerToken;

    private string $salesToken;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        // 15/11/2026 10h em São Paulo
        Carbon::setTestNow(Carbon::parse('2026-11-15 13:00:00', 'UTC'));
        $this->company = Company::create(['name' => 'Loja 3D', 'slug' => 'loja-3d', 'plan' => Company::PLAN_PRO]);
        $this->company->forceFill(['catalog_enabled' => true, 'catalog_token' => 'tok-carrinho', 'whatsapp_session_name' => 'loja-3d'])->save();
        $this->company->setting()->create(['default_failure_rate' => 10, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $this->product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Chaveiro', 'slug' => 'chaveiro', 'sale_price' => 15,
            'active' => true, 'show_in_catalog' => true,
        ]);
        $owner = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_OWNER]);
        $sales = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_SALES]);
        $this->ownerToken = $owner->createToken('api')->plainTextToken;
        $this->salesToken = $sales->createToken('api')->plainTextToken;

        $this->mock(WhatsAppMessenger::class, function ($mock) {
            $mock->shouldReceive('deliver')->andReturnUsing(function ($company, $phone, $text) {
                $this->sent[] = ['phone' => $phone, 'text' => $text];

                return ['sent' => true, 'reason' => null];
            });
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function syncCart(string $key, array $items, array $extra = [], array $headers = [])
    {
        return $this->putJson('/api/v1/public/catalog/loja-3d/cart', ['key' => $key, 'items' => $items] + $extra, self::UA + $headers);
    }

    private function line(int $quantity = 2, array $extra = []): array
    {
        return ['product_id' => $this->product->id, 'variation_id' => null, 'option_ids' => [], 'quantity' => $quantity, 'unit_price' => 15] + $extra;
    }

    public function test_catalog_cart_is_saved_listed_reminded_and_recovered(): void
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Maria Souza', 'phone' => '(11) 98888-7777']);
        $session = Str::random(64);
        DB::table('customer_portal_sessions')->insert([
            'company_id' => $this->company->id, 'scope' => 'customer', 'phone_key' => Customer::phoneKey($customer->phone),
            'token_hash' => hash('sha256', $session), 'expires_at' => now()->addDay(), 'last_used_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Logada em "Meus pedidos": o carrinho fica ligado ao cadastro
        $keyA = 'aaaaaaaa-1111-2222-3333-444444444444';
        $this->syncCart($keyA, [$this->line(2)], [], ['X-Customer-Token' => $session])->assertNoContent();
        // Anônimo que digitou o WhatsApp; produto de outra loja e fora do catálogo são descartados
        $hidden = Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Oculto', 'slug' => 'oculto', 'sale_price' => 5, 'active' => true, 'show_in_catalog' => false]);
        $keyB = 'bbbbbbbb-1111-2222-3333-444444444444';
        $this->syncCart($keyB, [$this->line(1), ['product_id' => $hidden->id, 'quantity' => 1, 'unit_price' => 5]], ['phone' => '(21) 97777-6666', 'name' => 'João'])->assertNoContent();
        // Anônimo sem contato
        $keyC = 'cccccccc-1111-2222-3333-444444444444';
        $this->syncCart($keyC, [$this->line(3)])->assertNoContent();
        // Robô não grava
        $this->putJson('/api/v1/public/catalog/loja-3d/cart', ['key' => 'dddddddd-1111-2222-3333-444444444444', 'items' => [$this->line()]], ['User-Agent' => 'Googlebot/2.1'])->assertNoContent();

        $a = CatalogCart::where('cart_key', $keyA)->first();
        $this->assertSame($customer->id, $a->customer_id);
        $this->assertSame(2, $a->item_count);
        $this->assertSame('30.00', $a->total);
        $b = CatalogCart::where('cart_key', $keyB)->first();
        $this->assertCount(1, $b->items);
        $this->assertSame('(21) 97777-6666', $b->phone);
        $this->assertSame(3, CatalogCart::count());

        // O link do lembrete abre o mesmo carrinho em outro navegador
        $this->getJson("/api/v1/public/catalog/loja-3d/cart/{$keyA}", self::UA)->assertOk()
            ->assertJsonPath('items.0.product_id', $this->product->id)->assertJsonPath('items.0.quantity', 2);
        $this->getJson('/api/v1/public/catalog/loja-3d/cart/zzzzzzzz-1111-2222-3333-444444444444', self::UA)->assertNotFound();

        // Recém-criados ainda não são abandonados
        $this->as($this->ownerToken)->getJson('/api/v1/abandoned-carts')->assertOk()
            ->assertJsonPath('summary.abandoned_count', 0)->assertJsonPath('summary.active_now', 3);

        Carbon::setTestNow(now()->addMinutes(90));
        $list = $this->as($this->salesToken)->getJson('/api/v1/abandoned-carts')->assertOk()
            ->assertJsonPath('summary.abandoned_count', 3)
            ->assertJsonPath('summary.contactable_count', 2)
            ->assertJsonPath('summary.abandoned_total', 90)
            ->assertJsonPath('top_products.0.name', 'Chaveiro')
            ->assertJsonPath('top_products.0.quantity', 6);
        $rowA = collect($list->json('items'))->firstWhere('id', $a->id);
        $this->assertSame('Maria Souza', $rowA['name']);
        $this->assertSame('abandoned', $rowA['status']);
        $this->assertStringStartsWith('https://wa.me/5511988887777?text=', $rowA['whatsapp_url']);
        $this->assertNull(collect($list->json('items'))->firstWhere('id', CatalogCart::where('cart_key', $keyC)->value('id'))['whatsapp_url']);

        // Lembrete manual pelo WhatsApp da loja
        $this->as($this->salesToken)->postJson("/api/v1/abandoned-carts/{$a->id}/remind")->assertOk()
            ->assertJsonPath('cart.reminded_by', 'manual');
        $this->assertSame('(11) 98888-7777', $this->sent[0]['phone']);
        $this->assertStringContainsString('Olá, Maria!', $this->sent[0]['text']);
        $this->assertStringContainsString('• 2x Chaveiro', $this->sent[0]['text']);
        $this->assertStringContainsString('R$ 30,00', $this->sent[0]['text']);
        $this->assertStringContainsString('/catalog/loja-3d?carrinho='.$keyA, $this->sent[0]['text']);
        $cRow = CatalogCart::where('cart_key', $keyC)->first();
        $this->as($this->salesToken)->postJson("/api/v1/abandoned-carts/{$cRow->id}/remind")->assertStatus(422);

        // Ela volta pelo link e envia: recuperado
        $this->postJson('/api/v1/public/catalog/loja-3d/cart/sent', ['key' => $keyA], self::UA)->assertNoContent();
        // Carrinho enviado não volta a ser ativo
        $this->syncCart($keyA, [$this->line(5)])->assertNoContent();
        $this->assertSame(CatalogCart::STATUS_SENT, $a->fresh()->status);
        $this->assertSame(2, $a->fresh()->item_count);

        $this->as($this->ownerToken)->getJson('/api/v1/abandoned-carts?status=recovered')->assertOk()
            ->assertJsonPath('summary.recovered_count', 1)
            ->assertJsonPath('summary.recovered_total', 30)
            ->assertJsonPath('summary.abandoned_count', 2)
            ->assertJsonPath('items.0.status', 'recovered');

        // Cliente limpou o carrinho: some
        $this->syncCart($keyC, [])->assertNoContent();
        $this->assertNull(CatalogCart::where('cart_key', $keyC)->first());

        // Tirar da lista; de outra loja = 404
        $this->as($this->salesToken)->deleteJson("/api/v1/abandoned-carts/{$b->id}")->assertNoContent();
        $other = Company::create(['name' => 'Outra', 'slug' => 'outra', 'plan' => Company::PLAN_PRO]);
        $foreign = CatalogCart::create(['company_id' => $other->id, 'cart_key' => Str::uuid()->toString(), 'items' => [], 'last_activity_at' => now()]);
        $this->as($this->ownerToken)->deleteJson("/api/v1/abandoned-carts/{$foreign->id}")->assertNotFound();
    }

    public function test_automatic_reminder_settings_access_and_schedule(): void
    {
        // Vendas não configura o lembrete; dono configura (o {link} é obrigatório num texto próprio)
        $this->as($this->salesToken)->putJson('/api/v1/abandoned-carts/settings', ['enabled' => true, 'hours' => 2])->assertForbidden();
        $this->as($this->ownerToken)->putJson('/api/v1/abandoned-carts/settings', ['enabled' => true, 'hours' => 2, 'message' => 'Oi {cliente}'])->assertStatus(422);
        $this->as($this->ownerToken)->putJson('/api/v1/abandoned-carts/settings', ['enabled' => true, 'hours' => 2, 'message' => "Oi {cliente}, seu carrinho: {itens} ({total}) {link}"])
            ->assertOk()->assertJsonPath('enabled', true);

        // Catálogo passa a pedir o WhatsApp no carrinho
        $this->getJson('/api/v1/public/catalog/tok-carrinho', self::UA)->assertOk()->assertJsonPath('cart_reminder', true);

        $old = 'eeeeeeee-1111-2222-3333-444444444444';
        $recent = 'ffffffff-1111-2222-3333-444444444444';
        $bought = '99999999-1111-2222-3333-444444444444';
        $boughtAgain = '88888888-1111-2222-3333-444444444444';
        // Largado há 4 dias (antes de ligar): não lembra
        Carbon::setTestNow(Carbon::parse('2026-11-11 13:00:00', 'UTC'));
        $this->syncCart($old, [$this->line()], ['phone' => '11977776666']);
        Carbon::setTestNow(Carbon::parse('2026-11-15 13:00:00', 'UTC'));
        $this->syncCart($recent, [$this->line(1)], ['phone' => '11966665555', 'name' => 'Ana Lima']);
        $this->syncCart($bought, [$this->line(1)], ['phone' => '11955554444']);
        // O mesmo número enviou outro carrinho depois: não lembra o primeiro
        Carbon::setTestNow(now()->addMinutes(30));
        $this->syncCart($boughtAgain, [$this->line(4)], ['phone' => '(11) 95555-4444']);
        $this->postJson('/api/v1/public/catalog/loja-3d/cart/sent', ['key' => $boughtAgain], self::UA)->assertNoContent();

        // 1h depois: ainda não deu as 2 horas
        Carbon::setTestNow(Carbon::parse('2026-11-15 14:00:00', 'UTC'));
        $this->artisan('carts:remind-abandoned')->assertSuccessful();
        $this->assertCount(0, $this->sent);

        // 2h30 depois (12h30 em Brasília)
        Carbon::setTestNow(Carbon::parse('2026-11-15 15:30:00', 'UTC'));
        $this->artisan('carts:remind-abandoned')->assertSuccessful();
        $this->assertCount(1, $this->sent);
        $this->assertSame('11966665555', $this->sent[0]['phone']);
        $this->assertStringStartsWith('Oi Ana, seu carrinho: 1x Chaveiro (R$ 15,00) http', $this->sent[0]['text']);
        $this->assertSame('auto', CatalogCart::where('cart_key', $recent)->value('reminded_by'));
        $this->assertSame('skipped', CatalogCart::where('cart_key', $bought)->value('reminded_by'));
        $this->assertNull(CatalogCart::where('cart_key', $old)->value('reminded_at'));

        // Cada carrinho lembra uma vez
        $this->artisan('carts:remind-abandoned')->assertSuccessful();
        $this->assertCount(1, $this->sent);

        // "Pulado" pelo automático não conta como lembrado nem recuperado
        $this->postJson('/api/v1/public/catalog/loja-3d/cart/sent', ['key' => $bought], self::UA)->assertNoContent();
        $this->as($this->ownerToken)->getJson('/api/v1/abandoned-carts?status=sent')->assertOk()
            ->assertJsonPath('summary.recovered_count', 0)->assertJsonPath('summary.sent_count', 2);

        // À noite não envia
        $late = 'abababab-1111-2222-3333-444444444444';
        $this->syncCart($late, [$this->line(1)], ['phone' => '11944443333']);
        Carbon::setTestNow(Carbon::parse('2026-11-16 01:00:00', 'UTC')); // 22h em Brasília
        $this->artisan('carts:remind-abandoned')->assertSuccessful();
        $this->assertCount(1, $this->sent);

        // Plano grátis: 403 na tela
        $this->company->update(['plan' => Company::PLAN_FREE]);
        $this->as($this->ownerToken)->getJson('/api/v1/abandoned-carts')->assertForbidden();
    }
}
