<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

final class InvoiceNotPayableException extends BusinessRuleException
{
    public function __construct(string $message = "Cette facture ne peut pas être payée ici : elle appartient à un autre revendeur, à une autre boutique, ou elle est annulée.")
    {
        parent::__construct($message);
    }
}
