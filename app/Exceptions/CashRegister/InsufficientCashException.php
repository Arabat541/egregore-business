<?php

declare(strict_types=1);

namespace App\Exceptions\CashRegister;

use App\Exceptions\BusinessRuleException;

final class InsufficientCashException extends BusinessRuleException
{
    public static function create(float $requested, float $available): self
    {
        return new self(sprintf(
            'Pas assez d\'espèces dans la caisse : %s F disponibles, %s F demandés.',
            number_format($available, 0, ',', ' '),
            number_format($requested, 0, ',', ' ')
        ));
    }
}
