<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Authentification API via Sanctum (tokens)
 *
 * POST /api/login    → retourne un token Sanctum
 * POST /api/logout   → révoque le token courant
 * GET  /api/me       → utilisateur connecté
 */
class AuthController extends Controller
{
    public function __construct(
        private readonly \App\Services\SecurityService $securityService,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email'       => 'required|email',
            'password'    => 'required|string',
            'device_name' => 'nullable|string|max:100',
            'code'        => 'nullable|string|size:6', // code 2FA, requis si activé
        ]);

        // Même protection anti-force-brute que la connexion web (IP + email + verrou).
        $canAttempt = $this->securityService->canAttemptLogin($request->email);
        if (!$canAttempt['allowed']) {
            return response()->json(['message' => $canAttempt['message']], 429);
        }

        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            $this->securityService->recordFailedLogin($request->email, 'invalid_password');
            throw ValidationException::withMessages([
                'email' => ['Email ou mot de passe incorrect.'],
            ]);
        }

        if (!$user->is_active) {
            $this->securityService->recordFailedLogin($request->email, 'account_disabled');
            return response()->json(['message' => 'Compte désactivé.'], 403);
        }

        // 2FA activée : le mot de passe seul ne suffit pas, comme sur le web.
        if ($user->two_factor_enabled && $user->two_factor_secret) {
            if (!$request->filled('code')) {
                return response()->json([
                    'message'             => 'Code de double authentification requis.',
                    'two_factor_required' => true,
                ], 401);
            }
            if (!$user->verifyTwoFactorCode($request->code)) {
                $this->securityService->recordFailedLogin($request->email, 'invalid_2fa_code');
                throw ValidationException::withMessages(['code' => ['Code de double authentification incorrect.']]);
            }
        }

        // Révoquer les anciens tokens du même device si fourni
        $deviceName = $request->input('device_name', 'api');
        $user->tokens()->where('name', $deviceName)->delete();

        $token = $user->createToken($deviceName, ['*']);

        return response()->json([
            'token'      => $token->plainTextToken,
            'token_type' => 'Bearer',
            'user'       => [
                'id'    => $user->id,
                'name'  => $user->name,
                'email' => $user->email,
                'roles' => $user->getRoleNames(),
                'shop'  => $user->shop?->only(['id', 'name']),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Déconnecté.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('shop');
        return response()->json([
            'id'    => $user->id,
            'name'  => $user->name,
            'email' => $user->email,
            'roles' => $user->getRoleNames(),
            'shop'  => $user->shop?->only(['id', 'name']),
        ]);
    }
}
