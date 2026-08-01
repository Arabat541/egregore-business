<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

final class ReturnExceedsPurchasedQuantityException extends BusinessRuleException
{
    public static function create(int $returned, int $purchased, string $productName): self
    {
        return new self(
            "La quantité retournée ({$returned}) pour \"{$productName}\" dépasse la quantité achetée ({$purchased})."
        );
    }
}
