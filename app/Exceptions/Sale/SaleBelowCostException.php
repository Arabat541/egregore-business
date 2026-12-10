<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\BusinessRuleException;

/** Les remises font passer la vente sous le coût d'achat des articles. */
final class SaleBelowCostException extends BusinessRuleException
{
    /**
     * Seules les remises sont limitées : une vente au prix catalogue n'est
     * jamais bloquée, même si ce prix est sous le coût d'achat enregistré.
     *
     * @param float $total total de la vente, toutes remises déduites
     * @param float $gross total au prix catalogue, avant toute remise
     * @param float $cost  somme des prix d'achat × quantités
     */
    public static function assertCovers(float $total, float $gross, float $cost): void
    {
        $floor = min($cost, $gross);

        if ($total + 0.01 < $floor) {
            throw new self(sprintf(
                'Remise trop élevée : la vente (%s FCFA) passerait sous le coût d\'achat des articles (%s FCFA).',
                number_format($total, 0, ',', ' '),
                number_format($floor, 0, ',', ' ')
            ));
        }
    }
}
