<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\InvalidStateException;

/** Un bonus imputé sur la dette ne peut pas dépasser cette dette : l'excédent serait perdu. */
final class LoyaltyBonusExceedsDebtException extends InvalidStateException
{
    public static function create(float $bonus, float $debt): self
    {
        return new self(sprintf(
            'Le bonus de %s F dépasse la dette actuelle de %s F : versez-le en espèces, Mobile Money ou virement.',
            number_format($bonus, 0, ',', ' '),
            number_format($debt, 0, ',', ' '),
        ));
    }
}
