<?php

namespace Tests\Feature;

use App\Models\CashEntry;
use App\Models\Company;
use App\Models\Quote;
use App\Models\QuotePayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Financeiro: fluxo de caixa do mês, contas a pagar/receber, parcelas, resultado do mês e importação dos fixos. */
class CashFlowTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        // 15/11/2026 meio-dia em São Paulo
        Carbon::setTestNow(Carbon::parse('2026-11-15 15:00:00', 'UTC'));
        $this->company = Company::create(['name' => 'Loja', 'slug' => 'loja-caixa', 'plan' => Company::PLAN_PRO, 'timezone' => 'America/Sao_Paulo']);
        $this->company->setting()->create(['default_failure_rate' => 10, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $owner = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_OWNER]);
        $this->token = $owner->createToken('api')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token);
    }

    private function entry(array $data)
    {
        return $this->api()->postJson('/api/v1/cash-flow/entries', $data + ['type' => 'expense'])->assertCreated();
    }

    public function test_month_cash_flow_balance_receivables_and_result(): void
    {
        $this->api()->putJson('/api/v1/cash-flow/opening', ['balance' => 1000, 'date' => '2026-11-01'])->assertOk();

        // Venda de R$ 300 aprovada em 10/11, R$ 100 de sinal, entrega em 20/11 (falta receber R$ 200)
        $sale = Quote::forceCreate([
            'company_id' => $this->company->id, 'name' => 'Kit festa', 'status' => Quote::STATUS_APPROVED,
            'production_status' => Quote::PRODUCTION_PENDING, 'quantity' => 1, 'final_price' => 300, 'amount_paid' => 100,
            'tax_amount' => 30, 'fixed_costs_amount' => 20, 'profit_amount' => 150, 'delivery_date' => '2026-11-20',
            'print_time_minutes' => 0, 'material_weight_g' => 0,
            'approved_at' => Carbon::parse('2026-11-10 13:00:00', 'UTC'),
        ]);
        QuotePayment::where('quote_id', $sale->id)->update(['paid_at' => Carbon::parse('2026-11-10 13:00:00', 'UTC')]);

        $this->entry(['category' => 'rent', 'description' => 'Aluguel', 'amount' => 500, 'due_date' => '2026-11-05', 'paid' => true, 'paid_on' => '2026-11-05', 'payment_method' => 'pix']);
        $energy = $this->entry(['category' => 'utilities', 'description' => 'Energia', 'amount' => 200, 'due_date' => '2026-11-25'])->json('entry.id');
        // Filamento em 3x de R$ 100 (a primeira paga): compra de insumo fica fora do resultado
        $this->entry(['category' => 'materials', 'description' => 'Filamento PLA', 'amount' => 300, 'due_date' => '2026-11-10', 'repeat' => 'installments', 'times' => 3, 'paid' => true])
            ->assertJsonPath('created', 3);
        // Conta de outubro esquecida
        $this->entry(['category' => 'other', 'description' => 'Correio', 'amount' => 50, 'due_date' => '2026-10-20']);

        $res = $this->api()->getJson('/api/v1/cash-flow?month=2026-11')->assertOk();
        $res->assertJsonPath('summary.income', 100)
            ->assertJsonPath('summary.expense', 600)
            ->assertJsonPath('summary.opening_balance', 1000)
            ->assertJsonPath('summary.closing_balance', 500)
            ->assertJsonPath('summary.balance_now', 500)
            ->assertJsonPath('summary.pending_income', 200)
            ->assertJsonPath('summary.pending_expense', 200)
            // 500 de hoje + 200 da venda − 200 de energia − 50 atrasado de outubro
            ->assertJsonPath('summary.projected_balance', 450)
            ->assertJsonPath('overdue.expense_count', 1)
            ->assertJsonPath('overdue.expense_total', 50)
            ->assertJsonPath('result.revenue', 300)
            ->assertJsonPath('result.cost_of_sales', 100)
            ->assertJsonPath('result.gross_profit', 170)
            ->assertJsonPath('result.expenses', 700)
            ->assertJsonPath('result.net_profit', -530)
            ->assertJsonPath('result.fixed_reserved', 20)
            ->assertJsonPath('result.outside_items.0.category', 'materials')
            ->assertJsonPath('result.outside_items.0.total', 100);
        $this->assertCount(1, $res->json('sale_payments'));
        $this->assertCount(3, $res->json('entries')); // aluguel, energia e a 1ª parcela
        $series = collect($res->json('series'))->keyBy('date');
        $this->assertSame(500, $series['2026-11-05']['balance']);
        $this->assertNull($series['2026-11-20']['balance']);
        $this->assertSame(450, $series['2026-11-30']['projected']);

        // Pagar a energia com valor diferente do previsto
        $this->api()->postJson("/api/v1/cash-flow/entries/{$energy}/pay", ['paid_on' => '2026-11-15', 'amount' => 210])->assertOk()
            ->assertJsonPath('entry.status', 'paid')->assertJsonPath('entry.amount', 210);
        $this->api()->getJson('/api/v1/cash-flow?month=2026-11')->assertJsonPath('summary.balance_now', 290);

        // Parcelas: dezembro e janeiro ainda em aberto; apagar "esta e as próximas" a partir de dezembro
        $dec = CashEntry::where('description', 'Filamento PLA')->where('due_date', '2026-12-10')->firstOrFail();
        $this->assertSame(2, $dec->installment);
        $this->assertSame(3, $dec->installments);
        $this->api()->deleteJson("/api/v1/cash-flow/entries/{$dec->id}?scope=next")->assertOk()->assertJsonPath('deleted', 2);
        $this->assertSame(1, CashEntry::where('description', 'Filamento PLA')->count());

        // A receber das vendas
        $this->api()->getJson('/api/v1/cash-flow/receivables')->assertOk()
            ->assertJsonPath('total', 200)->assertJsonPath('items.0.quote_id', $sale->id)->assertJsonPath('items.0.overdue', false);

        // O saldo inicial não vaza no GET de configurações (a equipe também lê)
        $this->assertArrayNotHasKey('cash_opening_balance', $this->api()->getJson('/api/v1/settings')->json());
    }

    public function test_recurring_edit_import_fixed_and_access(): void
    {
        // Mensal por 12 meses; editar "esta e as próximas" muda o valor das que estão em aberto
        $id = $this->entry(['category' => 'software', 'description' => 'Fatiador', 'amount' => 40, 'due_date' => '2026-11-03', 'repeat' => 'monthly', 'times' => 12])
            ->assertJsonPath('created', 12)->assertJsonPath('entry.installments', null)->json('entry.id');
        $this->api()->putJson("/api/v1/cash-flow/entries/{$id}", ['category' => 'software', 'description' => 'Fatiador Pro', 'amount' => 55, 'due_date' => '2026-11-03', 'scope' => 'next'])->assertOk();
        $this->assertSame(12, CashEntry::where('description', 'Fatiador Pro')->where('amount', 55)->count());
        $this->api()->postJson('/api/v1/cash-flow/entries', ['type' => 'expense', 'category' => 'service', 'description' => 'x', 'amount' => 1, 'due_date' => '2026-11-03'])
            ->assertStatus(422); // "service" é categoria de receita

        // Importar despesas fixas, folha e imposto fixo de Configurações
        $this->company->setting->update([
            'fixed_expenses' => [['name' => 'Aluguel da sala', 'amount' => 800], ['name' => 'Internet', 'amount' => 100]],
            'employees' => [['name' => 'Ana', 'salary' => 1000, 'charges_percent' => 10, 'hours_per_month' => 100]],
            'tax_fixed_monthly' => 70,
        ]);
        $this->api()->postJson('/api/v1/cash-flow/import-fixed', ['due_day' => 10, 'months' => 3, 'start_month' => '2026-11'])->assertOk()
            ->assertJsonPath('created', 12);
        $this->assertSame('rent', CashEntry::where('description', 'Aluguel da sala')->value('category'));
        $this->assertSame('utilities', CashEntry::where('description', 'Internet')->value('category'));
        $this->assertEquals(1100, CashEntry::where('description', 'Salário — Ana')->value('amount'));
        $this->assertSame('taxes', CashEntry::where('description', 'Imposto fixo mensal')->value('category'));
        // De novo: já existe no mês, não duplica
        $this->api()->postJson('/api/v1/cash-flow/import-fixed', ['due_day' => 10, 'months' => 3, 'start_month' => '2026-11'])->assertOk()
            ->assertJsonPath('created', 0);

        // Equipe (vendas) não abre o Financeiro; conta de outra loja não aparece
        $sales = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_SALES])->createToken('api')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->assertContains($this->withToken($sales)->getJson('/api/v1/cash-flow')->status(), [403, 404]);

        $other = Company::create(['name' => 'Outra', 'slug' => 'outra-caixa', 'plan' => Company::PLAN_PRO]);
        $otherToken = User::factory()->create(['company_id' => $other->id, 'role' => User::ROLE_OWNER])->createToken('api')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->deleteJson("/api/v1/cash-flow/entries/{$id}")->assertNotFound();

        // Plano gratuito: bloqueado
        $other->update(['plan' => 'free']);
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->getJson('/api/v1/cash-flow')->assertForbidden();
    }
}
