<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\BusinessRuleException;

/**
 * Un client particulier (sans compte revendeur à crédit) doit régler la
 * totalité de sa vente comptant.
 */
final class ReceivedAmountBelowTotalException extends BusinessRuleException
{
    public function __construct(string $message = 'Le montant reçu doit couvrir le total de la vente.')
    {
        parent::__construct($message);
    }
}
