<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Product;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Histórico da loja: o que é registrado, como aparece e quem pode ver. */
class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private User $seller;

    private string $ownerToken;

    private string $sellerToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Loja Histórico', 'slug' => 'loja-historico', 'plan' => Company::PLAN_PRO]);
        $this->company->setting()->create(['default_failure_rate' => 10, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $this->owner = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_OWNER, 'name' => 'Dona Rita']);
        $this->seller = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_SALES, 'name' => 'Ana Vendas']);
        $this->ownerToken = $this->owner->createToken('api')->plainTextToken;
        $this->sellerToken = $this->seller->createToken('api')->plainTextToken;
    }

    private function as(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_store_actions_are_recorded_and_listed_for_the_owner(): void
    {
        // Produto: cadastro e mudança de preço/estoque, inclusive numa variação
        $productId = $this->as($this->ownerToken)->postJson('/api/v1/products', ['name' => 'Chaveiro', 'cost' => 5, 'sale_price' => 15, 'stock_quantity' => 5])
            ->assertCreated()->json('id');
        $this->as($this->ownerToken)->putJson("/api/v1/products/{$productId}", ['name' => 'Chaveiro', 'cost' => 5, 'sale_price' => 18, 'stock_quantity' => 2])->assertOk();
        // Salvar sem mudar nada não registra
        $this->as($this->ownerToken)->putJson("/api/v1/products/{$productId}", ['name' => 'Chaveiro', 'cost' => 5, 'sale_price' => 18, 'stock_quantity' => 2])->assertOk();
        $vase = Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Vaso', 'slug' => 'vaso', 'sale_price' => 40, 'active' => true, 'stock_quantity' => 0]);
        $blue = $vase->variations()->create(['color' => 'Azul', 'stock_quantity' => 3, 'active' => true, 'position' => 0]);
        $this->as($this->ownerToken)->putJson("/api/v1/products/{$vase->id}", ['name' => 'Vaso', 'cost' => 5, 'variations' => [
            ['id' => $blue->id, 'color' => 'Azul', 'stock_quantity' => 9],
        ]])->assertOk();

        // Venda: a vendedora muda o recebimento e cancela com motivo
        $sale = Quote::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Kit festa', 'status' => Quote::STATUS_APPROVED, 'production_status' => Quote::PRODUCTION_PENDING,
            'quantity' => 1, 'final_price' => 300, 'amount_paid' => 0, 'print_time_minutes' => 0, 'material_weight_g' => 0, 'approved_at' => now(),
        ]);
        $this->as($this->sellerToken)->patchJson("/api/v1/quotes/{$sale->id}/payment", ['amount_paid' => 100, 'payment_method' => 'pix'])->assertOk();
        $this->as($this->sellerToken)->patchJson("/api/v1/quotes/{$sale->id}/cancel", ['reason' => 'Cliente desistiu'])->assertOk();

        // Equipe: dono muda o perfil da vendedora
        $this->as($this->ownerToken)->putJson("/api/v1/team/{$this->seller->id}", ['role' => User::ROLE_PRODUCTION])->assertOk();

        // Configurações: margem e funcionários
        $this->as($this->ownerToken)->putJson('/api/v1/settings', [
            'electricity_rate_kwh' => 0.9, 'labor_hour_rate' => 20, 'default_failure_rate' => 10, 'default_markup' => 120, 'minimum_order_price' => 0,
        ])->assertOk();

        // Vendedora (agora produção) não vê o histórico
        $this->as($this->sellerToken)->getJson('/api/v1/activity')->assertForbidden();

        $res = $this->as($this->ownerToken)->getJson('/api/v1/activity')->assertOk()->assertJsonPath('total', 7);
        $items = collect($res->json('data'));

        $team = $items->firstWhere('action', 'team.updated');
        $this->assertSame('Dona Rita', $team['user']['name']);
        $this->assertSame('alterou o acesso de "Ana Vendas"', $team['text']);
        $this->assertSame(['sales', 'production'], [$team['changes'][0]['from'], $team['changes'][0]['to']]);

        $cancel = $items->firstWhere('action', 'quote.cancelled');
        $this->assertSame('Ana Vendas', $cancel['user']['name']);
        $this->assertSame('sales', $cancel['user']['role']);
        $this->assertSame("cancelou a venda #{$sale->id} · Kit festa", $cancel['text']);
        $this->assertSame('Cliente desistiu', $cancel['meta']['reason']);
        $this->assertSame("/quotes/{$sale->id}", $cancel['subject']['link']);

        $payment = $items->firstWhere('action', 'quote.payment');
        $changes = collect($payment['changes'])->keyBy('field');
        $this->assertEquals([0, 100], [$changes['amount_paid']['from'], $changes['amount_paid']['to']]);
        $this->assertSame('money', $changes['amount_paid']['kind']);
        $this->assertSame('pix', $changes['payment_method']['to']);

        $price = $items->where('action', 'product.updated')->firstWhere('subject.id', $productId);
        $priceChanges = collect($price['changes'])->keyBy('field');
        $this->assertEquals([15, 18], [$priceChanges['sale_price']['from'], $priceChanges['sale_price']['to']]);
        $this->assertEquals([5, 2], [$priceChanges['stock_quantity']['from'], $priceChanges['stock_quantity']['to']]);
        $this->assertSame('Preço', $priceChanges['sale_price']['label']);

        $variation = $items->where('action', 'product.updated')->firstWhere('subject.id', $vase->id);
        $azul = collect($variation['changes'])->firstWhere('field', 'stock_quantity@Azul');
        $this->assertSame('Estoque (Azul)', $azul['label']);
        $this->assertEquals([3, 9], [$azul['from'], $azul['to']]);

        $settings = $items->firstWhere('action', 'settings.updated');
        $this->assertSame('Margem padrão', collect($settings['changes'])->firstWhere('field', 'default_markup')['label']);

        // Filtros: por grupo, por pessoa e pelo item
        $this->as($this->ownerToken)->getJson('/api/v1/activity?group=sales')->assertOk()->assertJsonPath('total', 2);
        $this->as($this->ownerToken)->getJson("/api/v1/activity?user_id={$this->seller->id}")->assertOk()->assertJsonPath('total', 2);
        $this->as($this->ownerToken)->getJson("/api/v1/activity?subject_type=product&subject_id={$productId}")->assertOk()->assertJsonPath('total', 2);
        $this->as($this->ownerToken)->getJson('/api/v1/activity?search=Kit')->assertOk()->assertJsonPath('total', 2);
        $people = collect($res->json('people'))->pluck('name')->all();
        $this->assertContains('Ana Vendas', $people);

        // Outra loja não enxerga nada daqui
        $other = Company::create(['name' => 'Outra', 'slug' => 'outra-hist', 'plan' => Company::PLAN_PRO]);
        $otherOwner = User::factory()->create(['company_id' => $other->id, 'role' => User::ROLE_OWNER]);
        $this->as($otherOwner->createToken('api')->plainTextToken)->getJson('/api/v1/activity')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_support_actions_are_flagged_and_removed_members_stay_readable(): void
    {
        $admin = User::factory()->create(['company_id' => null, 'role' => User::ROLE_OWNER]);
        $impersonation = $this->owner->createToken('impersonation:'.$admin->id)->plainTextToken;
        $product = Product::forceCreate(['company_id' => $this->company->id, 'name' => 'Luminária', 'slug' => 'luminaria', 'sale_price' => 80, 'active' => true, 'stock_quantity' => 1]);

        $this->as($impersonation)->deleteJson("/api/v1/products/{$product->id}")->assertNoContent();
        $this->as($this->ownerToken)->deleteJson("/api/v1/team/{$this->seller->id}")->assertOk();

        $items = collect($this->as($this->ownerToken)->getJson('/api/v1/activity')->assertOk()->json('data'));
        $deleted = $items->firstWhere('action', 'product.deleted');
        $this->assertTrue($deleted['via_support']);
        $this->assertSame('excluiu o produto "Luminária"', $deleted['text']);

        $removed = $items->firstWhere('action', 'team.removed');
        $this->assertSame('removeu "Ana Vendas" da equipe', $removed['text']);
        $this->assertFalse($removed['via_support']);

        // Registros antigos somem depois de 12 meses
        ActivityLog::query()->update(['created_at' => now()->subMonths(13)]);
        $this->artisan('schedule:test', ['--name' => 'activity:prune'])->assertSuccessful();
        $this->assertSame(0, ActivityLog::count());
    }
}
