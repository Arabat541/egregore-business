<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\BusinessRuleException;

final class PriceBelowMinimumException extends BusinessRuleException
{
    public static function forProduct(string $productName, float $price, float $minimumPrice): self
    {
        return new self(sprintf(
            'Le prix de vente de %s (%s FCFA) est inférieur au prix minimum (%s FCFA).',
            $productName,
            number_format($price, 0, ',', ' '),
            number_format($minimumPrice, 0, ',', ' ')
        ));
    }
}
