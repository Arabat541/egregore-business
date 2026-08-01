<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Une donnée ou une action ne respecte pas une règle métier
 * (ex : stock insuffisant, crédit dépassé) — HTTP 422 par défaut.
 */
abstract class BusinessRuleException extends \DomainException implements HasHttpStatus
{
    public function __construct(string $message, private readonly int $statusCode = 422)
    {
        parent::__construct($message);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
