<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\TwoFactor;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Login em dois fatores: ligar com o app, login em duas etapas, códigos de recuperação, desligar e a área admin. */
class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00'));
        $company = Company::create(['name' => 'Loja 2FA', 'slug' => 'loja-2fa', 'plan' => Company::PLAN_PRO]);
        $company->setting()->create(['default_failure_rate' => 10, 'default_markup' => 0, 'minimum_order_price' => 0]);
        $this->user = User::factory()->create(['company_id' => $company->id, 'role' => User::ROLE_OWNER, 'email' => 'dona@loja.test', 'password' => 'Senha@123']);
        $this->token = $this->user->createToken('api')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(?string $token)
    {
        $this->app['auth']->forgetGuards();
        // Depois de uma chamada com token o padrão vira o sanctum, e o login (Auth::attempt) precisa do "web"
        $this->app['auth']->setDefaultDriver('web');
        // O login pela senha deixa a pessoa na sessão do teste: limpa pra cada chamada valer só pelo token
        $this->flushSession();
        $this->app['session']->flush();

        return $token ? $this->withToken($token) : $this->withoutToken();
    }

    /** Código do app neste instante (passo de 30 s; avança o relógio para não repetir um código já usado). */
    private function codeNow(string $secret, int $advanceSteps = 0): string
    {
        if ($advanceSteps) {
            Carbon::setTestNow(now()->addSeconds(30 * $advanceSteps));
        }

        return app(TwoFactor::class)->codeAt(str_replace(' ', '', $secret), intdiv(now()->getTimestamp(), TwoFactor::PERIOD));
    }

    public function test_totp_matches_the_rfc_reference(): void
    {
        // RFC 6238, apêndice B: segredo "12345678901234567890" (base32 abaixo), T = 59 s → 94287082 (8 dígitos) → 287082
        $this->assertSame('287082', app(TwoFactor::class)->codeAt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(59, 30)));
        $this->assertSame('081804', app(TwoFactor::class)->codeAt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(1111111109, 30)));
    }

    public function test_enable_login_in_two_steps_recovery_and_disable(): void
    {
        $other = $this->user->createToken('api')->plainTextToken;
        $this->as($this->token)->getJson('/api/v1/two-factor')->assertOk()->assertJsonPath('enabled', false);

        $setup = $this->as($this->token)->postJson('/api/v1/two-factor/setup')->assertOk();
        $secret = $setup->json('secret');
        $this->assertStringStartsWith('data:image/png;base64,', $setup->json('qr'));
        // Ainda não vale até confirmar: o login continua só com a senha
        $this->as(null)->postJson('/api/v1/login', ['email' => 'dona@loja.test', 'password' => 'Senha@123'])->assertOk()->assertJsonStructure(['token']);

        $this->as($this->token)->postJson('/api/v1/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $codes = $this->as($this->token)->postJson('/api/v1/two-factor/confirm', ['code' => $this->codeNow($secret)])
            ->assertOk()->assertJsonPath('enabled', true)->json('recovery_codes');
        $this->assertCount(8, $codes);
        $this->assertTrue($this->user->fresh()->two_factor_enabled);
        // Outras sessões (entraram só com senha) caem; a atual continua
        $this->as($other)->getJson('/api/v1/me')->assertUnauthorized();
        $this->as($this->token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('two_factor_enabled', true)
            ->assertJsonMissingPath('two_factor_secret')->assertJsonMissingPath('two_factor_recovery_codes');

        // Login: senha certa → desafio, sem token
        $login = $this->as(null)->postJson('/api/v1/login', ['email' => 'dona@loja.test', 'password' => 'Senha@123'])
            ->assertOk()->assertJsonPath('two_factor_required', true)->assertJsonMissingPath('token');
        $challenge = $login->json('challenge');
        $this->as(null)->postJson('/api/v1/login/2fa', ['challenge' => $challenge, 'code' => '123456'])->assertStatus(422);
        $ok = $this->as(null)->postJson('/api/v1/login/2fa', ['challenge' => $challenge, 'code' => $this->codeNow($secret, 1)])
            ->assertOk()->assertJsonStructure(['token', 'user']);
        $this->as($ok->json('token'))->getJson('/api/v1/me')->assertOk();
        // O desafio vale uma vez; o mesmo código também não vale de novo
        $this->as(null)->postJson('/api/v1/login/2fa', ['challenge' => $challenge, 'code' => $this->codeNow($secret)])->assertStatus(419);

        // Código de recuperação: vale uma vez
        $challenge2 = $this->as(null)->postJson('/api/v1/login', ['email' => 'dona@loja.test', 'password' => 'Senha@123'])->json('challenge');
        $this->as(null)->postJson('/api/v1/login/2fa', ['challenge' => $challenge2, 'recovery_code' => $codes[0]])
            ->assertOk()->assertJsonPath('recovery_codes_left', 7);
        $challenge3 = $this->as(null)->postJson('/api/v1/login', ['email' => 'dona@loja.test', 'password' => 'Senha@123'])->json('challenge');
        $this->as(null)->postJson('/api/v1/login/2fa', ['challenge' => $challenge3, 'recovery_code' => $codes[0]])->assertStatus(422);

        // Tentativas demais no mesmo desafio: precisa entrar com a senha de novo
        for ($i = 0; $i < 4; $i++) {
            $this->as(null)->postJson('/api/v1/login/2fa', ['challenge' => $challenge3, 'code' => '111111']);
        }
        $this->as(null)->postJson('/api/v1/login/2fa', ['challenge' => $challenge3, 'code' => $this->codeNow($secret, 1)])->assertStatus(419);

        // Desafio expira em 5 minutos
        $challenge4 = $this->as(null)->postJson('/api/v1/login', ['email' => 'dona@loja.test', 'password' => 'Senha@123'])->json('challenge');
        Carbon::setTestNow(now()->addMinutes(6));
        $this->as(null)->postJson('/api/v1/login/2fa', ['challenge' => $challenge4, 'code' => $this->codeNow($secret)])->assertStatus(419);

        // Novos códigos de recuperação (pede senha e código)
        $this->as($this->token)->postJson('/api/v1/two-factor/recovery-codes', ['password' => 'errada', 'code' => $this->codeNow($secret, 1)])->assertStatus(422);
        $newCodes = $this->as($this->token)->postJson('/api/v1/two-factor/recovery-codes', ['password' => 'Senha@123', 'code' => $this->codeNow($secret, 1)])
            ->assertOk()->json('recovery_codes');
        $this->assertNotContains($codes[1], $newCodes);

        // Desligar: senha + código de recuperação também serve
        $this->as($this->token)->deleteJson('/api/v1/two-factor', ['password' => 'Senha@123', 'code' => $newCodes[0]])->assertOk()->assertJsonPath('enabled', false);
        $this->assertNull($this->user->fresh()->two_factor_secret);
        $this->as(null)->postJson('/api/v1/login', ['email' => 'dona@loja.test', 'password' => 'Senha@123'])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_platform_admin_needs_two_factor_and_support_can_reset(): void
    {
        config(['services.platform.require_2fa' => true, 'services.platform.admin_emails' => ['admin@plataforma.test', 'outro@plataforma.test']]);
        $admin = User::factory()->create(['company_id' => null, 'role' => User::ROLE_OWNER, 'email' => 'admin@plataforma.test', 'password' => 'Senha@123']);
        $adminToken = $admin->createToken('api')->plainTextToken;

        $this->as($adminToken)->getJson('/api/v1/admin/users')->assertForbidden()->assertJsonPath('code', 'two_factor_required');
        $this->as($adminToken)->getJson('/api/v1/two-factor')->assertOk()->assertJsonPath('required', true);

        $secret = $this->as($adminToken)->postJson('/api/v1/two-factor/setup')->json('secret');
        $codes = $this->as($adminToken)->postJson('/api/v1/two-factor/confirm', ['code' => $this->codeNow($secret)])->json('recovery_codes');
        $this->as($adminToken)->getJson('/api/v1/admin/users')->assertOk();
        // Admin não desliga o próprio 2FA
        $this->as($adminToken)->deleteJson('/api/v1/two-factor', ['password' => 'Senha@123', 'code' => $codes[0]])->assertStatus(422);

        // Lojista perdeu o celular: o suporte reseta (fica na auditoria) e as sessões dela caem
        $tf = app(TwoFactor::class);
        $this->user->forceFill(['two_factor_secret' => $tf->newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->as($adminToken)->postJson("/api/v1/admin/users/{$this->user->id}/two-factor/reset")->assertOk();
        $this->assertFalse($this->user->fresh()->two_factor_enabled);
        $this->as($this->token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'user.two_factor_reset', 'target_user_id' => $this->user->id]);
        // Não reseta o próprio
        $this->as($adminToken)->postJson("/api/v1/admin/users/{$admin->id}/two-factor/reset")->assertStatus(422);
    }
}
