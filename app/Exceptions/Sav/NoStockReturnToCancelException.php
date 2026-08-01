<?php

declare(strict_types=1);

namespace App\Exceptions\Sav;

use App\Exceptions\InvalidStateException;

final class NoStockReturnToCancelException extends InvalidStateException
{
    public function __construct(string $message = 'Aucun retour en stock à annuler.')
    {
        parent::__construct($message);
    }
}
