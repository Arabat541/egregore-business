<?php

declare(strict_types=1);

namespace App\Exceptions\Repair;

use App\Exceptions\BusinessRuleException;

final class InvalidDeliveryPaymentException extends BusinessRuleException
{
    public static function mustPayRemaining(float $remaining): self
    {
        return new self('Le montant encaissé à la livraison doit être exactement le reste à payer : '
            . number_format($remaining, 0, ',', ' ') . ' F.');
    }

    public static function exceedsRemaining(float $remaining): self
    {
        return new self('Le montant encaissé dépasse le reste à payer ('
            . number_format($remaining, 0, ',', ' ') . ' F).');
    }
}
