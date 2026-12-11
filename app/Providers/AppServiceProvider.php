<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Product;
use App\Models\Shop;
use App\Observers\ProductObserver;
use App\Observers\ShopObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Pagination Bootstrap 5
        Paginator::useBootstrapFive();

        // Suivi de commande : 5 essais par minute sur UNE commande (deviner son téléphone),
        // et 30 par adresse IP — les réseaux mobiles mettent beaucoup de clients derrière
        // la même adresse, une limite par IP seule les bloquerait entre eux.
        RateLimiter::for('order-tracking', fn (Request $request) => [
            Limit::perMinute(5)->by('order:' . $request->ip() . '|' . mb_strtoupper(trim((string) $request->input('order_number')))),
            Limit::perMinute(30)->by('ip:' . $request->ip()),
        ]);

        // API : un jeton n'est valable que si son propriétaire est encore actif
        // et non verrouillé — un compte désactivé perd l'accès immédiatement,
        // y compris avec les jetons émis avant (le web le fait via SecurityMiddleware).
        \Laravel\Sanctum\Sanctum::authenticateAccessTokensUsing(
            fn ($token, bool $isValid): bool => $isValid
                && $token->tokenable?->is_active
                && !($token->tokenable->locked_until && $token->tokenable->locked_until > now())
        );

        // Enregistrer les observers
        Product::observe(ProductObserver::class);
        Shop::observe(ShopObserver::class);

        // Les écouteurs de app/Listeners sont découverts automatiquement par Laravel :
        // ne pas les déclarer ici en plus, ils tourneraient deux fois.
    }
}
