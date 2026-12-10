<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\InvalidStateException;

final class LoyaltyBonusAlreadyPaidException extends InvalidStateException
{
    public function __construct(string $message = 'Le bonus a déjà été versé pour cette année.')
    {
        parent::__construct($message);
    }
}
