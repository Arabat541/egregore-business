<?php

declare(strict_types=1);

namespace App\Exceptions\Sav;

use App\Exceptions\BusinessRuleException;

final class CrossShopReferenceException extends BusinessRuleException
{
    public static function forSale(): self
    {
        return new self("Cette vente n'appartient pas à votre boutique.");
    }

    public static function forRepair(): self
    {
        return new self("Cette réparation n'appartient pas à votre boutique.");
    }
}
