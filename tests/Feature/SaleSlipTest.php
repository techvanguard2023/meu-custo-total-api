<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Cupom não fiscal do Caixa: dados para a bobina, configuração e quem pode ver. */
class SaleSlipTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Loja Cupom', 'slug' => 'loja-cupom', 'plan' => Company::PLAN_PRO, 'receipt_tax_id' => '12345678000190']);
        $this->company->setting()->create(['default_failure_rate' => 0, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $this->owner = User::factory()->create(['company_id' => $this->company->id]);
        $this->product = Product::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Vaso', 'slug' => 'vaso', 'sale_price' => 50, 'cost' => 10,
            'active' => true, 'made_to_order' => false, 'stock_quantity' => 10,
        ]);
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function sell(array $extra = []): int
    {
        return $this->as($this->owner)->postJson('/api/v1/quotes/quick-sale', $extra + [
            'payment_method' => 'dinheiro',
            'products' => [['product_id' => $this->product->id, 'quantity' => 2]],
        ])->assertCreated()->json('0.id');
    }

    public function test_slip_has_items_totals_and_store_data(): void
    {
        $id = $this->sell(['discount_amount' => 10]);

        $this->as($this->owner)->getJson('/api/v1/sale-slip?quotes[]='.$id)
            ->assertOk()
            ->assertJsonPath('number', (string) $id)
            ->assertJsonPath('store.name', 'Loja Cupom')
            ->assertJsonPath('store.tax_id', 'CNPJ 12.345.678/0001-90')
            ->assertJsonPath('lines.0.description', 'Vaso')
            ->assertJsonPath('lines.0.quantity', 2)
            ->assertJsonPath('subtotal', 100)
            ->assertJsonPath('discount', 10)
            ->assertJsonPath('total', 90)
            ->assertJsonPath('payment_methods', ['Dinheiro'])
            ->assertJsonPath('cash', true)
            ->assertJsonPath('slip_paper_width', 80)
            ->assertJsonMissingPath('lines.0.unit_cost');
    }

    public function test_settings_are_saved_and_validated(): void
    {
        $this->as($this->owner)->putJson('/api/v1/settings/receipt', [
            'slip_paper_width' => 58, 'slip_footer' => '  Volte sempre!  ', 'slip_show_qr' => true, 'slip_auto_print' => true,
        ])->assertOk()
            ->assertJsonPath('slip_paper_width', 58)
            ->assertJsonPath('slip_footer', 'Volte sempre!')
            ->assertJsonPath('slip_auto_print', true);

        $this->as($this->owner)->putJson('/api/v1/settings/receipt', ['slip_paper_width' => 70])->assertStatus(422);

        $id = $this->sell();
        $this->as($this->owner)->getJson('/api/v1/sale-slip?quotes[]='.$id)
            ->assertJsonPath('slip_paper_width', 58)
            ->assertJsonPath('slip_footer', 'Volte sempre!');
    }

    public function test_other_store_sale_and_production_role_are_refused(): void
    {
        $id = $this->sell();
        $other = Company::create(['name' => 'Outra', 'slug' => 'outra-cupom', 'plan' => Company::PLAN_PRO]);
        $stranger = User::factory()->create(['company_id' => $other->id]);
        $this->as($stranger)->getJson('/api/v1/sale-slip?quotes[]='.$id)->assertNotFound();

        $production = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_PRODUCTION]);
        $this->as($production)->getJson('/api/v1/sale-slip?quotes[]='.$id)->assertForbidden();

        $sales = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_SALES]);
        $this->as($sales)->getJson('/api/v1/sale-slip?quotes[]='.$id)->assertOk();
    }

    public function test_pdf_is_a_narrow_receipt_roll(): void
    {
        $id = $this->sell();

        $res = $this->as($this->owner)->get('/api/v1/sale-slip/pdf?quotes[]='.$id)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $body = $res->getContent();
        $this->assertStringStartsWith('%PDF', $body);
        // 80 mm de largura (226,77 pt) e altura do conteúdo, bem menor que a folha da primeira passada
        $this->assertMatchesRegularExpression('/MediaBox \[0\.0+ 0\.0+ 226\.77\d* (\d+\.\d+)\]/', $body);
        preg_match('/MediaBox \[0\.0+ 0\.0+ 226\.77\d* (\d+\.\d+)\]/', $body, $m);
        $this->assertLessThan(1000, (float) $m[1]);
    }

    public function test_whatsapp_send_falls_back_with_the_summary(): void
    {
        $id = $this->sell();
        $this->as($this->owner)->postJson('/api/v1/sale-slip/whatsapp', ['quotes' => [$id]])
            ->assertOk()
            ->assertJsonPath('sent', false)
            ->assertJsonPath('reason', 'no_phone')
            ->assertJsonPath('phone', null);

        $customer = \App\Models\Customer::create(['company_id' => $this->company->id, 'name' => 'Ana Souza', 'phone' => '21999990000']);
        \App\Models\Quote::whereKey($id)->update(['customer_id' => $customer->id]);
        $res = $this->as($this->owner)->postJson('/api/v1/sale-slip/whatsapp', ['quotes' => [$id]])
            ->assertOk()
            ->assertJsonPath('reason', 'not_connected')
            ->assertJsonPath('phone', '5521999990000');
        $this->assertStringContainsString('Olá, Ana!', $res->json('text'));
        $this->assertStringContainsString('2 x Vaso: R$ 100,00', $res->json('text'));
        $this->assertStringContainsString('Não é documento fiscal', $res->json('text'));

        $this->as($this->owner)->putJson('/api/v1/settings/receipt', ['slip_auto_send' => true])->assertOk()->assertJsonPath('slip_auto_send', true);
    }

    public function test_cancelled_sale_is_refused(): void
    {
        $id = $this->sell();
        \App\Models\Quote::whereKey($id)->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        $this->as($this->owner)->getJson('/api/v1/sale-slip?quotes[]='.$id)->assertStatus(422);
    }
}
