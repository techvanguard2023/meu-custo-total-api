<?php

namespace Tests\Feature;

use App\Models\CashbackEntry;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Caixa: venda feita sem cliente ganha o cliente depois (cadastrar e associar), para mandar o recibo. */
class QuickSaleAssignCustomerTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $token;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Loja', 'slug' => 'loja-caixa-cliente', 'plan' => Company::PLAN_PRO]);
        $this->company->setting()->create(['default_failure_rate' => 0, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $this->token = User::factory()->create(['company_id' => $this->company->id])->createToken('api')->plainTextToken;
        $this->product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Vaso', 'slug' => 'vaso', 'sale_price' => 50, 'cost' => 10,
            'active' => true, 'made_to_order' => false, 'stock_quantity' => 10,
        ]);
    }

    private function api()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token);
    }

    private function sell(array $extra = []): int
    {
        return $this->api()->postJson('/api/v1/quotes/quick-sale', $extra + [
            'payment_method' => 'pix',
            'products' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ])->assertCreated()->json('0.id');
    }

    public function test_sale_without_customer_gets_the_customer_afterwards(): void
    {
        $id = $this->sell();
        $customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Ana', 'phone' => '21999990000']);

        $this->api()->patchJson("/api/v1/quotes/{$id}/customer", ['customer_id' => $customer->id])
            ->assertOk()
            ->assertJsonPath('customer.name', 'Ana');

        $this->assertDatabaseHas('quotes', ['id' => $id, 'customer_id' => $customer->id]);
        $this->assertDatabaseHas('activity_logs', ['company_id' => $this->company->id, 'action' => 'quote.customer']);
    }

    public function test_sale_that_already_has_a_customer_is_not_changed(): void
    {
        $ana = Customer::create(['company_id' => $this->company->id, 'name' => 'Ana']);
        $bia = Customer::create(['company_id' => $this->company->id, 'name' => 'Bia']);
        $id = $this->sell(['customer_id' => $ana->id]);

        $this->api()->patchJson("/api/v1/quotes/{$id}/customer", ['customer_id' => $bia->id])->assertStatus(422);
        $this->assertDatabaseHas('quotes', ['id' => $id, 'customer_id' => $ana->id]);
    }

    public function test_customer_from_another_store_is_refused(): void
    {
        $id = $this->sell();
        $other = Company::create(['name' => 'Outra', 'slug' => 'outra-loja-caixa', 'plan' => Company::PLAN_PRO]);
        $stranger = Customer::create(['company_id' => $other->id, 'name' => 'Estranho']);

        $this->api()->patchJson("/api/v1/quotes/{$id}/customer", ['customer_id' => $stranger->id])->assertNotFound();
        $this->assertDatabaseHas('quotes', ['id' => $id, 'customer_id' => null]);
    }

    public function test_cashback_of_the_purchase_is_credited_when_the_customer_is_added(): void
    {
        $this->company->setting->forceFill(['cashback_enabled' => true, 'cashback_purchase_percent' => 10, 'cashback_validity_months' => 6])->save();
        $id = $this->sell();
        $customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Ana']);

        $this->api()->patchJson("/api/v1/quotes/{$id}/customer", ['customer_id' => $customer->id])->assertOk();

        $entry = CashbackEntry::where('quote_id', $id)->where('type', CashbackEntry::TYPE_PURCHASE)->first();
        $this->assertNotNull($entry);
        $this->assertSame($customer->id, $entry->customer_id);
        $this->assertEquals(5.0, (float) $entry->amount);
    }
}
