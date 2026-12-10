<?php

declare(strict_types=1);

namespace App\Exceptions\StockTransfer;

use App\Exceptions\BusinessRuleException;

final class ReceivedQuantityExceedsShippedException extends BusinessRuleException
{
    public static function forProduct(string $productName, int $received, int $shipped): self
    {
        return new self("{$productName} : {$received} reçu(s) déclaré(s), mais seulement {$shipped} expédié(s).");
    }
}
