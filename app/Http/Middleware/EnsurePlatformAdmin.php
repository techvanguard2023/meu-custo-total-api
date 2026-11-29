<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Área admin da plataforma: só as contas de PLATFORM_ADMIN_EMAILS. Pros outros, a rota "não existe". */
class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isPlatformAdmin(), 404);

        // Login em dois fatores obrigatório para a área admin (desliga com PLATFORM_ADMIN_REQUIRE_2FA=false)
        if (config('services.platform.require_2fa', true) && ! \App\Services\TwoFactor::enabled($request->user())) {
            return response()->json([
                'message' => 'Ligue o login em dois fatores em Perfil → Segurança para usar a área admin.',
                'code' => 'two_factor_required',
            ], 403);
        }

        return $next($request);
    }
}
