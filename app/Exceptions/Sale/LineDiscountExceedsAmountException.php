<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\BusinessRuleException;

final class LineDiscountExceedsAmountException extends BusinessRuleException
{
    public static function forProduct(string $productName, float $lineTotal): self
    {
        return new self(sprintf(
            'La remise sur %s dépasse le montant de la ligne (%s FCFA).',
            $productName,
            number_format($lineTotal, 0, ',', ' ')
        ));
    }
}
