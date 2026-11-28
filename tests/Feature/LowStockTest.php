<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Quote;
use App\Models\User;
use App\Services\WhatsAppMessenger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Estoque mínimo: cadastro no produto e nas variações, lista "Repor estoque", contador e aviso no WhatsApp. */
class LowStockTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $ownerToken;

    private string $productionToken;

    private array $notified = [];

    protected function setUp(): void
    {
        parent::setUp();
        // 10h em São Paulo
        Carbon::setTestNow(Carbon::parse('2026-11-15 13:00:00', 'UTC'));
        $this->company = Company::create(['name' => 'Loja Estoque', 'slug' => 'loja-estoque', 'plan' => Company::PLAN_PRO]);
        $this->company->setting()->create(['default_failure_rate' => 10, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $owner = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_OWNER]);
        $production = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_PRODUCTION]);
        $this->ownerToken = $owner->createToken('api')->plainTextToken;
        $this->productionToken = $production->createToken('api')->plainTextToken;

        $this->mock(WhatsAppMessenger::class, function ($mock) {
            $mock->shouldReceive('notifyStore')->andReturnUsing(function ($company, $text) {
                $this->notified[] = $text;

                return true;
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

    private function sell(Product $product, ?ProductVariation $variation, int $quantity, string $when): void
    {
        $quote = Quote::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Venda', 'status' => Quote::STATUS_APPROVED, 'production_status' => Quote::PRODUCTION_PENDING,
            'quantity' => 1, 'final_price' => 10, 'print_time_minutes' => 0, 'material_weight_g' => 0, 'approved_at' => Carbon::parse($when),
        ]);
        DB::table('quote_items')->insert([
            'quote_id' => $quote->id, 'type' => 'product', 'product_id' => $product->id, 'product_variation_id' => $variation?->id,
            'description' => $product->name, 'quantity' => $quantity, 'unit_price' => 10, 'unit_cost' => 1, 'amount' => 10 * $quantity,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_min_stock_is_saved_listed_counted_and_notified_once(): void
    {
        // Produto simples com mínimo pelo cadastro
        $keyring = $this->as($this->ownerToken)->postJson('/api/v1/products', ['name' => 'Chaveiro', 'cost' => 5, 'sale_price' => 15, 'stock_quantity' => 3, 'min_stock' => 5])
            ->assertCreated()->assertJsonPath('min_stock', 5)->json('id');
        $keyring = Product::find($keyring);
        // Vendeu 30 nos últimos 30 dias (1/dia): 3 em estoque dá 3 dias; repor até max(2×5, 30) = 30 → 27
        $this->sell($keyring, null, 30, '2026-11-01 15:00:00');
        $this->sell($keyring, null, 50, '2026-09-01 15:00:00'); // fora dos 30 dias

        // Produto com variações: só a variação abaixo do mínimo entra
        $vase = Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Vaso', 'slug' => 'vaso', 'sale_price' => 40, 'active' => true, 'stock_quantity' => 0]);
        $blue = $vase->variations()->create(['color' => 'Azul', 'stock_quantity' => 0, 'min_stock' => 2, 'active' => true, 'position' => 0]);
        $red = $vase->variations()->create(['color' => 'Vermelho', 'stock_quantity' => 8, 'min_stock' => 2, 'active' => true, 'position' => 1]);
        // Mínimo pela edição das variações (sem mandar min_stock, o que estava fica)
        $this->as($this->ownerToken)->putJson("/api/v1/products/{$vase->id}", ['name' => 'Vaso', 'cost' => 5, 'variations' => [
            ['id' => $blue->id, 'color' => 'Azul', 'stock_quantity' => 0],
            ['id' => $red->id, 'color' => 'Vermelho', 'stock_quantity' => 8, 'min_stock' => 10],
        ]])->assertOk();
        $this->assertSame(2, $blue->fresh()->min_stock);
        $this->assertSame(10, $red->fresh()->min_stock);

        // Sem mínimo, inativo e acima do mínimo ficam de fora
        Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Sem mínimo', 'slug' => 'sem-minimo', 'sale_price' => 1, 'active' => true, 'stock_quantity' => 0]);
        Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Inativo', 'slug' => 'inativo', 'sale_price' => 1, 'active' => false, 'stock_quantity' => 0, 'min_stock' => 3]);
        Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Cheio', 'slug' => 'cheio', 'sale_price' => 1, 'active' => true, 'stock_quantity' => 9, 'min_stock' => 3]);

        $res = $this->as($this->productionToken)->getJson('/api/v1/products/low-stock')->assertOk()
            ->assertJsonPath('count', 3)
            ->assertJsonPath('out_of_stock', 1)
            // Zerado primeiro
            ->assertJsonPath('items.0.name', 'Vaso')
            ->assertJsonPath('items.0.variation', 'Azul')
            ->assertJsonPath('items.0.suggested', 4);
        $chaveiro = collect($res->json('items'))->firstWhere('name', 'Chaveiro');
        $this->assertSame(30, $chaveiro['sold_30d']);
        $this->assertSame(3, $chaveiro['days_left']);
        $this->assertSame(27, $chaveiro['suggested']);
        $this->as($this->productionToken)->getJson('/api/v1/products/low-stock/count')->assertOk()->assertJsonPath('count', 3);

        // Aviso no WhatsApp: só com WhatsApp conectado, uma vez por produto até repor
        $this->artisan('stock:notify-low')->assertSuccessful();
        $this->assertCount(0, $this->notified);
        $this->company->forceFill(['whatsapp_session_name' => 'loja-estoque'])->save();
        $this->artisan('stock:notify-low')->assertSuccessful();
        $this->assertCount(1, $this->notified);
        $this->assertStringContainsString('• Vaso (Azul): *acabou*', $this->notified[0]);
        $this->assertStringContainsString('• Chaveiro: 3 em estoque (mínimo 5)', $this->notified[0]);
        $this->artisan('stock:notify-low')->assertSuccessful();
        $this->assertCount(1, $this->notified);

        // Repôs o chaveiro: sai da lista e o aviso volta a valer; vendeu de novo até o mínimo → avisa de novo só ele
        $keyring->update(['stock_quantity' => 20]);
        $this->artisan('stock:notify-low')->assertSuccessful();
        $this->assertNull($keyring->fresh()->low_stock_notified_at);
        $this->assertCount(1, $this->notified);
        $keyring->update(['stock_quantity' => 4]);
        $this->artisan('stock:notify-low')->assertSuccessful();
        $this->assertCount(2, $this->notified);
        $this->assertStringContainsString('Chaveiro', $this->notified[1]);
        $this->assertStringNotContainsString('Vaso', $this->notified[1]);

        // À noite não avisa
        $keyring->update(['stock_quantity' => 20]);
        $this->artisan('stock:notify-low')->assertSuccessful();
        $keyring->update(['stock_quantity' => 1]);
        Carbon::setTestNow(Carbon::parse('2026-11-16 01:00:00', 'UTC'));
        $this->artisan('stock:notify-low')->assertSuccessful();
        $this->assertCount(2, $this->notified);

        // Tirar o mínimo tira da lista
        $this->as($this->ownerToken)->putJson("/api/v1/products/{$keyring->id}", ['name' => 'Chaveiro', 'cost' => 5, 'min_stock' => null])->assertOk();
        $this->as($this->ownerToken)->getJson('/api/v1/products/low-stock/count')->assertJsonPath('count', 2);
    }
}
