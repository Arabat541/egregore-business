<?php

declare(strict_types=1);

namespace App\Exceptions\Repair;

use App\Exceptions\InvalidStateException;

final class RepairPartsLockedException extends InvalidStateException
{
    public function __construct(string $message = "Les pièces de cette réparation ne peuvent plus être modifiées : elle est réparée, prête, livrée ou annulée.")
    {
        parent::__construct($message);
    }
}
