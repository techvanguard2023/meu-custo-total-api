<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Admin → Sistema → Recursos: liberar o Instagram e o Facebook para os lojistas, cada um separado. */
class SocialVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $company = Company::create(['name' => 'Loja', 'slug' => 'loja-social', 'plan' => Company::PLAN_PRO]);
        $this->owner = User::factory()->create(['company_id' => $company->id]);
        $this->admin = User::factory()->create(['company_id' => $company->id]);
        config(['services.platform.admin_emails' => [strtolower($this->admin->email)]]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    public function test_both_networks_start_hidden_for_shops_but_admins_see_them(): void
    {
        $this->as($this->admin)->getJson('/api/v1/admin/features')->assertOk()
            ->assertJsonPath('instagram_visible', false)
            ->assertJsonPath('facebook_visible', false);

        $this->assertFalse(PlatformSetting::socialVisible('instagram', $this->owner));
        $this->assertFalse(PlatformSetting::socialVisible('facebook', $this->owner));
        $this->assertTrue(PlatformSetting::socialVisible('instagram', $this->admin));
        $this->assertTrue(PlatformSetting::socialVisible('facebook', $this->admin));
        $this->assertFalse(PlatformSetting::socialVisible('tiktok', $this->owner));
    }

    public function test_each_network_is_turned_on_separately_and_audited(): void
    {
        $this->as($this->owner)->patchJson('/api/v1/admin/features', ['instagram_visible' => true])->assertNotFound();

        $this->as($this->admin)->patchJson('/api/v1/admin/features', ['instagram_visible' => true])->assertOk()
            ->assertJsonPath('instagram_visible', true)
            ->assertJsonPath('facebook_visible', false);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'features.instagram']);

        $this->assertTrue(PlatformSetting::socialVisible('instagram', $this->owner));
        $this->assertFalse(PlatformSetting::socialVisible('facebook', $this->owner));

        $this->as($this->admin)->patchJson('/api/v1/admin/features', ['facebook_visible' => true, 'instagram_visible' => false])->assertOk();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'features.facebook']);
        $this->assertFalse(PlatformSetting::socialVisible('instagram', $this->owner));
        $this->assertTrue(PlatformSetting::socialVisible('facebook', $this->owner));
    }
}
