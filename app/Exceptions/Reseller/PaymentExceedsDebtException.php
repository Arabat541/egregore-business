<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

final class PaymentExceedsDebtException extends BusinessRuleException
{
    public static function create(float $payment, float $debt): self
    {
        return new self(sprintf(
            'Le paiement (%s FCFA) dépasse la dette du revendeur (%s FCFA).',
            number_format($payment, 0, ',', ' '),
            number_format($debt, 0, ',', ' ')
        ));
    }
}
