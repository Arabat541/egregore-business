<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

final class ReturnValueExceedsInvoiceException extends BusinessRuleException
{
    public static function create(float $returnValue, float $invoiceTotal): self
    {
        return new self(sprintf(
            'La valeur des retours (%s FCFA) dépasse le montant total de la facture (%s FCFA).',
            number_format($returnValue, 0, ',', ' '),
            number_format($invoiceTotal, 0, ',', ' ')
        ));
    }
}
