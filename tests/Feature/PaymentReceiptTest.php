<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Quote;
use App\Models\QuotePayment;
use App\Models\User;
use App\Services\PaymentReceipts;
use App\Services\WahaClient;
use App\Support\MoneyInWords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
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

    public function test_whatsapp_without_connection_returns_summary(): void
    {
        $quote = $this->sale(40);

        $res = $this->as($this->owner)->postJson("/api/v1/quotes/{$quote->id}/receipt/whatsapp")->assertOk()
            ->assertJsonPath('sent', false)->assertJsonPath('reason', 'not_connected')->assertJsonPath('phone', '5521988887777');

        $text = $res->json('text');
        $this->assertStringContainsString("recibo *nº {$quote->id}* da Doce Ateliê", $text);
        $this->assertStringContainsString('Recebemos *R$ 40,00*', $text);
        $this->assertStringContainsString('Saldo a pagar: R$ 50,00', $text);
        $this->assertStringNotContainsString('31,40', $text);
    }

    public function test_whatsapp_sends_pdf_of_one_payment(): void
    {
        Storage::fake('public');
        $this->company->update(['whatsapp_session_name' => 'loja-doce']);
        $quote = $this->sale(40);
        $quote->update(['amount_paid' => 90]);
        $second = QuotePayment::where('quote_id', $quote->id)->orderByDesc('id')->first();

        $this->mock(WahaClient::class, function (MockInterface $m) use ($quote) {
            $m->shouldReceive('isConfigured')->andReturnTrue();
            $m->shouldReceive('getSession')->with('loja-doce')->andReturn(['status' => 'WORKING']);
            $m->shouldReceive('chatIdFor')->with('loja-doce', '21988887777')->andReturn('5521988887777@c.us');
            $m->shouldReceive('sendFile')->once()->withArgs(fn ($session, $chat, $url, $filename, $caption) => $chat === '5521988887777@c.us'
                && str_contains($url, "receipts/pdf/{$quote->id}-") && $filename === "recibo-{$quote->id}-2.pdf"
                && str_contains($caption, "*nº {$quote->id}-2*") && str_contains($caption, '*R$ 50,00* recebidos'));
        });

        $this->as($this->owner)->postJson("/api/v1/quotes/{$quote->id}/receipt/whatsapp", ['payment' => $second->id])
            ->assertOk()->assertJsonPath('sent', true)->assertJsonPath('reason', null);
        $this->assertCount(1, Storage::disk('public')->files('receipts/pdf'));
    }

    public function test_whatsapp_refusals(): void
    {
        $unpaid = $this->sale();
        $this->as($this->owner)->postJson("/api/v1/quotes/{$unpaid->id}/receipt/whatsapp")->assertStatus(422);

        $paid = $this->sale(90);
        $production = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_PRODUCTION]);
        $this->as($production)->postJson("/api/v1/quotes/{$paid->id}/receipt/whatsapp")->assertForbidden();

        $paid->customer->update(['phone' => null]);
        $this->as($this->owner)->postJson("/api/v1/quotes/{$paid->id}/receipt/whatsapp")->assertOk()
            ->assertJsonPath('reason', 'no_phone')->assertJsonPath('phone', null);
    }

    public function test_customer_receipt_joins_several_sales(): void
    {
        $a = $this->sale(90);
        $b = $this->sale(30);
        $b->update(['customer_id' => $a->customer_id]);
        $receipts = app(PaymentReceipts::class);

        $data = $receipts->data(collect([$b->fresh(), $a->fresh()]));
        $this->assertTrue($data['multiple']);
        $this->assertSame("{$a->id}+{$b->id}", $data['number']);
        $this->assertSame("#{$a->id} e #{$b->id}", $data['orders_label']);
        $this->assertSame(120.0, $data['amount']);
        $this->assertSame('cento e vinte reais', $data['amount_words']);
        $this->assertSame(60.0, $data['remaining']);
        $this->assertSame([$a->id, $b->id], array_column($data['orders'], 'id'));

        $html = view('pdf.receipt', $data)->render();
        $this->assertStringContainsString("pedidos #{$a->id} e #{$b->id}", $html);
        $this->assertStringContainsString('Valor dos pedidos', $html);
        $this->assertStringNotContainsString('31,40', $html);

        $customer = $a->customer;
        $this->as($this->owner)->get("/api/v1/customers/{$customer->id}/receipt?quotes[]={$a->id}&quotes[]={$b->id}")
            ->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', "inline; filename=recibo-vendas-{$a->id}-{$b->id}.pdf");

        $res = $this->as($this->owner)->postJson("/api/v1/customers/{$customer->id}/receipt/whatsapp", ['quotes' => [$a->id, $b->id]])
            ->assertOk()->assertJsonPath('sent', false)->assertJsonPath('reason', 'not_connected')->assertJsonPath('phone', '5521988887777');
        $text = $res->json('text');
        $this->assertStringContainsString("recibo das vendas *#{$a->id} e #{$b->id}*", $text);
        $this->assertStringContainsString('Recebemos *R$ 120,00* no total', $text);
        $this->assertStringContainsString("• Pedido #{$b->id}: R$ 30,00 (falta R$ 60,00)", $text);
        $this->assertStringContainsString('Saldo a pagar: R$ 60,00', $text);
    }

    public function test_customer_receipt_refusals(): void
    {
        $a = $this->sale(90);
        $customer = $a->customer;
        $unpaid = $this->sale();
        $unpaid->update(['customer_id' => $customer->id]);
        $otherCustomer = $this->sale(50);

        $this->as($this->owner)->postJson("/api/v1/customers/{$customer->id}/receipt/whatsapp", ['quotes' => [$a->id, $unpaid->id]])
            ->assertStatus(422)->assertJsonPath('message', "Venda #{$unpaid->id}: esta venda ainda não tem pagamento recebido.");
        $this->as($this->owner)->postJson("/api/v1/customers/{$customer->id}/receipt/whatsapp", ['quotes' => [$a->id, $otherCustomer->id]])
            ->assertStatus(422)->assertJsonPath('message', 'Alguma venda selecionada não é deste cliente.');
        $this->as($this->owner)->postJson("/api/v1/customers/{$customer->id}/receipt/whatsapp", ['quotes' => []])
            ->assertStatus(422)->assertJsonValidationErrors('quotes');

        $production = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_PRODUCTION]);
        $this->as($production)->getJson("/api/v1/customers/{$customer->id}/receipt?quotes[]={$a->id}")->assertForbidden();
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
