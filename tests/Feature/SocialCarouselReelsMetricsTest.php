<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Redes sociais (fase 4): carrossel, Reels e os números dos posts. */
class SocialCarouselReelsMetricsTest extends TestCase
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
            'services.facebook.app_id' => 'fb-app',
            'services.facebook.app_secret' => 'fb-secret',
            'services.facebook.graph_version' => 'v23.0',
        ]);
        $this->company = Company::create(['name' => 'Loja', 'slug' => 'loja-f4', 'plan' => Company::PLAN_PRO]);
        $this->owner = User::factory()->create(['company_id' => $this->company->id]);
        PlatformSetting::put(PlatformSetting::INSTAGRAM_VISIBLE, true);
        PlatformSetting::put(PlatformSetting::FACEBOOK_VISIBLE, true);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function account(string $network): SocialAccount
    {
        return SocialAccount::create([
            'company_id' => $this->company->id,
            'network' => $network,
            'external_id' => $network === SocialAccount::FACEBOOK ? '555' : '1789',
            'username' => 'loja',
            'name' => 'Loja',
            'access_token' => $network === SocialAccount::FACEBOOK ? 'page-token' : 'ig-token',
            'token_expires_at' => $network === SocialAccount::FACEBOOK ? null : now()->addDays(50),
            'connected_at' => now(),
        ]);
    }

    private function makePost(array $overrides): SocialPost
    {
        $media = $overrides['media'] ?? ["social/{$this->company->id}/a.jpg"];
        foreach ($media as $path) {
            Storage::disk('public')->put($path, 'x');
        }

        return SocialPost::create(array_merge([
            'company_id' => $this->company->id,
            'network' => SocialAccount::INSTAGRAM,
            'type' => SocialPost::TYPE_FEED,
            'caption' => 'Legenda',
            'media' => $media,
            'scheduled_at' => now()->subMinute(),
            'status' => SocialPost::STATUS_SCHEDULED,
            'created_by' => $this->owner->id,
        ], $overrides));
    }

    private function imageSize(string $path): array
    {
        return array_slice(getimagesizefromstring(Storage::disk('public')->get($path)), 0, 2);
    }

    public function test_carousel_from_uploads_keeps_every_photo_in_the_shape_of_the_first(): void
    {
        $this->account(SocialAccount::INSTAGRAM);
        $this->account(SocialAccount::FACEBOOK);

        $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'carousel', 'images' => [UploadedFile::fake()->image('1.jpg', 1000, 1000)]], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('images');

        $posts = $this->as($this->owner)->post('/api/v1/social/posts', [
            'type' => 'carousel',
            'networks' => ['instagram', 'facebook'],
            'caption' => 'Três fotos',
            'images' => [
                UploadedFile::fake()->image('1.jpg', 1000, 1250), // 4:5
                UploadedFile::fake()->image('2.jpg', 1600, 900),
                UploadedFile::fake()->image('3.jpg', 800, 800),
            ],
        ], ['Accept' => 'application/json'])->assertCreated()->json('posts');

        $this->assertCount(2, $posts);
        $instagram = SocialPost::find($posts[0]['id']);
        $this->assertSame('carousel', $instagram->type);
        $this->assertCount(3, $instagram->media);
        foreach ($instagram->media as $path) {
            [$w, $h] = $this->imageSize($path);
            $this->assertEqualsWithDelta(1.25, $h / $w, 0.01);
        }
        // O post do Facebook tem os seus próprios arquivos
        $this->assertEmpty(array_intersect($instagram->media, SocialPost::find($posts[1]['id'])->media));
    }

    public function test_carousel_from_product_uses_the_gallery(): void
    {
        $this->account(SocialAccount::INSTAGRAM);
        $product = Product::create(['company_id' => $this->company->id, 'name' => 'Vaso', 'sku' => 'V1', 'cost' => 5, 'sale_price' => 30, 'stock_quantity' => 3, 'active' => true]);
        Storage::disk('public')->put('products/v1.png', UploadedFile::fake()->image('v1.png', 900, 900)->getContent());
        ProductImage::create(['product_id' => $product->id, 'path' => 'products/v1.png', 'position' => 0]);

        $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'carousel', 'product_id' => $product->id], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('product_id');

        Storage::disk('public')->put('products/v2.png', UploadedFile::fake()->image('v2.png', 600, 900)->getContent());
        ProductImage::create(['product_id' => $product->id, 'path' => 'products/v2.png', 'position' => 1]);

        $post = $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'carousel', 'product_id' => $product->id, 'caption' => 'Vaso'], ['Accept' => 'application/json'])
            ->assertCreated()->json('posts.0');
        $media = SocialPost::find($post['id'])->media;
        $this->assertCount(2, $media);
        [$w0, $h0] = $this->imageSize($media[0]);
        [$w1, $h1] = $this->imageSize($media[1]);
        $this->assertEqualsWithDelta($h0 / $w0, $h1 / $w1, 0.01); // a segunda (em pé) cortada no formato da primeira
    }

    public function test_reel_stores_the_video(): void
    {
        $this->account(SocialAccount::INSTAGRAM);

        $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'reel'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('video');
        $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'reel', 'video' => UploadedFile::fake()->create('v.avi', 500, 'video/x-msvideo')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('video');

        $post = $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'reel', 'caption' => 'Bastidores', 'video' => UploadedFile::fake()->create('v.mp4', 2000, 'video/mp4')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('posts.0.type', 'reel')->json('posts.0');
        $path = SocialPost::find($post['id'])->media[0];
        $this->assertStringEndsWith('.mp4', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_video_dropped_by_the_server_says_why(): void
    {
        $this->account(SocialAccount::INSTAGRAM);
        $tmp = tempnam(sys_get_temp_dir(), 'vid');
        $tooBig = new UploadedFile($tmp, 'v.mp4', 'video/mp4', UPLOAD_ERR_INI_SIZE, true);
        $partial = new UploadedFile($tmp, 'v.mp4', 'video/mp4', UPLOAD_ERR_PARTIAL, true);

        $message = $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'reel', 'video' => $tooBig], ['Accept' => 'application/json'])
            ->assertStatus(422)->json('errors.video.0');
        $this->assertNotSame('Envie o vídeo do Reels.', $message);
        $this->assertStringContainsString('MB', $message);

        $this->as($this->owner)->post('/api/v1/social/posts', ['type' => 'reel', 'video' => $partial], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.video.0', 'O arquivo não chegou inteiro. Confira a internet e tente de novo.');
        $this->assertSame(0, SocialPost::count());
    }

    public function test_instagram_carousel_is_published_with_one_container_per_photo(): void
    {
        $this->account(SocialAccount::INSTAGRAM);
        $post = $this->makePost(['type' => 'carousel', 'media' => ["social/{$this->company->id}/1.jpg", "social/{$this->company->id}/2.jpg"]]);
        $items = 0;
        Http::fake(function (HttpRequest $request) use (&$items) {
            $url = $request->url();

            return match (true) {
                str_ends_with($url, '/1789/media_publish') => Http::response(['id' => 'm1']),
                str_ends_with($url, '/1789/media') && ($request->data()['is_carousel_item'] ?? null) === 'true' => Http::response(['id' => 'item'.(++$items)]),
                str_ends_with($url, '/1789/media') => Http::response(['id' => 'parent']),
                str_contains($url, '/parent') => Http::response(['status_code' => 'FINISHED']),
                default => Http::response(['permalink' => 'https://www.instagram.com/p/c/']),
            };
        });

        $this->artisan('social:publish')->assertSuccessful();

        $this->assertSame('published', $post->fresh()->status);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/1789/media') && ($r->data()['media_type'] ?? null) === 'CAROUSEL'
            && $r->data()['children'] === 'item1,item2' && $r->data()['caption'] === 'Legenda');
    }

    public function test_instagram_reel_waits_for_processing_across_minutes(): void
    {
        $this->account(SocialAccount::INSTAGRAM);
        $post = $this->makePost(['type' => 'reel', 'media' => ["social/{$this->company->id}/v.mp4"], 'attempts' => 7]);
        $status = 'IN_PROGRESS';
        Http::fake(function (HttpRequest $request) use (&$status) {
            $url = $request->url();

            return match (true) {
                str_ends_with($url, '/1789/media_publish') => Http::response(['id' => 'r1']),
                str_ends_with($url, '/1789/media') => Http::response(['id' => 'reelc']),
                str_contains($url, '/reelc') => Http::response(['status_code' => $status]),
                default => Http::response(['permalink' => 'https://www.instagram.com/reel/r1/']),
            };
        });

        $this->artisan('social:publish')->assertSuccessful();
        $post->refresh();
        // Vídeo ganha mais tempo que imagem (8ª tentativa ainda não falha)
        $this->assertSame('scheduled', $post->status);
        $this->assertSame('reelc', $post->container_id);

        $status = 'FINISHED';
        $this->artisan('social:publish')->assertSuccessful();
        $this->assertSame('published', $post->fresh()->status);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/1789/media') && ($r->data()['media_type'] ?? null) === 'REELS'
            && str_contains($r->data()['video_url'], '.mp4') && $r->data()['share_to_feed'] === 'true');
        // O container é criado uma vez só
        Http::assertSentCount(1 + 5 + 1 + 1 + 1); // criar, 5 conferidas, conferida, publicar, link
    }

    public function test_facebook_carousel_and_reel(): void
    {
        $this->account(SocialAccount::FACEBOOK);
        $carousel = $this->makePost(['network' => 'facebook', 'type' => 'carousel', 'media' => ["social/{$this->company->id}/1.jpg", "social/{$this->company->id}/2.jpg"]]);
        $reel = $this->makePost(['network' => 'facebook', 'type' => 'reel', 'caption' => 'Vídeo', 'media' => ["social/{$this->company->id}/v.mp4"]]);
        $photos = 0;
        Http::fake(function (HttpRequest $request) use (&$photos) {
            $url = $request->url();
            $data = $request->data();

            return match (true) {
                str_contains($url, '/555/photos') => Http::response(['id' => 'ph'.(++$photos)]),
                str_contains($url, '/555/feed') => Http::response(['id' => '555_9']),
                str_contains($url, '/555/video_reels') && ($data['upload_phase'] ?? null) === 'start' => Http::response(['video_id' => 'vid1', 'upload_url' => 'x']),
                str_contains($url, 'rupload.facebook.com') => Http::response(['success' => true]),
                str_contains($url, '/555/video_reels') => Http::response(['success' => true]),
                default => Http::response(['permalink_url' => 'https://facebook.com/p']),
            };
        });

        $this->artisan('social:publish')->assertSuccessful();

        $this->assertSame('555_9', $carousel->fresh()->external_id);
        $this->assertSame('vid1', $reel->fresh()->external_id);
        $this->assertSame('https://www.facebook.com/reel/vid1', $reel->fresh()->permalink);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/555/feed') && ($r->data()['message'] ?? null) === 'Legenda'
            && $r->data()['attached_media'] === ['{"media_fbid":"ph1"}', '{"media_fbid":"ph2"}']);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'rupload.facebook.com/video-upload/v23.0/vid1')
            && $r->hasHeader('file_url') && str_contains($r->header('file_url')[0], '.mp4') && $r->header('Authorization')[0] === 'OAuth page-token');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/555/video_reels') && ($r->data()['upload_phase'] ?? null) === 'finish'
            && $r->data()['video_state'] === 'PUBLISHED' && $r->data()['description'] === 'Vídeo');
    }

    public function test_metrics_are_read_and_not_asked_again_too_soon(): void
    {
        $this->account(SocialAccount::INSTAGRAM);
        $this->account(SocialAccount::FACEBOOK);
        $base = ['status' => 'published', 'published_at' => now()->subHours(5)];
        $ig = $this->makePost($base + ['external_id' => 'm1']);
        $fb = $this->makePost($base + ['network' => 'facebook', 'external_id' => '555_1']);
        $old = $this->makePost(['status' => 'published', 'published_at' => now()->subDays(40), 'external_id' => 'm0']);

        Http::fake([
            'graph.instagram.com/v23.0/m1/insights*' => Http::response(['data' => [
                ['name' => 'reach', 'values' => [['value' => 120]]],
                ['name' => 'likes', 'values' => [['value' => 14]]],
                ['name' => 'saved', 'values' => [['value' => 3]]],
                ['name' => 'views', 'total_value' => ['value' => 300]],
            ]]),
            'graph.facebook.com/v23.0/555_1/insights*' => Http::response(['error' => ['message' => 'no permission', 'code' => 10]], 400),
            'graph.facebook.com/v23.0/555_1*' => Http::response(['likes' => ['summary' => ['total_count' => 7]], 'comments' => ['summary' => ['total_count' => 2]], 'shares' => ['count' => 1]]),
        ]);

        $this->artisan('social:metrics')->assertSuccessful();

        $this->assertEquals(['reach' => 120, 'likes' => 14, 'saves' => 3, 'views' => 300], $ig->fresh()->metrics);
        $this->assertEquals(['likes' => 7, 'comments' => 2, 'shares' => 1], $fb->fresh()->metrics);
        $this->assertNull($old->fresh()->metrics_at);

        Http::fake();
        $this->artisan('social:metrics')->assertSuccessful();
        Http::assertNothingSent();

        $summary = $this->as($this->owner)->getJson('/api/v1/social/insights')->assertOk();
        $summary->assertJsonPath('posts', 2)->assertJsonPath('totals.reach', 120)->assertJsonPath('totals.likes', 21)
            ->assertJsonPath('by_network.facebook.likes', 7)->assertJsonPath('top.0.id', $ig->id);
    }

    public function test_instagram_metrics_fall_back_to_likes_and_comments_without_insights_permission(): void
    {
        $this->account(SocialAccount::INSTAGRAM);
        $post = $this->makePost(['status' => 'published', 'published_at' => now()->subHour(), 'external_id' => 'm1']);
        Http::fake([
            'graph.instagram.com/v23.0/m1/insights*' => Http::response(['error' => ['message' => 'permission', 'code' => 10]], 400),
            'graph.instagram.com/v23.0/m1*' => Http::response(['like_count' => 9, 'comments_count' => 4]),
        ]);

        $this->artisan('social:metrics')->assertSuccessful();

        $this->assertEquals(['likes' => 9, 'comments' => 4], $post->fresh()->metrics);
    }
}
