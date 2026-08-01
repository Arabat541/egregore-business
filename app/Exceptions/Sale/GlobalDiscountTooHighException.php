<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\BusinessRuleException;

final class GlobalDiscountTooHighException extends BusinessRuleException
{
    public function __construct(string $message = 'La remise globale ne peut pas être supérieure ou égale au montant total des articles.')
    {
        parent::__construct($message);
    }
}
