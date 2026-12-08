<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Comunicados: quais lojas viram, fecharam e clicaram (área admin → Comunicados). */
class AnnouncementViewsTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    public function test_tracks_seen_dismissed_and_clicked_per_store(): void
    {
        config(['services.platform.require_2fa' => false, 'services.platform.admin_emails' => ['admin@plataforma.test']]);
        $admin = User::factory()->create(['company_id' => null, 'role' => User::ROLE_OWNER, 'email' => 'admin@plataforma.test']);
        $adminToken = $admin->createToken('api')->plainTextToken;

        $pro = Company::create(['name' => 'Loja Pro', 'slug' => 'loja-pro-av', 'plan' => Company::PLAN_PRO]);
        $free = Company::create(['name' => 'Loja Free', 'slug' => 'loja-free-av', 'plan' => 'free']);
        Company::create(['name' => 'Loja Bloqueada', 'slug' => 'loja-bloq-av', 'plan' => 'free'])->forceFill(['blocked_at' => now()])->save();
        $owner = User::factory()->create(['company_id' => $pro->id, 'role' => User::ROLE_OWNER, 'name' => 'Dona Pro']);
        $seller = User::factory()->create(['company_id' => $pro->id, 'role' => User::ROLE_SALES]);
        $freeOwner = User::factory()->create(['company_id' => $free->id, 'role' => User::ROLE_OWNER]);
        $token = $owner->createToken('api')->plainTextToken;

        $all = DB::table('platform_announcements')->insertGetId(['title' => 'Para todas', 'level' => 'info', 'audience' => 'all', 'active' => true, 'link_url' => '/suporte', 'created_at' => now(), 'updated_at' => now()]);
        $onlyPro = DB::table('platform_announcements')->insertGetId(['title' => 'Só Pro', 'level' => 'info', 'audience' => 'pro', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        // Viu, viu de novo (outra pessoa), clicou e fechou: uma linha só, com quem viu primeiro
        $this->as($token)->postJson("/api/v1/announcements/{$all}/event", ['type' => 'seen'])->assertNoContent();
        $this->as($seller->createToken('api')->plainTextToken)->postJson("/api/v1/announcements/{$all}/event", ['type' => 'seen'])->assertNoContent();
        $this->as($token)->postJson("/api/v1/announcements/{$all}/event", ['type' => 'clicked'])->assertNoContent();
        $this->as($token)->postJson("/api/v1/announcements/{$all}/event", ['type' => 'dismissed'])->assertNoContent();
        $this->assertSame(1, DB::table('platform_announcement_views')->where('announcement_id', $all)->count());
        $this->as($token)->postJson("/api/v1/announcements/{$all}/event", ['type' => 'outro'])->assertStatus(422);

        // Loja Free não pode marcar o comunicado só do Pro
        $this->as($freeOwner->createToken('api')->plainTextToken)->postJson("/api/v1/announcements/{$onlyPro}/event", ['type' => 'seen'])->assertNoContent();
        $this->assertSame(0, DB::table('platform_announcement_views')->where('announcement_id', $onlyPro)->count());

        // "Entrar como" não conta
        $impersonation = User::factory()->create(['company_id' => $free->id, 'role' => User::ROLE_OWNER])->createToken('impersonation:'.$admin->id)->plainTextToken;
        $this->as($impersonation)->postJson("/api/v1/announcements/{$all}/event", ['type' => 'seen'])->assertNoContent();
        $this->assertSame(1, DB::table('platform_announcement_views')->where('announcement_id', $all)->count());

        $list = collect($this->as($adminToken)->getJson('/api/v1/admin/announcements')->assertOk()->json())->keyBy('id');
        $this->assertSame(['seen' => 1, 'dismissed' => 1, 'clicked' => 1, 'audience' => 2], $list[$all]['stats']);
        $this->assertSame(['seen' => 0, 'dismissed' => 0, 'clicked' => 0, 'audience' => 1], $list[$onlyPro]['stats']);

        $views = $this->as($adminToken)->getJson("/api/v1/admin/announcements/{$all}/views")->assertOk();
        $views->assertJsonPath('seen.0.name', 'Loja Pro')->assertJsonPath('seen.0.user_name', 'Dona Pro');
        $this->assertNotNull($views->json('seen.0.dismissed_at'));
        $this->assertSame(['Loja Free'], collect($views->json('not_seen'))->pluck('name')->all());

        // Loja comum não acessa a lista
        $this->as($token)->getJson("/api/v1/admin/announcements/{$all}/views")->assertNotFound();
    }

    public function test_dismissing_a_direct_message_marks_it_read(): void
    {
        $company = Company::create(['name' => 'Loja Msg', 'slug' => 'loja-msg-av', 'plan' => 'free']);
        $owner = User::factory()->create(['company_id' => $company->id, 'role' => User::ROLE_OWNER]);
        $id = DB::table('platform_announcements')->insertGetId(['company_id' => $company->id, 'title' => 'Oi', 'level' => 'info', 'audience' => 'all', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->as($owner->createToken('api')->plainTextToken)->postJson("/api/v1/announcements/{$id}/event", ['type' => 'dismissed'])->assertNoContent();
        $this->assertNotNull(DB::table('platform_announcements')->where('id', $id)->value('read_at'));
    }
}
