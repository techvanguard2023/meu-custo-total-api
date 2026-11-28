<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Quote;
use App\Models\SalesChannel;
use App\Models\SalesGoal;
use App\Models\User;
use App\Services\WhatsAppMessenger;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Metas de vendas: meta do mês (herdada pelos meses seguintes), andamento, previsão, acesso e aviso de meta batida. */
class SalesGoalTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $ownerToken;

    private string $salesToken;

    private array $notified = [];

    protected function setUp(): void
    {
        parent::setUp();
        // 10/11/2026 meio-dia em São Paulo (mês de 30 dias: 10 contam, 21 restam com hoje)
        Carbon::setTestNow(Carbon::parse('2026-11-10 15:00:00', 'UTC'));
        $this->company = Company::create(['name' => 'Loja Meta', 'slug' => 'loja-meta', 'plan' => Company::PLAN_PRO, 'timezone' => 'America/Sao_Paulo']);
        $this->company->setting()->create(['default_failure_rate' => 10, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $owner = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_OWNER]);
        $sales = User::factory()->create(['company_id' => $this->company->id, 'role' => User::ROLE_SALES]);
        $this->ownerToken = $owner->createToken('api')->plainTextToken;
        $this->salesToken = $sales->createToken('api')->plainTextToken;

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

    private function sale(float $price, float $profit, string $approvedAtUtc, array $extra = []): Quote
    {
        return Quote::forceCreate(array_merge([
            'company_id' => $this->company->id, 'name' => 'Venda', 'status' => Quote::STATUS_APPROVED,
            'production_status' => Quote::PRODUCTION_PENDING, 'quantity' => 1, 'final_price' => $price, 'profit_amount' => $profit,
            'print_time_minutes' => 0, 'material_weight_g' => 0, 'approved_at' => Carbon::parse($approvedAtUtc, 'UTC'),
        ], $extra));
    }

    public function test_goal_progress_projection_inheritance_and_access(): void
    {
        $channel = SalesChannel::create(['company_id' => $this->company->id, 'name' => 'Shopee', 'commission_percent' => 20, 'fixed_fee' => 0, 'active' => true]);
        $this->sale(1000, 300, '2026-11-02 15:00:00');
        $this->sale(500, 100, '2026-11-09 15:00:00', ['sales_channel_id' => $channel->id]);
        // 01/11 00:30 em São Paulo (31/10 em UTC... não: 01/11 03:30 UTC) conta em novembro
        $this->sale(500, 100, '2026-11-01 03:30:00');
        // 31/10 22:00 em São Paulo (01/11 01:00 UTC) é de outubro
        $this->sale(700, 200, '2026-11-01 01:00:00');
        // Cortesia conta como venda, mas não como dinheiro; cancelada não conta
        $this->sale(80, -20, '2026-11-05 15:00:00', ['is_courtesy' => true]);
        $this->sale(999, 300, '2026-11-05 15:00:00', ['status' => Quote::STATUS_CANCELLED]);

        // Sem meta: mostra o andamento e a previsão mesmo assim
        $this->as($this->ownerToken)->getJson('/api/v1/sales-goals')->assertOk()
            ->assertJsonPath('goal', null)
            ->assertJsonPath('revenue.value', 2000)
            ->assertJsonPath('revenue.status', 'none')
            ->assertJsonPath('revenue.projected', 6000);

        // Vendas não define meta; dono define em outubro e vale para novembro (herdada)
        $this->as($this->salesToken)->putJson('/api/v1/sales-goals/2026-10', ['revenue_goal' => 6000])->assertForbidden();
        $this->as($this->ownerToken)->putJson('/api/v1/sales-goals/2026-10', ['revenue_goal' => 6000, 'profit_goal' => 1500, 'orders_goal' => 10])->assertOk()
            ->assertJsonPath('revenue.value', 700)
            ->assertJsonPath('goal.inherited', false);

        $res = $this->as($this->ownerToken)->getJson('/api/v1/sales-goals?month=2026-11')->assertOk()
            ->assertJsonPath('goal.inherited', true)
            ->assertJsonPath('goal.inherited_from', 'Outubro de 2026')
            ->assertJsonPath('days_elapsed', 10)
            ->assertJsonPath('days_remaining', 21)
            ->assertJsonPath('revenue.target', 6000)
            ->assertJsonPath('revenue.percent', 33.3)
            ->assertJsonPath('revenue.expected', 2000)
            ->assertJsonPath('revenue.status', 'on_track')
            ->assertJsonPath('revenue.missing', 4000)
            ->assertJsonPath('revenue.per_day_needed', 190.48)
            ->assertJsonPath('profit.value', 500)
            ->assertJsonPath('profit.status', 'on_track')
            ->assertJsonPath('orders.value', 4)
            ->assertJsonPath('average_ticket', 666.67)
            ->assertJsonPath('previous.revenue', 0)->assertJsonPath('previous.label', 'Mês passado até o dia 10')
            ->assertJsonPath('best_day.revenue', 1000)
            ->assertJsonPath('channels.0.name', 'Venda direta')
            ->assertJsonPath('channels.1.name', 'Shopee')
            ->assertJsonPath('channels.1.percent', 25);
        $this->assertEquals(500, $res->json('series.0.cumulative'));
        $this->assertEquals(1500, $res->json('series.1.cumulative'));
        $this->assertEquals(2000, $res->json('series.9.cumulative'));
        $this->assertNull($res->json('series.10.cumulative'));
        $this->assertEquals(200, $res->json('series.0.target'));
        $this->assertEquals(700, $res->json('history.4.revenue'));
        $this->assertEquals(11.7, $res->json('history.4.percent'));

        // Vendas vê o andamento, sem o lucro
        $this->as($this->salesToken)->getJson('/api/v1/sales-goals?month=2026-11')->assertOk()
            ->assertJsonPath('revenue.value', 2000)
            ->assertJsonPath('profit', null)
            ->assertJsonPath('goal.profit_goal', null);

        // Meta própria de novembro; apagar volta à herdada
        $this->as($this->ownerToken)->putJson('/api/v1/sales-goals/2026-11', ['revenue_goal' => 1800])->assertOk()
            ->assertJsonPath('revenue.status', 'reached')
            ->assertJsonPath('revenue.per_day_needed', null)
            ->assertJsonPath('goal.profit_goal', null);
        $this->as($this->ownerToken)->deleteJson('/api/v1/sales-goals/2026-11')->assertOk()
            ->assertJsonPath('goal.revenue_goal', 6000);
        $this->as($this->ownerToken)->putJson('/api/v1/sales-goals/2026-13', ['revenue_goal' => 10])->assertNotFound();
        $this->as($this->ownerToken)->putJson('/api/v1/sales-goals/2026-11', ['revenue_goal' => 0])->assertStatus(422);

        // Mês passado: previsão = o que vendeu
        $this->as($this->ownerToken)->getJson('/api/v1/sales-goals?month=2026-10')->assertOk()
            ->assertJsonPath('is_past', true)->assertJsonPath('revenue.projected', 700)->assertJsonPath('revenue.status', 'behind');

        // Plano grátis: 403
        $this->company->update(['plan' => Company::PLAN_FREE]);
        $this->as($this->ownerToken)->getJson('/api/v1/sales-goals')->assertForbidden();
    }

    public function test_store_is_notified_once_when_the_goal_is_reached(): void
    {
        $this->company->forceFill(['whatsapp_session_name' => 'loja-meta'])->save();
        SalesGoal::create(['company_id' => $this->company->id, 'month' => '2026-10', 'revenue_goal' => 1000]);
        $this->sale(600, 100, '2026-11-03 15:00:00');

        $this->artisan('goals:notify')->assertSuccessful();
        $this->assertCount(0, $this->notified);
        // Ainda não bateu: não cria cópia da meta herdada
        $this->assertSame(1, SalesGoal::count());

        $this->sale(500, 100, '2026-11-08 15:00:00');
        $this->artisan('goals:notify')->assertSuccessful();
        $this->assertCount(1, $this->notified);
        $this->assertStringContainsString('R$ 1.100,00 em Novembro de 2026', $this->notified[0]);
        $this->assertNotNull(SalesGoal::where('month', '2026-11')->value('reached_notified_at'));

        $this->artisan('goals:notify')->assertSuccessful();
        $this->assertCount(1, $this->notified);

        // Subiu a meta: avisa de novo quando bater a nova
        $this->as($this->ownerToken)->putJson('/api/v1/sales-goals/2026-11', ['revenue_goal' => 1500])->assertOk();
        $this->assertNull(SalesGoal::where('month', '2026-11')->value('reached_notified_at'));
        $this->sale(500, 100, '2026-11-09 15:00:00');
        $this->artisan('goals:notify')->assertSuccessful();
        $this->assertCount(2, $this->notified);
    }
}
