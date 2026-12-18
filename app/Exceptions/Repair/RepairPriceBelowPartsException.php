<?php

declare(strict_types=1);

namespace App\Exceptions\Repair;

use App\Exceptions\BusinessRuleException;

/** Le prix total d'une réparation doit couvrir ses pièces : sinon le CA compte plus que ce que le client paie. */
final class RepairPriceBelowPartsException extends BusinessRuleException
{
    public static function create(float $partsCost): self
    {
        return new self('Le prix total ne couvre pas les pièces ('
            . number_format($partsCost, 0, ',', ' ') . ' F). Augmentez le prix total ou retirez des pièces.');
    }
}
