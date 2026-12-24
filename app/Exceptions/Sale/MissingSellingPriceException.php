<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\BusinessRuleException;

final class MissingSellingPriceException extends BusinessRuleException
{
    public static function forProduct(string $productName): self
    {
        return new self(
            "⚠️ Le produit '{$productName}' n'a pas de prix de vente défini. Veuillez contacter l'administrateur pour définir ce prix avant de le vendre."
        );
    }
}
