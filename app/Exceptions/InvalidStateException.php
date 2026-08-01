<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * L'action demandée est incompatible avec l'état actuel de la ressource
 * (ex : vente déjà annulée, caisse fermée) — HTTP 409 par défaut.
 */
abstract class InvalidStateException extends \LogicException implements HasHttpStatus
{
    public function __construct(string $message, private readonly int $statusCode = 409)
    {
        parent::__construct($message);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
