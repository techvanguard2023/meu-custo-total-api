<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Foto de perfil: enviar, trocar (apaga a anterior), remover, validação e equipe (vendas também pode). */
class ProfileAvatarTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->company = Company::create(['name' => 'Loja Foto', 'slug' => 'loja-foto', 'plan' => Company::PLAN_PRO]);
        $this->company->setting()->create(['default_failure_rate' => 10, 'default_markup' => 0, 'minimum_order_price' => 0]);
    }

    private function user(string $role = User::ROLE_OWNER): User
    {
        return User::factory()->create(['company_id' => $this->company->id, 'role' => $role]);
    }

    public function test_envia_troca_e_remove_a_foto(): void
    {
        $user = $this->user();
        $this->actingAs($user, 'sanctum');

        $res = $this->postJson('/api/v1/profile/avatar', ['avatar' => UploadedFile::fake()->image('eu.jpg', 800, 600)])->assertOk();
        $first = $user->fresh()->avatar_path;
        $this->assertNotNull($first);
        Storage::disk('public')->assertExists($first);
        $this->assertNotNull($res->json('user.avatar_url'));
        $this->assertArrayNotHasKey('avatar_path', $res->json('user'));

        $this->postJson('/api/v1/profile/avatar', ['avatar' => UploadedFile::fake()->image('nova.png', 300, 300)])->assertOk();
        $second = $user->fresh()->avatar_path;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('avatar_url', Storage::disk('public')->url($second));

        $this->deleteJson('/api/v1/profile/avatar')->assertOk()->assertJsonPath('user.avatar_url', null);
        $this->assertNull($user->fresh()->avatar_path);
        Storage::disk('public')->assertMissing($second);
    }

    public function test_recusa_arquivo_que_nao_e_imagem(): void
    {
        $this->actingAs($this->user(), 'sanctum');

        $this->postJson('/api/v1/profile/avatar', ['avatar' => UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('avatar');
    }

    public function test_vendas_e_producao_tambem_trocam_a_propria_foto(): void
    {
        foreach ([User::ROLE_SALES, User::ROLE_PRODUCTION] as $role) {
            $user = $this->user($role);
            $this->actingAs($user, 'sanctum');
            $this->app['auth']->forgetGuards();
            $this->actingAs($user, 'sanctum');

            $this->postJson('/api/v1/profile/avatar', ['avatar' => UploadedFile::fake()->image('eu.jpg')])->assertOk();
            $this->assertNotNull($user->fresh()->avatar_path);
        }
    }

    public function test_remover_da_equipe_apaga_a_foto(): void
    {
        $owner = $this->user();
        $member = $this->user(User::ROLE_SALES);
        $member->forceFill(['avatar_path' => UploadedFile::fake()->image('m.jpg')->store('avatars', 'public')])->save();
        $path = $member->avatar_path;

        $this->actingAs($owner, 'sanctum');
        $this->deleteJson("/api/v1/team/{$member->id}")->assertOk();

        Storage::disk('public')->assertMissing($path);
    }
}
