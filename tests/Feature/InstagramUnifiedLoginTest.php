<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PlatformSetting;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Social\InstagramAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Instagram pelo login unificado da Meta (apps novos, sem "Login do Instagram"): INSTAGRAM_CONFIG_ID + app do Facebook. */
class InstagramUnifiedLoginTest extends TestCase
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
            'services.instagram.client_id' => null,
            'services.instagram.client_secret' => null,
            'services.instagram.config_id' => 'cfg-1',
            'services.instagram.redirect_uri' => null,
            'services.facebook.app_id' => 'fb-app',
            'services.facebook.app_secret' => 'fb-secret',
            'services.facebook.graph_version' => 'v23.0',
            'app.url' => 'https://api.test',
            'services.frontend_url' => 'https://app.test',
        ]);
        $this->company = Company::create(['name' => 'Loja', 'slug' => 'loja-igu', 'plan' => Company::PLAN_PRO]);
        $this->owner = User::factory()->create(['company_id' => $this->company->id]);
        PlatformSetting::put(PlatformSetting::INSTAGRAM_VISIBLE, true);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** Pede o link de conexão e devolve o "state". */
    private function connect(): string
    {
        $url = $this->as($this->owner)->postJson('/api/v1/social/instagram/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://www.facebook.com/v23.0/dialog/oauth?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('fb-app', $query['client_id']);
        $this->assertSame('cfg-1', $query['config_id']);
        $this->assertSame('https://api.test/api/v1/instagram/callback', $query['redirect_uri']);
        $this->assertArrayNotHasKey('scope', $query);

        return $query['state'];
    }

    private function fakeToken(array $scopes = ['instagram_basic', 'instagram_content_publish'], int $expiresAt = 0): array
    {
        return [
            'graph.facebook.com/v23.0/oauth/access_token*' => Http::response(['access_token' => 'suat-token', 'token_type' => 'bearer']),
            'graph.facebook.com/v23.0/debug_token*' => Http::response(['data' => ['is_valid' => true, 'scopes' => $scopes, 'expires_at' => $expiresAt]]),
        ];
    }

    public function test_status_is_available_with_the_facebook_app(): void
    {
        $this->as($this->owner)->getJson('/api/v1/social')->assertOk()->assertJsonPath('instagram.available', true);
        config(['services.facebook.app_secret' => null]);
        $this->as($this->owner)->getJson('/api/v1/social')->assertOk()->assertJsonPath('instagram.available', false);
    }

    public function test_connect_saves_the_assigned_account_with_a_token_that_does_not_expire(): void
    {
        $state = $this->connect();
        Http::fake($this->fakeToken() + [
            'graph.facebook.com/v23.0/me/assigned_instagram_accounts*' => Http::response(['data' => [
                ['id' => '1789', 'username' => 'lojateste', 'name' => 'Loja Teste', 'profile_picture_url' => 'https://cdn.test/p.jpg'],
            ]]),
        ]);

        $this->get('/api/v1/instagram/callback?'.http_build_query(['state' => $state, 'code' => 'abc#_']))
            ->assertRedirect('https://app.test/integrations?instagram=conectado#instagram');

        $account = SocialAccount::firstOrFail();
        $this->assertSame('1789', $account->external_id);
        $this->assertSame('lojateste', $account->username);
        $this->assertSame('suat-token', $account->access_token);
        $this->assertNull($account->token_expires_at);
        $this->assertTrue($account->isActive());

        Http::assertSent(fn ($r) => str_contains($r->url(), 'oauth/access_token') && $r['client_id'] === 'fb-app'
            && $r['client_secret'] === 'fb-secret' && $r['code'] === 'abc');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'instagram.com'));
    }

    public function test_token_with_expiry_is_saved_with_it(): void
    {
        $state = $this->connect();
        Http::fake($this->fakeToken(expiresAt: now()->addDays(60)->timestamp) + [
            'graph.facebook.com/v23.0/me/assigned_instagram_accounts*' => Http::response(['data' => [['id' => '1789', 'username' => 'lojateste']]]),
        ]);

        $this->get('/api/v1/instagram/callback?'.http_build_query(['state' => $state, 'code' => 'abc']))->assertRedirectContains('instagram=conectado');
        $this->assertTrue(SocialAccount::firstOrFail()->token_expires_at->between(now()->addDays(59), now()->addDays(61)));
    }

    public function test_falls_back_to_the_account_linked_to_a_page(): void
    {
        $state = $this->connect();
        Http::fake($this->fakeToken() + [
            'graph.facebook.com/v23.0/me/assigned_instagram_accounts*' => Http::response(['data' => []]),
            'graph.facebook.com/v23.0/me/accounts*' => Http::response(['data' => [
                ['id' => 'page-1'],
                ['id' => 'page-2', 'instagram_business_account' => ['id' => '2001', 'username' => 'dapagina']],
            ]]),
        ]);

        $this->get('/api/v1/instagram/callback?'.http_build_query(['state' => $state, 'code' => 'abc']))->assertRedirectContains('instagram=conectado');
        $this->assertSame('dapagina', SocialAccount::firstOrFail()->username);
    }

    public function test_no_profile_released_is_refused(): void
    {
        $state = $this->connect();
        Http::fake($this->fakeToken() + [
            'graph.facebook.com/v23.0/me/assigned_instagram_accounts*' => Http::response(['data' => []]),
            'graph.facebook.com/v23.0/me/accounts*' => Http::response(['data' => []]),
        ]);

        $this->get('/api/v1/instagram/callback?'.http_build_query(['state' => $state, 'code' => 'abc']))
            ->assertRedirectContains('instagram=erro')->assertRedirectContains(urlencode('Nenhum perfil do Instagram'));
        $this->assertSame(0, SocialAccount::count());
    }

    public function test_missing_publish_permission_is_refused(): void
    {
        $state = $this->connect();
        Http::fake($this->fakeToken(['instagram_basic']));

        $this->get('/api/v1/instagram/callback?'.http_build_query(['state' => $state, 'code' => 'abc']))
            ->assertRedirectContains('instagram=erro')->assertRedirectContains(urlencode('permissão para publicar'));
        $this->assertSame(0, SocialAccount::count());
    }

    public function test_posts_are_published_through_graph_facebook(): void
    {
        SocialAccount::create([
            'company_id' => $this->company->id, 'network' => SocialAccount::INSTAGRAM, 'external_id' => '1789',
            'username' => 'lojateste', 'access_token' => 'suat-token', 'token_expires_at' => null, 'connected_at' => now(),
        ]);
        Storage::disk('public')->put("social/{$this->company->id}/x.jpg", 'jpg');
        $post = SocialPost::create([
            'company_id' => $this->company->id, 'network' => SocialAccount::INSTAGRAM, 'type' => SocialPost::TYPE_FEED,
            'caption' => 'Legenda', 'media' => ["social/{$this->company->id}/x.jpg"], 'scheduled_at' => now()->subMinute(),
            'status' => SocialPost::STATUS_SCHEDULED, 'created_by' => $this->owner->id,
        ]);
        Http::fake([
            'graph.facebook.com/v23.0/1789/media_publish' => Http::response(['id' => 'm456']),
            'graph.facebook.com/v23.0/1789/media' => Http::response(['id' => 'c123']),
            'graph.facebook.com/v23.0/c123*' => Http::response(['status_code' => 'FINISHED']),
            'graph.facebook.com/v23.0/m456*' => Http::response(['permalink' => 'https://www.instagram.com/p/abc/']),
        ]);

        $this->artisan('social:publish')->assertSuccessful();

        $post->refresh();
        $this->assertSame('published', $post->status);
        $this->assertSame('https://www.instagram.com/p/abc/', $post->permalink);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'graph.instagram.com'));
    }

    public function test_token_is_not_refreshed(): void
    {
        $account = SocialAccount::create([
            'company_id' => $this->company->id, 'network' => SocialAccount::INSTAGRAM, 'external_id' => '1789',
            'access_token' => 'suat-token', 'token_expires_at' => now()->addDays(3), 'connected_at' => now(),
        ]);
        Http::fake();

        $this->assertSame('suat-token', app(InstagramAccounts::class)->token($account));
        Http::assertNothingSent();
    }

    public function test_meta_notices_are_signed_with_the_facebook_app_secret(): void
    {
        SocialAccount::create([
            'company_id' => $this->company->id, 'network' => SocialAccount::INSTAGRAM, 'external_id' => '1789',
            'access_token' => 'suat-token', 'connected_at' => now(),
        ]);
        $payload = rtrim(strtr(base64_encode(json_encode(['user_id' => '1789', 'algorithm' => 'HMAC-SHA256'])), '+/', '-_'), '=');
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'fb-secret', true)), '+/', '-_'), '=');

        $this->post('/api/v1/instagram/data-deletion', ['signed_request' => $signature.'.'.$payload])->assertOk();
        $this->assertSame(0, SocialAccount::count());
    }
}
