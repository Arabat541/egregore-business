<?php

declare(strict_types=1);

namespace App\Exceptions\OnlineOrder;

use App\Exceptions\BusinessRuleException;
use App\Models\OnlineOrder;

final class OrderQuantityLimitException extends BusinessRuleException
{
    public static function forProduct(string $productName): self
    {
        return new self(self::message($productName));
    }

    public static function message(string $productName): string
    {
        return 'Maximum ' . OnlineOrder::MAX_QTY_PER_PRODUCT . " pièces de « {$productName} » par commande en ligne. Pour une plus grande quantité, contactez la boutique.";
    }
}
