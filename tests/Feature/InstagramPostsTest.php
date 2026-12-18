<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Instagram (fase 1): conectar a conta, criar posts (na hora ou agendados) e o social:publish publicar. */
class InstagramPostsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Sleep::fake();
        config([
            'services.instagram.client_id' => 'ig-app',
            'services.instagram.client_secret' => 'ig-secret',
            'services.instagram.config_id' => null,
            'services.instagram.graph_version' => 'v23.0',
            'services.frontend_url' => 'https://app.test',
        ]);
        $this->company = Company::create(['name' => 'Loja', 'slug' => 'loja-ig', 'plan' => Company::PLAN_PRO]);
        $this->owner = User::factory()->create(['company_id' => $this->company->id]);
        PlatformSetting::put(PlatformSetting::INSTAGRAM_VISIBLE, true);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function connectedAccount(array $overrides = []): SocialAccount
    {
        return SocialAccount::create(array_merge([
            'company_id' => $this->company->id,
            'network' => SocialAccount::INSTAGRAM,
            'external_id' => '1789',
            'username' => 'lojateste',
            'access_token' => 'long-token',
            'token_expires_at' => now()->addDays(50),
            'connected_at' => now(),
        ], $overrides));
    }

    public function test_hidden_network_is_not_reachable_for_shops(): void
    {
        PlatformSetting::put(PlatformSetting::INSTAGRAM_VISIBLE, false);

        $this->as($this->owner)->getJson('/api/v1/social')->assertOk()->assertJsonPath('instagram.visible', false);
        $this->as($this->owner)->postJson('/api/v1/social/instagram/connect')->assertNotFound();
        $this->as($this->owner)->getJson('/api/v1/social/posts')->assertNotFound();
    }

    public function test_free_plan_is_refused(): void
    {
        $this->company->update(['plan' => Company::PLAN_FREE]);
        $this->as($this->owner)->getJson('/api/v1/social')->assertForbidden();
    }

    public function test_connect_and_callback_save_the_account(): void
    {
        $url = $this->as($this->owner)->postJson('/api/v1/social/instagram/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://www.instagram.com/oauth/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('instagram_business_basic,instagram_business_content_publish,instagram_business_manage_insights', $query['scope']);

        Http::fake([
            'api.instagram.com/oauth/access_token' => Http::response(['access_token' => 'short', 'user_id' => 1789]),
            'graph.instagram.com/access_token*' => Http::response(['access_token' => 'long-token', 'expires_in' => 5184000]),
            'graph.instagram.com/v23.0/me*' => Http::response(['user_id' => '1789', 'username' => 'lojateste', 'name' => 'Loja Teste', 'account_type' => 'BUSINESS']),
        ]);

        $this->get('/api/v1/instagram/callback?'.http_build_query(['state' => $query['state'], 'code' => 'abc#_']))
            ->assertRedirect('https://app.test/integrations?instagram=conectado#instagram');

        $account = SocialAccount::firstOrFail();
        $this->assertSame('lojateste', $account->username);
        $this->assertSame('long-token', $account->access_token);
        // Criptografado no banco
        $this->assertNotSame('long-token', DB::table('social_accounts')->value('access_token'));

        // O mesmo state não serve duas vezes
        $this->get('/api/v1/instagram/callback?'.http_build_query(['state' => $query['state'], 'code' => 'abc']))
            ->assertRedirectContains('instagram=erro');

        $status = $this->as($this->owner)->getJson('/api/v1/social')->assertOk();
        $status->assertJsonPath('instagram.account.username', 'lojateste')->assertJsonPath('instagram.account.active', true);
        $this->assertStringNotContainsString('long-token', $status->getContent());
    }

    public function test_personal_account_is_refused(): void
    {
        $url = $this->as($this->owner)->postJson('/api/v1/social/instagram/connect')->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        Http::fake([
            'api.instagram.com/oauth/access_token' => Http::response(['access_token' => 'short', 'user_id' => 1]),
            'graph.instagram.com/access_token*' => Http::response(['access_token' => 'long', 'expires_in' => 5184000]),
            'graph.instagram.com/v23.0/me*' => Http::response(['user_id' => '1', 'username' => 'pessoa', 'account_type' => 'PERSONAL']),
        ]);

        $this->get('/api/v1/instagram/callback?'.http_build_query(['state' => $query['state'], 'code' => 'abc']))->assertRedirectContains('instagram=erro');
        $this->assertSame(0, SocialAccount::count());
    }

    public function test_post_needs_a_connected_account_and_crops_the_image_to_the_feed(): void
    {
        $image = UploadedFile::fake()->image('alta.png', 1000, 2000);
        $this->as($this->owner)->post('/api/v1/social/posts', ['image' => $image, 'caption' => 'Oi'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('networks');

        $this->connectedAccount();
        $post = $this->as($this->owner)->post('/api/v1/social/posts', [
            'image' => UploadedFile::fake()->image('alta.png', 1000, 2000),
            'caption' => 'Caneca nova',
            'scheduled_at' => now()->addDay()->toIso8601String(),
        ], ['Accept' => 'application/json'])->assertCreated()->json('posts.0');

        $this->assertSame('scheduled', $post['status']);
        $path = SocialPost::find($post['id'])->media[0];
        $this->assertStringEndsWith('.jpg', $path);
        [$w, $h] = getimagesizefromstring(Storage::disk('public')->get($path));
        $this->assertEqualsWithDelta(1.25, $h / $w, 0.01); // cortada em 4:5

        $this->as($this->owner)->getJson('/api/v1/social/posts')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_too_many_hashtags_are_refused(): void
    {
        $this->connectedAccount();
        $caption = implode(' ', array_map(fn ($i) => "#tag{$i}", range(1, 31)));
        $this->as($this->owner)->post('/api/v1/social/posts', ['image' => UploadedFile::fake()->image('a.jpg', 1080, 1080), 'caption' => $caption], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('caption');
    }

    public function test_command_publishes_due_posts(): void
    {
        $this->connectedAccount();
        $due = $this->makePost(['scheduled_at' => now()->subMinute()]);
        $later = $this->makePost(['scheduled_at' => now()->addHour()]);

        Http::fake([
            'graph.instagram.com/v23.0/1789/media_publish' => Http::response(['id' => 'm456']),
            'graph.instagram.com/v23.0/1789/media' => Http::response(['id' => 'c123']),
            'graph.instagram.com/v23.0/c123*' => Http::response(['status_code' => 'FINISHED']),
            'graph.instagram.com/v23.0/m456*' => Http::response(['permalink' => 'https://www.instagram.com/p/abc/']),
        ]);

        $this->artisan('social:publish')->assertSuccessful();

        $due->refresh();
        $this->assertSame('published', $due->status);
        $this->assertSame('m456', $due->external_id);
        $this->assertSame('https://www.instagram.com/p/abc/', $due->permalink);
        $this->assertSame('scheduled', $later->fresh()->status);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/1789/media')
            && str_contains($request['image_url'], '/storage/social/') && $request['caption'] === 'Legenda');
    }

    public function test_hidden_network_pauses_the_shop_posts(): void
    {
        $this->connectedAccount();
        $post = $this->makePost(['scheduled_at' => now()->subMinute()]);
        PlatformSetting::put(PlatformSetting::INSTAGRAM_VISIBLE, false);
        Http::fake();

        $this->artisan('social:publish')->assertSuccessful();

        $this->assertSame('scheduled', $post->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_revoked_access_fails_the_post_and_asks_to_reconnect(): void
    {
        $account = $this->connectedAccount();
        $post = $this->makePost(['scheduled_at' => now()->subMinute()]);
        Http::fake([
            'graph.instagram.com/v23.0/1789/media' => Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 400),
        ]);

        $this->artisan('social:publish')->assertSuccessful();

        $post->refresh();
        $this->assertSame('failed', $post->status);
        $this->assertStringContainsString('Conecte de novo', $post->error);
        $this->assertNotNull($account->fresh()->revoked_at);

        // Tentar de novo volta para a fila
        $this->as($this->owner)->postJson("/api/v1/social/posts/{$post->id}/retry")->assertOk()->assertJsonPath('status', 'scheduled');
    }

    public function test_other_store_cannot_touch_the_post(): void
    {
        $post = $this->makePost();
        $other = Company::create(['name' => 'Outra', 'slug' => 'outra-ig', 'plan' => Company::PLAN_PRO]);
        $intruder = User::factory()->create(['company_id' => $other->id]);

        $this->as($intruder)->deleteJson("/api/v1/social/posts/{$post->id}")->assertNotFound();
        $this->as($this->owner)->deleteJson("/api/v1/social/posts/{$post->id}")->assertNoContent();
        $this->assertSame(0, SocialPost::count());
    }

    public function test_template_caption_for_a_product(): void
    {
        $product = Product::create(['company_id' => $this->company->id, 'name' => 'Caneca Azul', 'sku' => 'C1', 'cost' => 10, 'sale_price' => 49.9, 'stock_quantity' => 5, 'active' => true, 'show_in_catalog' => true]);

        $caption = $this->as($this->owner)->postJson('/api/v1/social/caption', ['product_id' => $product->id])->assertOk()->json('caption');

        $this->assertStringContainsString('Caneca Azul', $caption);
        $this->assertStringContainsString('R$ 49,90', $caption);
        $this->assertStringContainsString('/catalog/loja-ig', $caption);
    }

    public function test_story_from_product_gets_the_automatic_art(): void
    {
        $this->connectedAccount();
        Storage::disk('public')->put('products/caneca.png', UploadedFile::fake()->image('c.png', 800, 600)->getContent());
        $product = Product::create(['company_id' => $this->company->id, 'name' => 'Caneca Azul Personalizada Com Nome e Foto da Família Toda', 'sku' => 'C1', 'cost' => 10, 'sale_price' => 49.9, 'discount_percent' => 10, 'stock_quantity' => 5, 'active' => true, 'image_path' => 'products/caneca.png']);

        $preview = $this->as($this->owner)->post('/api/v1/social/story-preview', ['product_id' => $product->id, 'cta' => 'Chama no direct'], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('image/jpeg', $preview->headers->get('Content-Type'));
        $this->assertSame([1080, 1920], array_slice(getimagesizefromstring($preview->getContent()), 0, 2));

        $post = $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'story', 'product_id' => $product->id, 'caption' => 'ignorada'], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('posts.0.type', 'story')->assertJsonPath('posts.0.caption', null)->json('posts.0');
        $path = SocialPost::find($post['id'])->media[0];
        $this->assertSame([1080, 1920], array_slice(getimagesizefromstring(Storage::disk('public')->get($path)), 0, 2));
    }

    public function test_story_from_a_landscape_upload_is_fitted_to_9_16(): void
    {
        $this->connectedAccount();
        $post = $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'story', 'image' => UploadedFile::fake()->image('largo.jpg', 1600, 900)], ['Accept' => 'application/json'])
            ->assertCreated()->json('posts.0');
        $path = SocialPost::find($post['id'])->media[0];
        $this->assertSame([1080, 1920], array_slice(getimagesizefromstring(Storage::disk('public')->get($path)), 0, 2));
    }

    public function test_story_is_published_as_stories_without_caption(): void
    {
        $this->connectedAccount();
        $story = $this->makePost(['type' => SocialPost::TYPE_STORY, 'caption' => null, 'scheduled_at' => now()->subMinute()]);
        Http::fake([
            'graph.instagram.com/v23.0/1789/media_publish' => Http::response(['id' => 's1']),
            'graph.instagram.com/v23.0/1789/media' => Http::response(['id' => 'c9']),
            'graph.instagram.com/v23.0/c9*' => Http::response(['status_code' => 'FINISHED']),
            'graph.instagram.com/v23.0/s1*' => Http::response(['permalink' => 'https://www.instagram.com/stories/lojateste/1/']),
        ]);

        $this->artisan('social:publish')->assertSuccessful();

        $this->assertSame('published', $story->fresh()->status);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/1789/media') && $request['media_type'] === 'STORIES' && ! isset($request['caption']));
    }

    public function test_data_deletion_request_removes_the_account(): void
    {
        $this->connectedAccount();
        $payload = rtrim(strtr(base64_encode(json_encode(['user_id' => '1789', 'algorithm' => 'HMAC-SHA256'])), '+/', '-_'), '=');
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'ig-secret', true)), '+/', '-_'), '=');

        $this->post('/api/v1/instagram/data-deletion', ['signed_request' => 'x'.$signature.'.'.$payload])->assertStatus(400);
        $this->assertSame(1, SocialAccount::count());

        $this->post('/api/v1/instagram/data-deletion', ['signed_request' => $signature.'.'.$payload])->assertOk()->assertJsonStructure(['url', 'confirmation_code']);
        $this->assertSame(0, SocialAccount::count());
    }

    private function makePost(array $overrides = []): SocialPost
    {
        Storage::disk('public')->put("social/{$this->company->id}/x.jpg", 'jpg');

        return SocialPost::create(array_merge([
            'company_id' => $this->company->id,
            'network' => SocialAccount::INSTAGRAM,
            'type' => SocialPost::TYPE_FEED,
            'caption' => 'Legenda',
            'media' => ["social/{$this->company->id}/x.jpg"],
            'scheduled_at' => now()->addHour(),
            'status' => SocialPost::STATUS_SCHEDULED,
            'created_by' => $this->owner->id,
        ], $overrides));
    }
}
