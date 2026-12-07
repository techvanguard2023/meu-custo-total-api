<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\OfferConsentEvent;
use App\Models\OfferSeries;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Aceite dos grupos de ofertas: cadastro (pede o SIM), Caixa (presencial), bot e troca de telefone. */
class OfferConsentTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private string $token;

    private string $botToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Loja Ofertas', 'slug' => 'loja-ofertas', 'plan' => Company::PLAN_PRO]);
        $this->company->setting()->create(['default_failure_rate' => 0, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $this->owner = User::factory()->create(['company_id' => $this->company->id]);
        $this->token = $this->owner->createToken('api')->plainTextToken;
        $this->botToken = $this->owner->createToken('n8n')->plainTextToken;
    }

    private function series(): OfferSeries
    {
        return OfferSeries::forceCreate([
            'company_id' => $this->company->id, 'platform' => OfferSeries::PLATFORM_WHATSAPP, 'kind' => OfferSeries::KIND_GROUP,
            'purpose' => OfferSeries::PURPOSE_STORE, 'name' => 'Ofertas', 'slug' => 'ofertas-loja', 'capacity' => 1000, 'active' => true,
        ]);
    }

    private function api(?string $token = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token ?? $this->token);
    }

    private function customer(array $extra = []): Customer
    {
        return Customer::create($extra + ['company_id' => $this->company->id, 'name' => 'Ana Souza', 'phone' => '21999990000']);
    }

    public function test_without_an_offer_group_nothing_is_asked(): void
    {
        $this->api()->getJson('/api/v1/offer-consent')->assertOk()->assertJsonPath('available', false);
        $customer = $this->customer();
        $this->api()->postJson("/api/v1/customers/{$customer->id}/offer-consent", ['action' => 'cashier'])->assertStatus(422);
        $this->api($this->botToken)->getJson('/api/v1/whatsapp/offer-consent/5521999990000')
            ->assertOk()->assertJsonPath('available', false)->assertJsonPath('should_ask', false);
    }

    public function test_cashier_records_in_person_consent_and_returns_the_invite(): void
    {
        $this->series();
        $customer = $this->customer();

        $res = $this->api()->postJson("/api/v1/customers/{$customer->id}/offer-consent", ['action' => 'cashier'])->assertOk();

        $res->assertJsonPath('customer.offer_consent_status', 'accepted')
            ->assertJsonPath('customer.offer_consent_source', 'cashier')
            ->assertJsonPath('invite.sent', false) // WhatsApp da loja não conectado no teste
            ->assertJsonPath('invite.phone', '5521999990000');
        $this->assertStringContainsString('/ofertas/ofertas-loja', $res->json('invite.text'));
        $this->assertDatabaseHas('offer_consent_events', ['customer_id' => $customer->id, 'status' => 'accepted', 'source' => 'cashier', 'user_id' => $this->owner->id]);
    }

    public function test_request_needs_the_store_whatsapp_and_only_then_stays_pending(): void
    {
        $this->series();
        $customer = $this->customer();

        $this->api()->postJson("/api/v1/customers/{$customer->id}/offer-consent", ['action' => 'request'])
            ->assertOk()
            ->assertJsonPath('request.sent', false)
            ->assertJsonPath('request.reason', 'not_connected')
            ->assertJsonPath('customer.offer_consent_status', null);
    }

    public function test_customer_without_phone_cannot_be_invited(): void
    {
        $this->series();
        $customer = $this->customer(['phone' => null]);
        $this->api()->postJson("/api/v1/customers/{$customer->id}/offer-consent", ['action' => 'cashier'])->assertStatus(422);
    }

    public function test_bot_asks_once_records_the_answer_as_proof_and_sends_the_link(): void
    {
        $this->series();
        $customer = $this->customer();

        $this->api($this->botToken)->getJson('/api/v1/whatsapp/offer-consent/5521999990000')
            ->assertOk()->assertJsonPath('should_ask', true)->assertJsonPath('status', null);

        $this->api($this->botToken)->postJson('/api/v1/whatsapp/offer-consent', [
            'phone' => '5521999990000', 'answer' => 'accepted', 'message' => 'SIM',
        ])->assertOk()->assertJsonPath('status', 'accepted');

        $this->assertSame('accepted', $customer->fresh()->offer_consent_status);
        $this->assertDatabaseHas('offer_consent_events', ['customer_id' => $customer->id, 'source' => 'bot', 'evidence' => 'SIM', 'user_id' => null]);

        $this->api($this->botToken)->getJson('/api/v1/whatsapp/offer-consent/21999990000')
            ->assertOk()->assertJsonPath('should_ask', false)->assertJsonPath('status', 'accepted');
    }

    public function test_sim_after_the_store_request_counts_as_whatsapp_reply(): void
    {
        $this->series();
        $customer = $this->customer();
        $customer->forceFill(['offer_consent_status' => 'pending', 'offer_consent_source' => 'request', 'offer_consent_at' => now()])->save();

        $this->api($this->botToken)->postJson('/api/v1/whatsapp/offer-consent', [
            'phone' => '5521999990000', 'answer' => 'accepted', 'message' => 'sim quero',
        ])->assertOk();

        $this->assertSame('whatsapp_reply', $customer->fresh()->offer_consent_source);
    }

    public function test_refusal_is_not_asked_again_for_a_while(): void
    {
        $this->series();
        $customer = $this->customer();
        $this->api($this->botToken)->postJson('/api/v1/whatsapp/offer-consent', ['phone' => '21999990000', 'answer' => 'refused', 'message' => 'não, obrigado'])->assertOk();
        $this->api($this->botToken)->getJson('/api/v1/whatsapp/offer-consent/21999990000')->assertJsonPath('should_ask', false);

        $customer->forceFill(['offer_consent_at' => now()->subDays(181)])->save();
        $this->api($this->botToken)->getJson('/api/v1/whatsapp/offer-consent/21999990000')->assertJsonPath('should_ask', true);
    }

    public function test_bot_creates_the_customer_when_the_number_is_new(): void
    {
        $this->series();
        $this->api($this->botToken)->postJson('/api/v1/whatsapp/offer-consent', [
            'phone' => '5511988887777', 'name' => 'Bruno', 'answer' => 'accepted', 'message' => 'SIM',
        ])->assertOk();

        $this->assertDatabaseHas('customers', ['company_id' => $this->company->id, 'name' => 'Bruno', 'offer_consent_status' => 'accepted']);
    }

    public function test_revoke_and_phone_change_reset_the_consent(): void
    {
        $this->series();
        $customer = $this->customer();
        $this->api()->postJson("/api/v1/customers/{$customer->id}/offer-consent", ['action' => 'cashier'])->assertOk();

        $this->api()->putJson("/api/v1/customers/{$customer->id}", ['name' => 'Ana Souza', 'phone' => '(21) 98888-1111'])->assertOk();
        $this->assertNull($customer->fresh()->offer_consent_status);
        $this->assertSame(1, OfferConsentEvent::where('customer_id', $customer->id)->where('source', 'phone_changed')->count());

        $this->api()->postJson("/api/v1/customers/{$customer->id}/offer-consent", ['action' => 'cashier'])->assertOk();
        $this->api()->postJson("/api/v1/customers/{$customer->id}/offer-consent", ['action' => 'revoke'])
            ->assertOk()->assertJsonPath('customer.offer_consent_status', 'left');
    }

    public function test_proof_survives_customer_deletion_and_leaves_with_the_store(): void
    {
        $this->series();
        $customer = $this->customer();
        $this->api()->postJson("/api/v1/customers/{$customer->id}/offer-consent", ['action' => 'cashier'])->assertOk();

        $customer->delete();
        $this->assertSame(1, OfferConsentEvent::where('company_id', $this->company->id)->count());

        $this->company->delete();
        $this->assertSame(0, OfferConsentEvent::count());
    }

    public function test_other_store_customer_is_refused(): void
    {
        $this->series();
        $other = Company::create(['name' => 'Outra', 'slug' => 'outra-ofertas', 'plan' => Company::PLAN_PRO]);
        $stranger = Customer::create(['company_id' => $other->id, 'name' => 'X', 'phone' => '21911112222']);
        $this->api()->postJson("/api/v1/customers/{$stranger->id}/offer-consent", ['action' => 'cashier'])->assertForbidden();
    }
}
