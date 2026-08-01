<?php

declare(strict_types=1);

namespace App\Exceptions\Supplier;

use App\Exceptions\BusinessRuleException;

final class ProductNotInShopException extends BusinessRuleException
{
    public static function forProduct(string $productName): self
    {
        return new self("Le produit '{$productName}' n'appartient pas à la boutique sélectionnée.");
    }
}
