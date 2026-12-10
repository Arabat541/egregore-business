<?php

declare(strict_types=1);

namespace App\Exceptions\Repair;

use App\Exceptions\InvalidStateException;

final class RepairAlreadyPaidException extends InvalidStateException
{
    public function __construct(string $message = 'Cette réparation a déjà été payée.')
    {
        parent::__construct($message);
    }
}
