<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Le montant à crédit demandé dépasse le crédit disponible d'un revendeur.
 */
final class InsufficientCreditException extends BusinessRuleException
{
    public static function forReseller(float $requested, float $available): self
    {
        return new self(sprintf(
            'Crédit insuffisant pour ce revendeur. Disponible : %s FCFA (demandé : %s FCFA).',
            number_format($available, 0, ',', ' '),
            number_format($requested, 0, ',', ' ')
        ));
    }
}
