<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

final class PaymentExceedsInvoiceException extends BusinessRuleException
{
    public static function create(float $payment, float $amountDue): self
    {
        return new self(sprintf(
            'Le paiement (%s FCFA) dépasse le restant dû de la facture (%s FCFA).',
            number_format($payment, 0, ',', ' '),
            number_format($amountDue, 0, ',', ' ')
        ));
    }
}
