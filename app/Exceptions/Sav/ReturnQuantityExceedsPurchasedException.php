<?php

declare(strict_types=1);

namespace App\Exceptions\Sav;

use App\Exceptions\BusinessRuleException;

final class ReturnQuantityExceedsPurchasedException extends BusinessRuleException
{
    public static function create(int $returned, int $purchased, string $productName): self
    {
        return new self(
            "La quantité retournée ({$returned}) dépasse la quantité achetée ({$purchased}) pour « {$productName} »."
        );
    }
}
