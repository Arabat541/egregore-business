<?php

declare(strict_types=1);

namespace App\Exceptions\Repair;

use App\Exceptions\InvalidStateException;

final class RepairNotCancellableException extends InvalidStateException
{
    public function __construct(string $message = 'Cette réparation ne peut pas être annulée : elle est déjà livrée ou annulée.')
    {
        parent::__construct($message);
    }
}
