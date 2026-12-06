<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Quote;
use App\Models\QuotePayment;
use App\Models\User;
use App\Services\PaymentReceipts;
use App\Support\MoneyInWords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Recibo de pagamento em PDF (venda inteira ou um pagamento) e os dados do emitente em Configurações. */
class PaymentReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create([
            'name' => 'Doce Ateliê', 'slug' => 'doce-atelie', 'plan' => Company::PLAN_PRO, 'phone' => '21 99999-0000',
            'catalog_address' => 'Rua das Flores, 10', 'timezone' => 'America/Sao_Paulo',
        ]);
        $this->owner = User::factory()->create(['company_id' => $this->company->id]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function sale(float $paid = 0, array $extra = []): Quote
    {
        $customer = Customer::create(['company_id' => $this->company->id, 'name' => 'Ana Lima', 'phone' => '21988887777', 'tax_id' => '12345678901']);
        $quote = Quote::forceCreate($extra + [
            'company_id' => $this->company->id, 'customer_id' => $customer->id, 'name' => 'Topo de bolo', 'status' => Quote::STATUS_APPROVED,
            'quantity' => 2, 'final_price' => 90, 'subtotal_cost' => 31.4, 'material_cost' => 12.5, 'profit_amount' => 58.6,
            'print_time_minutes' => 0, 'material_weight_g' => 0, 'payment_method' => Quote::PAYMENT_PIX,
        ]);
        if ($paid > 0) {
            $quote->update(['amount_paid' => $paid]);
        }

        return $quote->fresh();
    }

    public function test_amount_in_words(): void
    {
        $this->assertSame('um real', MoneyInWords::brl(1));
        $this->assertSame('noventa reais', MoneyInWords::brl(90));
        $this->assertSame('cem reais e cinquenta centavos', MoneyInWords::brl(100.5));
        $this->assertSame('cento e vinte e três reais e quarenta e cinco centavos', MoneyInWords::brl(123.45));
        $this->assertSame('mil reais', MoneyInWords::brl(1000));
        $this->assertSame('mil e vinte reais', MoneyInWords::brl(1020));
        $this->assertSame('mil e trezentos reais', MoneyInWords::brl(1300));
        $this->assertSame('mil, duzentos e trinta e quatro reais e cinquenta centavos', MoneyInWords::brl(1234.5));
        $this->assertSame('dois mil e quinhentos reais', MoneyInWords::brl(2500));
        $this->assertSame('um milhão de reais', MoneyInWords::brl(1_000_000));
        $this->assertSame('um centavo', MoneyInWords::brl(0.01));
    }

    public function test_owner_downloads_receipt_of_the_sale_and_of_one_payment(): void
    {
        $quote = $this->sale(40);
        $quote->update(['amount_paid' => 90]);
        $second = QuotePayment::where('quote_id', $quote->id)->orderByDesc('id')->first();

        $this->as($this->owner)->get("/api/v1/quotes/{$quote->id}/receipt")
            ->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', "inline; filename=recibo-{$quote->id}.pdf");

        $this->as($this->owner)->get("/api/v1/quotes/{$quote->id}/receipt?payment={$second->id}")
            ->assertOk()->assertHeader('content-disposition', "inline; filename=recibo-{$quote->id}-2.pdf");
    }

    public function test_receipt_data_without_costs(): void
    {
        $this->company->update(['receipt_tax_id' => '12345678000190', 'receipt_city' => 'Rio de Janeiro']);
        $quote = $this->sale(40);
        $first = QuotePayment::where('quote_id', $quote->id)->first();
        $receipts = app(PaymentReceipts::class);

        $one = $receipts->data($quote->fresh(), $first);
        $this->assertSame("{$quote->id}-1", $one['number']);
        $this->assertSame(40.0, $one['amount']);
        $this->assertSame('quarenta reais', $one['amount_words']);
        $this->assertSame(50.0, $one['remaining']);
        $this->assertSame('CPF 123.456.789-01', $one['payer']['tax_id']);
        $this->assertSame('CNPJ 12.345.678/0001-90', $one['issuer']['tax_id']);
        $this->assertSame('Rua das Flores, 10', $one['issuer']['address']);
        $this->assertStringStartsWith('Rio de Janeiro, ', $one['place_date']);
        $this->assertSame('Pix', $one['rows'][0]['method']);

        $html = view('pdf.receipt', $receipts->data($quote->fresh()))->render();
        $this->assertStringContainsString('Ana Lima', $html);
        $this->assertStringContainsString('quarenta reais', $html);
        $this->assertStringContainsString('Saldo a pagar', $html);
        // Nada de custo nem lucro
        $this->assertStringNotContainsString('31,40', $html);
        $this->assertStringNotContainsString('58,60', $html);
    }

    public function test_refusals(): void
    {
        $unpaid = $this->sale();
        $this->as($this->owner)->getJson("/api/v1/quotes/{$unpaid->id}/receipt")->assertStatus(422)
            ->assertJsonPath('message', 'Esta venda ainda não tem pagamento recebido.');

        $paid = $this->sale(90);
        $paid->update(['amount_paid' => 50]);
        $correction = QuotePayment::where('quote_id', $paid->id)->where('amount', '<', 0)->first();
        $this->as($this->owner)->getJson("/api/v1/quotes/{$paid->id}/receipt?payment={$correction->id}")->assertStatus(422);
        $this->as($this->owner)->getJson("/api/v1/quotes/{$unpaid->id}/receipt?payment={$correction->id}")->assertNotFound();

        $cancelled = $this->sale(90);
        $cancelled->forceFill(['status' => Quote::STATUS_CANCELLED, 'cancelled_at' => now()])->save();
        $this->as($this->owner)->getJson("/api/v1/quotes/{$cancelled->id}/receipt")->assertStatus(422);

        $production = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_PRODUCTION]);
        $this->as($production)->getJson("/api/v1/quotes/{$paid->id}/receipt")->assertForbidden();

        $other = Company::create(['name' => 'Outra Loja', 'slug' => 'outra-loja', 'plan' => Company::PLAN_PRO]);
        $stranger = User::factory()->create(['company_id' => $other->id]);
        $this->as($stranger)->getJson("/api/v1/quotes/{$paid->id}/receipt")->assertForbidden();
    }

    public function test_receipt_settings(): void
    {
        $this->as($this->owner)->putJson('/api/v1/settings/receipt', [
            'receipt_tax_id' => '12.345.678/0001-90', 'receipt_address' => '  Av. Brasil, 500 ', 'receipt_city' => 'Niterói',
        ])->assertOk()->assertJsonPath('receipt_tax_id', '12345678000190')->assertJsonPath('receipt_address', 'Av. Brasil, 500');

        $this->as($this->owner)->putJson('/api/v1/settings/receipt', ['receipt_tax_id' => '123'])
            ->assertStatus(422)->assertJsonValidationErrors('receipt_tax_id');

        $this->as($this->owner)->putJson('/api/v1/settings/receipt', ['receipt_tax_id' => ''])
            ->assertOk()->assertJsonPath('receipt_tax_id', null);

        $sales = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_SALES]);
        $this->as($sales)->putJson('/api/v1/settings/receipt', ['receipt_city' => 'X'])->assertForbidden();
    }
}
