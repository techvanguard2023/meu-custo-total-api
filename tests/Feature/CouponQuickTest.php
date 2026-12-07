<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Atalhos de cupom no Caixa: só os que valem hoje, mais usados primeiro, e a equipe de vendas também vê. */
class CouponQuickTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Loja', 'slug' => 'loja-cupom-rapido', 'plan' => Company::PLAN_PRO]);
        $this->company->setting()->create(['default_failure_rate' => 0, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $this->owner = User::factory()->create(['company_id' => $this->company->id]);
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function coupon(string $code, array $extra = []): Coupon
    {
        return Coupon::create($extra + ['company_id' => $this->company->id, 'code' => $code, 'type' => 'percent', 'value' => 10, 'active' => true]);
    }

    public function test_lists_only_coupons_valid_today_most_used_first(): void
    {
        $this->coupon('VALE10');
        $this->coupon('FIXO5', ['type' => 'fixed', 'value' => 5, 'min_order' => 30]);
        $this->coupon('DESLIGADO', ['active' => false]);
        $this->coupon('VENCIDO', ['ends_on' => now()->subDays(2)->toDateString()]);
        $this->coupon('FUTURO', ['starts_on' => now()->addDays(3)->toDateString()]);
        $this->coupon('ESGOTADO', ['usage_limit' => 1]);
        $customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Ana']);
        $this->coupon('PESSOAL', ['customer_id' => $customer->id]);

        // FIXO5 e ESGOTADO usados uma vez: FIXO5 sobe para o topo; ESGOTADO chega ao limite e some
        $product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Vaso', 'slug' => 'vaso', 'sale_price' => 50, 'cost' => 10,
            'active' => true, 'made_to_order' => false, 'stock_quantity' => 10,
        ]);
        foreach (['FIXO5', 'ESGOTADO'] as $code) {
            $this->as($this->owner)->postJson('/api/v1/quotes/quick-sale', [
                'payment_method' => 'pix', 'coupon_code' => $code,
                'products' => [['product_id' => $product->id, 'quantity' => 1]],
            ])->assertCreated();
        }

        $this->as($this->owner)->getJson('/api/v1/coupons/quick')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.code', 'FIXO5')
            ->assertJsonPath('0.label', 'R$ 5,00')
            ->assertJsonPath('0.min_order', 30)
            ->assertJsonPath('1.code', 'VALE10')
            ->assertJsonPath('1.label', '10%');
    }

    public function test_sales_role_sees_it_and_free_plan_gets_nothing(): void
    {
        $this->coupon('VALE10');
        $sales = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_SALES]);
        $this->as($sales)->getJson('/api/v1/coupons/quick')->assertOk()->assertJsonPath('0.code', 'VALE10');
        // O cadastro completo continua só do dono
        $this->as($sales)->getJson('/api/v1/coupons')->assertForbidden();

        $this->company->update(['plan' => Company::PLAN_FREE]);
        $this->as($this->owner)->getJson('/api/v1/coupons/quick')->assertOk()->assertJsonCount(0);
    }
}
