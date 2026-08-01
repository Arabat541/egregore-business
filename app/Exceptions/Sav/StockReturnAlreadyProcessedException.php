<?php

declare(strict_types=1);

namespace App\Exceptions\Sav;

use App\Exceptions\InvalidStateException;

final class StockReturnAlreadyProcessedException extends InvalidStateException
{
    public function __construct(string $message = 'Le retour en stock a déjà été effectué pour ce ticket.')
    {
        parent::__construct($message);
    }
}
