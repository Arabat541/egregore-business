<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

final class EmptyPaymentException extends BusinessRuleException
{
    public function __construct(string $message = 'Veuillez entrer un montant ou sélectionner des produits à retourner.')
    {
        parent::__construct($message);
    }
}
