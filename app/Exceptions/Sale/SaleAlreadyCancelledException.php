<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\InvalidStateException;

final class SaleAlreadyCancelledException extends InvalidStateException
{
    public function __construct(string $message = 'Cette vente est déjà annulée.')
    {
        parent::__construct($message);
    }
}
