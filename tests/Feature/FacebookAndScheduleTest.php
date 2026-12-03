<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\SocialSchedule;
use App\Models\User;
use App\Services\Social\SocialScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Redes sociais (fase 3): Página do Facebook, post em várias redes e postagem automática por dia e horário. */
class FacebookAndScheduleTest extends TestCase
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
            'services.facebook.app_id' => 'fb-app',
            'services.facebook.app_secret' => 'fb-secret',
            'services.facebook.graph_version' => 'v23.0',
            'services.frontend_url' => 'https://app.test',
        ]);
        $this->company = Company::create(['name' => 'Loja', 'slug' => 'loja-fb', 'plan' => Company::PLAN_PRO, 'timezone' => 'America/Sao_Paulo']);
        $this->owner = User::factory()->create(['company_id' => $this->company->id]);
        PlatformSetting::put(PlatformSetting::INSTAGRAM_VISIBLE, true);
        PlatformSetting::put(PlatformSetting::FACEBOOK_VISIBLE, true);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function account(string $network, array $overrides = []): SocialAccount
    {
        return SocialAccount::create(array_merge([
            'company_id' => $this->company->id,
            'network' => $network,
            'external_id' => $network === SocialAccount::FACEBOOK ? '555' : '1789',
            'owner_external_id' => $network === SocialAccount::FACEBOOK ? '42' : null,
            'name' => 'Loja',
            'access_token' => 'page-token',
            'connected_at' => now(),
        ], $overrides));
    }

    private function fakeOauth(array $pages): void
    {
        Http::fake([
            'graph.facebook.com/v23.0/oauth/access_token*' => Http::response(['access_token' => 'user-token']),
            'graph.facebook.com/v23.0/me/accounts*' => Http::response(['data' => $pages]),
            'graph.facebook.com/v23.0/me?*' => Http::response(['id' => '42', 'name' => 'Dona']),
        ]);
    }

    private function startConnect(): string
    {
        $url = $this->as($this->owner)->postJson('/api/v1/social/facebook/connect')->assertOk()->json('url');
        $this->assertStringStartsWith('https://www.facebook.com/v23.0/dialog/oauth?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        return $query['state'];
    }

    private function product(array $overrides = []): Product
    {
        Storage::disk('public')->put('products/p.png', UploadedFile::fake()->image('p.png', 800, 800)->getContent());

        return Product::create(array_merge([
            'company_id' => $this->company->id, 'name' => 'Caneca', 'sku' => 'C'.uniqid(), 'cost' => 10, 'sale_price' => 50,
            'stock_quantity' => 5, 'active' => true, 'show_in_catalog' => true, 'image_path' => 'products/p.png',
        ], $overrides));
    }

    public function test_hidden_facebook_is_not_reachable(): void
    {
        PlatformSetting::put(PlatformSetting::FACEBOOK_VISIBLE, false);
        $this->as($this->owner)->getJson('/api/v1/social')->assertOk()->assertJsonPath('facebook.visible', false)->assertJsonPath('instagram.visible', true);
        $this->as($this->owner)->postJson('/api/v1/social/facebook/connect')->assertNotFound();
    }

    public function test_single_page_connects_right_away(): void
    {
        $state = $this->startConnect();
        $this->fakeOauth([['id' => '555', 'name' => 'Loja Página', 'access_token' => 'page-token', 'picture' => ['data' => ['url' => 'https://img/p.jpg']]]]);

        $this->get('/api/v1/facebook/callback?'.http_build_query(['state' => $state, 'code' => 'abc']))
            ->assertRedirect('https://app.test/integrations?facebook=conectado#facebook');

        $account = SocialAccount::where('network', 'facebook')->firstOrFail();
        $this->assertSame('555', $account->external_id);
        $this->assertSame('42', $account->owner_external_id);
        $this->assertSame('page-token', $account->access_token);
        $this->as($this->owner)->getJson('/api/v1/social')->assertJsonPath('facebook.account.name', 'Loja Página');
    }

    public function test_several_pages_ask_to_choose(): void
    {
        $state = $this->startConnect();
        $this->fakeOauth([
            ['id' => '555', 'name' => 'Loja A', 'access_token' => 'tok-a'],
            ['id' => '666', 'name' => 'Loja B', 'access_token' => 'tok-b'],
        ]);

        $location = $this->get('/api/v1/facebook/callback?'.http_build_query(['state' => $state, 'code' => 'abc']))->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('facebook=escolher', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(0, SocialAccount::count());

        $pages = $this->as($this->owner)->getJson('/api/v1/social/facebook/pages/'.$query['escolha'])->assertOk()->json('pages');
        $this->assertCount(2, $pages);
        $this->assertArrayNotHasKey('access_token', $pages[0]);

        // Outra loja não usa a escolha
        $other = Company::create(['name' => 'Outra', 'slug' => 'outra-fb', 'plan' => Company::PLAN_PRO]);
        $intruder = User::factory()->create(['company_id' => $other->id]);
        $this->as($intruder)->postJson('/api/v1/social/facebook/select', ['token' => $query['escolha'], 'page_id' => '666'])->assertStatus(422);

        $this->as($this->owner)->postJson('/api/v1/social/facebook/select', ['token' => $query['escolha'], 'page_id' => '666'])
            ->assertOk()->assertJsonPath('account.name', 'Loja B');
        $this->assertSame('tok-b', SocialAccount::firstOrFail()->access_token);
    }

    public function test_post_on_both_networks_creates_one_post_each_with_its_own_file(): void
    {
        $this->account(SocialAccount::INSTAGRAM);
        $this->as($this->owner)->post('/api/v1/social/posts', ['networks' => ['instagram', 'facebook'], 'image' => UploadedFile::fake()->image('a.jpg', 1080, 1080), 'caption' => 'Oi'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('networks');

        $this->account(SocialAccount::FACEBOOK);
        $posts = $this->as($this->owner)->post('/api/v1/social/posts', ['networks' => ['instagram', 'facebook'], 'image' => UploadedFile::fake()->image('a.jpg', 1080, 1080), 'caption' => 'Oi'], ['Accept' => 'application/json'])
            ->assertCreated()->json('posts');

        $this->assertSame(['instagram', 'facebook'], array_column($posts, 'network'));
        $media = SocialPost::pluck('media')->map(fn ($m) => $m[0]);
        $this->assertCount(2, $media->unique());
        $media->each(fn ($path) => Storage::disk('public')->assertExists($path));
    }

    public function test_facebook_photo_and_story_are_published_on_the_page(): void
    {
        $this->account(SocialAccount::FACEBOOK);
        Storage::disk('public')->put("social/{$this->company->id}/f.jpg", 'jpg');
        $base = ['company_id' => $this->company->id, 'network' => 'facebook', 'media' => ["social/{$this->company->id}/f.jpg"], 'scheduled_at' => now()->subMinute(), 'status' => 'scheduled', 'created_by' => $this->owner->id];
        $feed = SocialPost::create($base + ['type' => 'feed', 'caption' => 'Legenda FB']);
        $story = SocialPost::create($base + ['type' => 'story', 'caption' => null]);

        Http::fake(function ($request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, '/555/photo_stories') => Http::response(['success' => true, 'post_id' => 'st1']),
                str_contains($url, '/555/photos') && $request['published'] === 'false' => Http::response(['id' => 'ph1']),
                str_contains($url, '/555/photos') => Http::response(['id' => 'ph0', 'post_id' => '555_1']),
                default => Http::response(['permalink_url' => 'https://facebook.com/x']),
            };
        });

        $this->artisan('social:publish')->assertSuccessful();

        $this->assertSame('published', $feed->fresh()->status);
        $this->assertSame('555_1', $feed->fresh()->external_id);
        $this->assertSame('https://facebook.com/x', $feed->fresh()->permalink);
        $this->assertSame('published', $story->fresh()->status);
        $this->assertSame('st1', $story->fresh()->external_id);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/555/photos') && ($r->data()['message'] ?? null) === 'Legenda FB' && ($r->data()['access_token'] ?? null) === 'page-token');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/555/photo_stories') && ($r->data()['photo_id'] ?? null) === 'ph1');
    }

    public function test_schedule_settings_are_saved_and_show_the_next_run(): void
    {
        $this->product(['name' => 'Primeiro']);
        $this->as($this->owner)->getJson('/api/v1/social/schedule')->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('eligible_count', 1);

        $this->as($this->owner)->putJson('/api/v1/social/schedule', [
            'enabled' => true, 'days' => [5, 1], 'times' => ['19:00', '09:30'], 'type' => 'both',
            'networks' => ['instagram', 'facebook'], 'only_in_stock' => true, 'ai_caption' => false,
        ])->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('days', [1, 5])
            ->assertJsonPath('times', ['09:30', '19:00'])
            ->assertJsonPath('next_product.name', 'Primeiro');

        $this->assertNotNull($this->as($this->owner)->getJson('/api/v1/social/schedule')->json('next_run_at'));
        $this->assertSame($this->owner->id, SocialSchedule::firstOrFail()->updated_by);

        $this->as($this->owner)->putJson('/api/v1/social/schedule', [
            'enabled' => true, 'days' => [], 'times' => ['25:00'], 'type' => 'x', 'networks' => [], 'only_in_stock' => true, 'ai_caption' => false,
        ])->assertStatus(422)->assertJsonValidationErrors(['days', 'times.0', 'type', 'networks']);
    }

    public function test_schedule_queues_the_product_of_the_turn_once_per_slot(): void
    {
        $this->account(SocialAccount::INSTAGRAM);
        $this->account(SocialAccount::FACEBOOK);
        $old = $this->product(['name' => 'Antigo']);
        $new = $this->product(['name' => 'Novo']);
        $this->product(['name' => 'Sem estoque', 'stock_quantity' => 0]);
        $this->product(['name' => 'Fora do catálogo', 'show_in_catalog' => false]);
        // "Antigo" já saiu nas redes; "Novo" nunca: é a vez dele
        SocialPost::create(['company_id' => $this->company->id, 'network' => 'instagram', 'type' => 'feed', 'media' => [], 'product_id' => $old->id, 'scheduled_at' => now()->subDays(3), 'status' => 'published', 'created_by' => $this->owner->id]);

        SocialSchedule::create(array_merge(SocialSchedule::DEFAULTS, [
            'company_id' => $this->company->id, 'enabled' => true, 'days' => [1, 2, 3, 4, 5, 6, 7], 'times' => ['18:00'],
            'type' => 'both', 'networks' => ['instagram', 'facebook'], 'updated_by' => $this->owner->id,
        ]));
        $scheduler = app(SocialScheduler::class);
        $at = Carbon::parse('2027-01-11 18:05', 'America/Sao_Paulo');

        $this->assertSame(0, $scheduler->run($this->company, Carbon::parse('2027-01-11 17:55', 'America/Sao_Paulo')));
        $this->assertSame(4, $scheduler->run($this->company, $at)); // feed + story, em 2 redes
        $this->assertSame(0, $scheduler->run($this->company, $at->copy()->addMinute())); // o mesmo horário não repete

        $auto = SocialPost::where('origin', 'auto')->get();
        $this->assertCount(4, $auto);
        $this->assertSame([$new->id], $auto->pluck('product_id')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(['instagram', 'facebook'], $auto->pluck('network')->unique()->values()->all());
        $this->assertSame(1, $auto->where('type', 'story')->where('network', 'facebook')->count());
        $this->assertNull($auto->firstWhere('type', 'story')->caption);
        $this->assertStringContainsString('Novo', $auto->firstWhere('type', 'feed')->caption);
        $this->assertCount(4, $auto->map(fn ($p) => $p->media[0])->unique());

        // No dia seguinte, o rodízio passa para o "Antigo"
        $scheduler->run($this->company, $at->copy()->addDay());
        $this->assertSame($old->id, SocialPost::where('origin', 'auto')->latest('id')->value('product_id'));
    }

    public function test_schedule_without_connected_network_creates_nothing(): void
    {
        $this->product();
        SocialSchedule::create(array_merge(SocialSchedule::DEFAULTS, ['company_id' => $this->company->id, 'enabled' => true, 'days' => [1, 2, 3, 4, 5, 6, 7], 'times' => ['18:00'], 'updated_by' => $this->owner->id]));

        $this->assertSame(0, app(SocialScheduler::class)->run($this->company, Carbon::parse('2027-01-11 18:01', 'America/Sao_Paulo')));
        $this->assertSame(0, SocialPost::count());
        $this->assertSame('2027-01-11 18:00', SocialSchedule::firstOrFail()->last_slot);
    }

    public function test_facebook_data_deletion_removes_the_page(): void
    {
        $this->account(SocialAccount::FACEBOOK);
        $payload = rtrim(strtr(base64_encode(json_encode(['user_id' => '42', 'algorithm' => 'HMAC-SHA256'])), '+/', '-_'), '=');
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'fb-secret', true)), '+/', '-_'), '=');

        $this->post('/api/v1/facebook/data-deletion', ['signed_request' => 'x'.$signature.'.'.$payload])->assertStatus(400);
        $this->post('/api/v1/facebook/data-deletion', ['signed_request' => $signature.'.'.$payload])->assertOk()->assertJsonStructure(['url', 'confirmation_code']);
        $this->assertSame(0, SocialAccount::count());
    }
}
