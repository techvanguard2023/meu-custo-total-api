<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductCollectionChannelTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::create(['name' => 'Loja Colecoes', 'slug' => 'loja-colecoes', 'plan' => Company::PLAN_PRO, 'catalog_enabled' => true, 'catalog_token' => 'token-colecoes']);
        $user = User::factory()->create(['company_id' => $company->id]);
        $this->token = $user->createToken('api')->plainTextToken;
    }

    private function collection(string $name, ?string $channel = null): array
    {
        return $this->withToken($this->token)->postJson('/api/v1/product-collections', array_filter([
            'name' => $name, 'active' => true, 'channel' => $channel,
        ], fn ($v) => $v !== null))->assertCreated()->json();
    }

    public function test_new_collection_shows_everywhere_by_default_and_channel_can_change(): void
    {
        $natal = $this->collection('Natal');
        $this->assertSame('all', $natal['channel']);

        $this->withToken($this->token)->putJson("/api/v1/product-collections/{$natal['id']}", ['name' => 'Natal', 'channel' => 'cashier'])
            ->assertOk()->assertJsonPath('channel', 'cashier');
        // Ligar/desligar sem mandar o canal não mexe nele
        $this->withToken($this->token)->putJson("/api/v1/product-collections/{$natal['id']}", ['name' => 'Natal', 'active' => false])
            ->assertOk()->assertJsonPath('channel', 'cashier');

        $this->withToken($this->token)->postJson('/api/v1/product-collections', ['name' => 'X', 'channel' => 'loja'])
            ->assertStatus(422)->assertJsonValidationErrors('channel');
    }

    public function test_catalog_lists_only_collections_meant_for_it(): void
    {
        $ids = [
            $this->collection('Ambos')['id'],
            $this->collection('So catalogo', 'catalog')['id'],
            $this->collection('So caixa', 'cashier')['id'],
        ];

        $this->withToken($this->token)->postJson('/api/v1/products', [
            'name' => 'Caneca', 'cost' => 10, 'sale_price' => 30, 'stock_quantity' => 5, 'collection_ids' => $ids,
        ])->assertCreated();

        // O Caixa lê a lista completa (com o canal) e filtra lá
        $all = collect($this->withToken($this->token)->getJson('/api/v1/product-collections')->assertOk()->json())->pluck('channel', 'name');
        $this->assertSame(['Ambos' => 'all', 'So caixa' => 'cashier', 'So catalogo' => 'catalog'], $all->all());

        $public = collect($this->getJson('/api/v1/public/catalog/loja-colecoes')->assertOk()->json('collections'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['Ambos', 'So catalogo'], $public);
    }
}
