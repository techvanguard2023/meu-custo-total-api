<?php

namespace Tests\Feature;

use App\Models\AffiliateOffer;
use App\Models\Company;
use App\Models\OfferPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Paginação (10 por página) dos achadinhos cadastrados e dos históricos de envio da loja e dos achadinhos. */
class OfferListsPaginationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Loja Achados', 'slug' => 'loja-achados', 'plan' => Company::PLAN_PRO]);
        $owner = User::factory()->create(['company_id' => $this->company->id]);
        $this->token = $owner->createToken('api')->plainTextToken;
    }

    private function offer(int $i, bool $active = true): AffiliateOffer
    {
        return AffiliateOffer::create([
            'company_id' => $this->company->id, 'marketplace' => array_key_first(AffiliateOffer::MARKETPLACES),
            'url' => "https://example.com/p/{$i}", 'title' => "Achadinho {$i}", 'active' => $active,
        ]);
    }

    public function test_affiliate_offers_are_paginated_with_active_first(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->offer($i, $i !== 12);
        }
        $other = Company::create(['name' => 'Outra', 'slug' => 'outra-loja', 'plan' => Company::PLAN_PRO]);
        AffiliateOffer::create(['company_id' => $other->id, 'marketplace' => array_key_first(AffiliateOffer::MARKETPLACES), 'url' => 'https://example.com/x', 'title' => 'Outra']);

        $first = $this->withToken($this->token)->getJson('/api/v1/affiliate-offers')->assertOk()
            ->assertJsonPath('pagination', ['page' => 1, 'per_page' => 10, 'total' => 12, 'last_page' => 2])
            ->assertJsonCount(10, 'offers');
        // Ligados primeiro, do mais novo pro mais velho
        $this->assertSame('Achadinho 11', $first->json('offers.0.title'));

        $this->withToken($this->token)->getJson('/api/v1/affiliate-offers?page=2')->assertOk()
            ->assertJsonCount(2, 'offers')
            ->assertJsonPath('offers.1.title', 'Achadinho 12')
            ->assertJsonPath('pagination.page', 2);
    }

    public function test_sent_history_is_paginated_per_tab(): void
    {
        for ($i = 1; $i <= 13; $i++) {
            OfferPost::create(['company_id' => $this->company->id, 'product_name' => "Achado {$i}", 'message' => 'x', 'origin' => 'affiliate', 'code' => "a{$i}"]);
        }
        for ($i = 1; $i <= 3; $i++) {
            OfferPost::create(['company_id' => $this->company->id, 'product_name' => "Produto {$i}", 'message' => 'x', 'origin' => 'manual', 'code' => "m{$i}"]);
        }

        $this->withToken($this->token)->getJson('/api/v1/offers/posts?type=affiliate')->assertOk()
            ->assertJsonCount(10, 'posts')
            ->assertJsonPath('posts.0.product_name', 'Achado 13')
            ->assertJsonPath('pagination', ['page' => 1, 'per_page' => 10, 'total' => 13, 'last_page' => 2]);
        $this->withToken($this->token)->getJson('/api/v1/offers/posts?type=affiliate&page=2')->assertOk()
            ->assertJsonCount(3, 'posts')->assertJsonPath('posts.2.product_name', 'Achado 1');

        $this->withToken($this->token)->getJson('/api/v1/offers/posts?type=store')->assertOk()
            ->assertJsonCount(3, 'posts')->assertJsonPath('pagination.total', 3);

        $this->withToken($this->token)->getJson('/api/v1/offers/posts?type=xyz')->assertStatus(422);
    }
}
