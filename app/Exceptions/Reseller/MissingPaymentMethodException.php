<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

final class MissingPaymentMethodException extends BusinessRuleException
{
    public function __construct(string $message = 'Veuillez sélectionner un mode de paiement pour le montant en espèces.')
    {
        parent::__construct($message);
    }
}
