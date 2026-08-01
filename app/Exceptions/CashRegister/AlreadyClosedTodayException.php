<?php

declare(strict_types=1);

namespace App\Exceptions\CashRegister;

use App\Exceptions\InvalidStateException;

final class AlreadyClosedTodayException extends InvalidStateException
{
    public function __construct(string $message = 'Une caisse a déjà été fermée aujourd\'hui. Vous ne pouvez pas en ouvrir une nouvelle.')
    {
        parent::__construct($message);
    }
}
