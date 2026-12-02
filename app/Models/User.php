<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Background;
use Database\Factories\UserFactory;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'phone', 'password', 'company_id'])]
#[Hidden(['password', 'remember_token', 'terms_accepted_ip', 'feedback_state', 'two_factor_secret', 'two_factor_recovery_codes', 'avatar_path'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Vai junto no JSON do usuário: o frontend mostra as configurações técnicas só pra quem é da plataforma,
     * e pede o aceite dos termos quando a versão aceita não é a vigente. A foto de perfil vai como URL pronta.
     */
    protected $appends = ['is_platform_admin', 'needs_terms_acceptance', 'two_factor_enabled', 'avatar_url'];

    /** Perfis da equipe: o dono vê e faz tudo; vendas e produção têm acesso parcial (ver App\Services\TeamAccess). */
    public const ROLE_OWNER = 'owner';
    public const ROLE_SALES = 'sales';
    public const ROLE_PRODUCTION = 'production';

    public const ROLES = [self::ROLE_OWNER, self::ROLE_SALES, self::ROLE_PRODUCTION];

    /** Senha forte (cadastro e convite) — mesmas regras de src/lib/passwordRules.ts no frontend. */
    public const STRONG_PASSWORD = ['required', 'string', 'min:8', 'regex:/\p{Ll}/u', 'regex:/\p{Lu}/u', 'regex:/\p{N}/u', 'regex:/[^\p{L}\p{N}\s]/u'];

    public const STRONG_PASSWORD_MESSAGES = [
        'password.min' => 'A senha deve ter pelo menos 8 caracteres.',
        'password.regex' => 'A senha precisa ter letra minúscula, letra maiúscula, número e caractere especial.',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * E-mail de "esqueci a senha" em segundo plano (fila, ou logo depois da resposta): o SMTP lento não segura
     * a tela e o tempo de resposta não denuncia se o e-mail existe. A mensagem em português está no AppServiceProvider.
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $userId = $this->id;
        Background::run(static fn () => User::find($userId)?->notify(new ResetPassword($token)));
    }

    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    /** Custos, lucro e margens: só o dono. */
    public function seesCosts(): bool
    {
        return $this->isOwner();
    }

    /** Preços e valores de venda: dono e vendas (a produção trabalha sem valores). */
    public function seesPrices(): bool
    {
        return $this->role !== self::ROLE_PRODUCTION;
    }

    /**
     * Plano rebaixado com mais gente do que comporta: os donos continuam entrando, e da equipe só os
     * mais antigos cabem no limite. Os outros ficam parados até o dono subir o plano ou remover alguém.
     */
    public function isBlockedByPlanLimit(): bool
    {
        if ($this->isOwner() || ! $this->company) {
            return false;
        }

        $owners = $this->company->users()->where('role', self::ROLE_OWNER)->count();
        $staffSlots = max(0, $this->company->userLimit() - $owners);

        return ! $this->company->users()
            ->where('role', '!=', self::ROLE_OWNER)
            ->orderBy('id')
            ->limit($staffSlots)
            ->pluck('id')
            ->contains($this->id);
    }

    /** Conta da equipe da plataforma (PLATFORM_ADMIN_EMAILS) — não é o dono da empresa. */
    public function isPlatformAdmin(): bool
    {
        return in_array(strtolower((string) $this->email), config('services.platform.admin_emails', []), true);
    }

    /** Foto de perfil (Perfil → foto): URL pública, ou null para o app mostrar as iniciais. */
    protected function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->avatar_path) : null;
    }

    protected function getIsPlatformAdminAttribute(): bool
    {
        return $this->isPlatformAdmin();
    }

    /** Login em dois fatores ligado (ver App\Services\TwoFactor). */
    protected function getTwoFactorEnabledAttribute(): bool
    {
        return \App\Services\TwoFactor::enabled($this);
    }

    protected function getNeedsTermsAcceptanceAttribute(): bool
    {
        return $this->terms_version !== config('legal.terms_version');
    }

    /** Registra o aceite da versão vigente dos Termos de Uso e da Política de Privacidade. */
    public function acceptTerms(?string $ip): void
    {
        $this->forceFill([
            'terms_accepted_at' => now(),
            'terms_version' => config('legal.terms_version'),
            'terms_accepted_ip' => $ip,
        ])->save();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'invited_at' => 'datetime',
            'invitation_accepted_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'feedback_state' => 'array',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
