<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\BusinessRuleException;

final class MissingResellerPriceException extends BusinessRuleException
{
    public static function forProduct(string $productName): self
    {
        return new self(
            "⚠️ Le produit '{$productName}' n'a pas de prix réparateur défini. Veuillez contacter l'administrateur pour définir ce prix avant de vendre à un réparateur."
        );
    }
}
