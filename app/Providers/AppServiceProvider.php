<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\RepairStatusChanged;
use App\Events\SaleCompleted;
use App\Listeners\CheckLowStockAfterSale;
use App\Listeners\NotifyRepairStatusChange;
use App\Models\Product;
use App\Models\Shop;
use App\Observers\ProductObserver;
use App\Observers\ShopObserver;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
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

        // Enregistrer les événements métier
        Event::listen(SaleCompleted::class, CheckLowStockAfterSale::class);
        Event::listen(RepairStatusChanged::class, NotifyRepairStatusChange::class);
    }
}
