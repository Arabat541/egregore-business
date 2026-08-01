<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Une opération d'encaissement est demandée alors qu'aucune caisse n'est ouverte
 * pour l'utilisateur courant.
 */
final class CashRegisterClosedException extends InvalidStateException
{
    public function __construct(string $message = 'Aucune caisse ouverte.')
    {
        parent::__construct($message);
    }
}
