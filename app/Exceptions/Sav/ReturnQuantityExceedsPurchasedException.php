<?php

declare(strict_types=1);

namespace App\Exceptions\Sav;

use App\Exceptions\BusinessRuleException;

final class ReturnQuantityExceedsPurchasedException extends BusinessRuleException
{
    public static function create(int $returned, int $returnable, string $productName): self
    {
        return new self(
            "La quantité retournée ({$returned}) dépasse ce qui peut encore être retourné ({$returnable}) pour « {$productName} » : "
            . "quantité vendue ou posée sur ce dossier, moins les retours déjà faits."
        );
    }
}
