<?php

declare(strict_types=1);

namespace App\Exceptions\Inventory;

use App\Exceptions\InvalidStateException;

final class InventoryNotValidatableException extends InvalidStateException
{
    public function __construct(string $message = 'Cet inventaire a déjà été validé ou annulé.')
    {
        parent::__construct($message);
    }
}
