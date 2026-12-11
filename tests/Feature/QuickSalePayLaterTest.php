<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Caixa: o cliente leva agora e paga depois — a venda fica a receber na conta dele. */
class QuickSalePayLaterTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $token;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Loja', 'slug' => 'loja-fiado', 'plan' => Company::PLAN_PRO]);
        $this->company->setting()->create(['default_failure_rate' => 0, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $this->token = User::factory()->create(['company_id' => $this->company->id])->createToken('api')->plainTextToken;
        $this->product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Vaso', 'slug' => 'vaso', 'sale_price' => 50, 'cost' => 10,
            'active' => true, 'made_to_order' => false, 'stock_quantity' => 10,
        ]);
    }

    private function sell(array $extra)
    {
        return $this->withToken($this->token)->postJson('/api/v1/quotes/quick-sale', $extra + [
            'products' => [['product_id' => $this->product->id, 'quantity' => 2]],
        ]);
    }

    public function test_pay_later_sells_now_and_stays_due_on_the_customer_account(): void
    {
        $ana = Customer::create(['company_id' => $this->company->id, 'name' => 'Ana']);

        $sale = $this->sell(['pay_later' => true, 'customer_id' => $ana->id])->assertCreated()
            ->assertJsonPath('0.payment_status', 'unpaid')
            ->assertJsonPath('0.payment_method', null)
            ->assertJsonPath('0.production_status', 'delivered')
            ->json('0');

        $this->assertEquals(100, $sale['amount_due']);
        $this->assertEquals(8, $this->product->fresh()->stock_quantity);

        $stats = $this->withToken($this->token)->getJson("/api/v1/customers/{$ana->id}/profile")->assertOk()->json('stats');
        $this->assertEquals(100, $stats['total_due']);
        $this->assertEquals(0, $stats['total_paid']);
    }

    public function test_pay_later_needs_a_customer_of_the_store(): void
    {
        $other = Company::create(['name' => 'Outra', 'slug' => 'outra-fiado']);
        $stranger = Customer::create(['company_id' => $other->id, 'name' => 'Bia']);

        $this->sell(['pay_later' => true])->assertStatus(422);
        $this->sell(['pay_later' => true, 'customer_id' => $stranger->id])->assertStatus(422);
        $this->assertEquals(10, $this->product->fresh()->stock_quantity);
        $this->assertDatabaseCount('quotes', 0);
    }

    public function test_without_method_or_pay_later_is_still_refused_and_paid_sale_is_unchanged(): void
    {
        $ana = Customer::create(['company_id' => $this->company->id, 'name' => 'Ana']);

        $this->sell([])->assertStatus(422);
        $this->sell(['pay_later' => true, 'payment_method' => 'pix', 'customer_id' => $ana->id])->assertStatus(422);
        $this->sell(['payment_method' => 'pix'])->assertCreated()
            ->assertJsonPath('0.payment_status', 'paid')
            ->assertJsonPath('0.payment_method', 'pix');
    }
}
