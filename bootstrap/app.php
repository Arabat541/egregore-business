<?php

use App\Exceptions\HasHttpStatus;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Limiter la confiance aux proxies déclarés explicitement en env.
        // Ne jamais utiliser '*' en production : cela permet de forger
        // X-Forwarded-For et de contourner le système anti-brute-force.
        // Exemple : TRUSTED_PROXIES=10.0.0.1,192.168.1.0/24
        $trustedProxies = env('TRUSTED_PROXIES', '');
        if ($trustedProxies !== '') {
            $middleware->trustProxies(at: $trustedProxies);
        }

        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'security' => \App\Http\Middleware\SecurityMiddleware::class,
            'shop.scope' => \App\Http\Middleware\ShopScope::class,
            'cash.open' => \App\Http\Middleware\RequireOpenCashRegister::class,
        ]);

        $middleware->appendToGroup('web', [
            \App\Http\Middleware\SecurityMiddleware::class,
            \App\Http\Middleware\ShopScope::class,
            \App\Http\Middleware\RejectArrayQuery::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // URL et méthode HTTP dans chaque erreur loguée, pour retrouver la page
        // en cause. Rien en console (cron). Jamais de donnée sensible : url() exclut
        // la query string (?q= peut contenir un nom ou un téléphone de client), et
        // les liens à jeton secret sont logués sous leur forme générique (/acces/{token}).
        $exceptions->context(function (): array {
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                return [];
            }
            $route = request()->route();

            return [
                'method' => request()->method(),
                'url' => $route?->hasParameter('token') ? url($route->uri()) : request()->url(),
            ];
        });

        // Date illisible dans les filtres d'une page (?start_date=abc, adresse modifiée
        // à la main) : la page repart sans filtres au lieu d'une erreur 500. Elle peut
        // être levée dans un contrôleur ou dans une vue (alors enveloppée).
        $invalidDate = static fn (Throwable $e): bool => $e instanceof InvalidFormatException
            || $e->getPrevious() instanceof InvalidFormatException;

        $exceptions->reportable(function (Throwable $e) use ($invalidDate) {
            if ($invalidDate($e)) {
                return false;
            }
        });

        $exceptions->render(function (Throwable $e, Request $request) use ($invalidDate) {
            if (!$invalidDate($e) || !$request->isMethodSafe()) {
                return null;
            }
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'Date invalide.'], 422);
            }

            return redirect()->to($request->url())->with('error', 'Date invalide dans les filtres : ils ont été réinitialisés.');
        });

        // Exceptions métier (App\Exceptions\*) : attendues dans le flux normal,
        // jamais des bugs — on ne les journalise pas comme des erreurs.
        $exceptions->reportable(function (HasHttpStatus $e): bool {
            return false;
        });

        // Rendu centralisé : JSON pour les requêtes API/AJAX, sinon retour au
        // formulaire précédent avec le message flash "error" — remplace les
        // blocs try/catch répétés dans chaque contrôleur pour ce type d'erreur.
        $exceptions->render(function (HasHttpStatus $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], $e->getStatusCode());
            }

            return back()->withInput()->with('error', $e->getMessage());
        });
    })
    ->create();
