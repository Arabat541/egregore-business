<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\InvalidStateException;

final class SaleCannotBeModifiedException extends InvalidStateException
{
    public function __construct(string $message = 'Une vente annulée ne peut pas être modifiée.')
    {
        parent::__construct($message);
    }
}
