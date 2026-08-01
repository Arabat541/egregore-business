<?php

declare(strict_types=1);

namespace App\Exceptions\StockTransfer;

use App\Exceptions\InvalidStateException;

final class TransferCannotBeShippedException extends InvalidStateException
{
    public function __construct(string $message = 'Ce transfert ne peut plus être expédié.')
    {
        parent::__construct($message);
    }
}
