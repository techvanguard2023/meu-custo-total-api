<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\OfferTextAi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Uso da IA por loja: só conta, não bloqueia. */
class AiUsageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.bot.service_token' => 'chave-do-bot', 'services.platform.require_2fa' => false, 'services.platform.admin_emails' => ['admin@plataforma.test']]);
        $this->travelTo('2027-03-10 12:00:00');
    }

    private function store(string $session): Company
    {
        $company = Company::create(['name' => $session, 'slug' => $session, 'plan' => Company::PLAN_PRO, 'whatsapp_session_name' => $session]);
        User::factory()->create(['company_id' => $company->id, 'role' => User::ROLE_OWNER]);

        return $company;
    }

    private function reply(string $session, string $phone): void
    {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer chave-do-bot', 'X-Bot-Session' => $session])
            ->getJson("/api/v1/whatsapp/offer-consent/{$phone}")->assertOk();
    }

    private function usage(string $month = '')
    {
        $admin = User::where('email', 'admin@plataforma.test')->first()
            ?? User::factory()->create(['company_id' => null, 'role' => User::ROLE_OWNER, 'email' => 'admin@plataforma.test']);
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withToken($admin->createToken('api')->plainTextToken)->getJson('/api/v1/admin/finance/ai-usage'.($month ? "?month={$month}" : ''));
    }

    public function test_counts_replies_and_conversations_per_store(): void
    {
        $jup = $this->store('jup');
        $alma = $this->store('alma');
        $this->reply('jup', '5521999990000');
        $this->reply('jup', '5521999990000');
        $this->reply('jup', '5521888880000');
        $this->reply('alma', '5521999990000');

        $this->usage()->assertOk()
            ->assertJsonPath('replies', 4)
            ->assertJsonPath('stores.0.id', $jup->id)
            ->assertJsonPath('stores.0.replies', 3)
            ->assertJsonPath('stores.0.conversations', 2)
            ->assertJsonPath('stores.1.id', $alma->id)
            ->assertJsonPath('stores.1.replies', 1);
    }

    public function test_store_looking_at_the_same_route_does_not_count(): void
    {
        $token = $this->store('jup')->users()->first()->createToken('api')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/whatsapp/offer-consent/5521999990000')->assertOk();

        $this->assertDatabaseCount('ai_usage_days', 0);
    }

    public function test_counts_generated_texts(): void
    {
        config(['services.n8n.offer_text_webhook' => 'https://n8n.test/texto']);
        Http::fake(['n8n.test/*' => Http::response(['text' => 'Caneca linda!'])]);
        $company = $this->store('jup');
        $product = Product::create(['company_id' => $company->id, 'name' => 'Caneca', 'sale_price' => 30]);

        app(OfferTextAi::class)->generate($company, $product);

        $this->assertDatabaseHas('ai_usage_days', ['company_id' => $company->id, 'texts' => 1, 'bot_replies' => 0]);
    }

    public function test_openai_cost_is_shared_only_when_the_whole_month_was_measured(): void
    {
        Cache::put('usd_brl_rate', 5.0);
        $jup = $this->store('jup');
        $alma = $this->store('alma');
        DB::table('platform_cost_months')->insert([
            ['provider' => 'openai', 'month' => '2027-02', 'amount' => 20, 'currency' => 'USD', 'fetched_at' => now()],
            ['provider' => 'openai', 'month' => '2027-03', 'amount' => 20, 'currency' => 'USD', 'fetched_at' => now()],
        ]);
        DB::table('ai_usage_days')->insert([
            ['company_id' => $jup->id, 'date' => '2027-02-20', 'bot_replies' => 500],
            ['company_id' => $jup->id, 'date' => '2027-03-02', 'bot_replies' => 300],
            ['company_id' => $alma->id, 'date' => '2027-03-05', 'bot_replies' => 100],
        ]);

        // Fevereiro começou a ser medido no dia 20: o gasto do mês inteiro não vale para essas respostas
        $this->usage('2027-02')->assertOk()->assertJsonPath('complete', false)->assertJsonPath('stores.0.cost', null);
        // Março: R$ 100 em 400 respostas
        $this->usage('2027-03')->assertOk()->assertJsonPath('complete', true)->assertJsonPath('cost_per_reply', 0.25)
            ->assertJsonPath('stores.0.cost', 75)->assertJsonPath('stores.1.cost', 25);
    }

    public function test_only_platform_admin_sees_it(): void
    {
        $token = $this->store('jup')->users()->first()->createToken('api')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/admin/finance/ai-usage')->assertNotFound();
    }
}
