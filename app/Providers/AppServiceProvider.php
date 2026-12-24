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

        // PDF ~10× plus légers : n'embarque que les lettres utilisées de la police.
        config(['dompdf.options.enable_font_subsetting' => true]);

        // « Page X / Y » des PDF de la charte : le total n'est connu qu'à la fin du rendu.
        $this->app->extend('dompdf', function (\Dompdf\Dompdf $dompdf) {
            return $dompdf->setCallbacks([['event' => 'end_document', 'f' => function (int $page, int $pages, $canvas, $fonts) use ($dompdf) {
                if ($dompdf->getDom()->documentElement?->getAttribute('class') !== 'pdf-charte') {
                    return; // PDF hors charte
                }
                $font = $fonts->getFont('DejaVu Sans');
                $text = "Page {$page} / {$pages}";
                $x = $canvas->get_width() - 39.7 - $fonts->getTextWidth($text, $font, 5.25); // marge droite de 14 mm
                $canvas->text($x, $canvas->get_height() - 23, $text, $font, 5.25, [0.42, 0.46, 0.49]);
            }]]);
        });

        // Suivi de commande : 5 essais par minute sur UNE commande (deviner son téléphone),
        // et 30 par adresse IP — les réseaux mobiles mettent beaucoup de clients derrière
        // la même adresse, une limite par IP seule les bloquerait entre eux.
        RateLimiter::for('order-tracking', fn (Request $request) => [
            Limit::perMinute(5)->by('order:' . $request->ip() . '|' . mb_strtoupper(trim((string) $request->input('order_number')))),
            Limit::perMinute(30)->by('ip:' . $request->ip()),
        ]);

        // Enregistrer les observers
        Product::observe(ProductObserver::class);
        Shop::observe(ShopObserver::class);

        // Les écouteurs de app/Listeners sont découverts automatiquement par Laravel :
        // ne pas les déclarer ici en plus, ils tourneraient deux fois.
    }
}
