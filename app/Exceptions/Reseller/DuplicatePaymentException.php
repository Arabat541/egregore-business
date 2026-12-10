<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

/**
 * Même paiement (revendeur, caissière, montant) reçu deux fois en quelques
 * secondes : double clic ou formulaire renvoyé, pas un second encaissement.
 */
final class DuplicatePaymentException extends BusinessRuleException
{
    public function __construct(string $message = 'Ce paiement vient déjà d\'être enregistré. Vérifiez l\'historique avant de recommencer.')
    {
        parent::__construct($message);
    }
}
