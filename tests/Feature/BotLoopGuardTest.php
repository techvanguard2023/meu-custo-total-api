<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Models\WhatsappHandoff;
use App\Services\BotLoopGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Bot conversando com o robô de outra empresa: a conversa é pausada sozinha. */
class BotLoopGuardTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '5521999990000';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.bot.service_token' => 'chave-do-bot']);
        $this->freezeSecond();
        $this->owner = $this->store('jup');
    }

    private function store(string $session): User
    {
        $company = Company::create(['name' => $session, 'slug' => $session, 'plan' => Company::PLAN_PRO, 'whatsapp_session_name' => $session]);

        return User::factory()->create(['company_id' => $company->id, 'role' => User::ROLE_OWNER]);
    }

    /** Uma mensagem recebida: o n8n pergunta se a conversa está pausada. */
    private function message(string $phone = self::PHONE, string $session = 'jup'): bool
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer chave-do-bot', 'X-Bot-Session' => $session])
            ->getJson("/api/v1/whatsapp/handoffs/{$phone}")->assertOk()->json('paused');
    }

    /** Quantas mensagens o bot responde antes de parar (até $max), com $gap segundos entre elas. */
    private function answered(int $max, int $gap): int
    {
        for ($i = 0; $i < $max; $i++) {
            if ($this->message()) {
                return $i;
            }
            $this->travel($gap)->seconds();
        }

        return $max;
    }

    public function test_fast_robot_is_paused(): void
    {
        // Ritmo visto na conversa com a Claro: uma mensagem a cada 5 segundos
        $this->assertSame(11, $this->answered(40, 5));

        $handoff = WhatsappHandoff::sole();
        $this->assertSame($this->owner->company_id, $handoff->company_id);
        $this->assertSame(BotLoopGuard::REASON, $handoff->reason);
        $this->assertTrue($handoff->isPaused());
        $this->assertTrue($this->message());
    }

    public function test_slow_robot_is_paused(): void
    {
        $this->assertSame(39, $this->answered(60, 30));
    }

    public function test_normal_conversation_is_not_paused(): void
    {
        $this->assertSame(39, $this->answered(39, 50));
        $this->assertDatabaseCount('whatsapp_handoffs', 0);
    }

    public function test_photo_album_is_not_a_loop(): void
    {
        $this->assertSame(30, $this->answered(30, 0));
    }

    public function test_bot_comes_back_after_the_store_reactivates_it(): void
    {
        $this->answered(40, 5);
        Sanctum::actingAs($this->owner);
        $this->flushHeaders()->deleteJson('/api/v1/whatsapp/handoffs/'.self::PHONE)->assertOk();

        $this->assertFalse($this->message());
    }

    public function test_each_conversation_and_store_counts_alone(): void
    {
        $this->store('outra');
        for ($i = 0; $i < 11; $i++) {
            $this->message();
            $this->travel(5)->seconds();
        }

        $this->assertFalse($this->message('5521888880000'));
        $this->assertFalse($this->message(self::PHONE, 'outra'));
        $this->assertTrue($this->message());
    }

    public function test_looking_at_the_conversation_in_the_app_does_not_count(): void
    {
        Sanctum::actingAs($this->owner);
        $token = $this->owner->createToken('api')->plainTextToken;
        $this->app['auth']->forgetGuards();
        for ($i = 0; $i < 15; $i++) {
            $this->withToken($token)->getJson('/api/v1/whatsapp/handoffs/'.self::PHONE)->assertOk()->assertJsonPath('paused', false);
            $this->travel(5)->seconds();
        }
    }
}
