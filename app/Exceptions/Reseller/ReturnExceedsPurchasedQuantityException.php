<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

final class ReturnExceedsPurchasedQuantityException extends BusinessRuleException
{
    public static function create(int $returned, int $returnable, string $productName): self
    {
        return new self(
            "La quantité retournée ({$returned}) pour \"{$productName}\" dépasse ce qui peut encore être retourné ({$returnable}) : "
            . "quantité achetée par ce revendeur sur cette facture, moins les retours déjà faits."
        );
    }
}
