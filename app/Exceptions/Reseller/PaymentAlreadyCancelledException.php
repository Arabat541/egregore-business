<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\InvalidStateException;

final class PaymentAlreadyCancelledException extends InvalidStateException
{
    public function __construct(string $message = 'Ce paiement est déjà annulé.')
    {
        parent::__construct($message);
    }
}
