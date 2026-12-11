<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages de consultation : aucun écran n'envoie de liste dans l'adresse
 * (`?search[]=x`). Une telle adresse est fabriquée à la main : 400 au lieu
 * d'une erreur 500 au fond d'un contrôleur qui attend du texte.
 */
class RejectArrayQuery
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            foreach ($request->query() as $value) {
                if (is_array($value)) {
                    abort(400, 'Requête invalide.');
                }
            }
        }

        return $next($request);
    }
}
