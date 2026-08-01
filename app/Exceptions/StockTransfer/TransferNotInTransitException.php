<?php

declare(strict_types=1);

namespace App\Exceptions\StockTransfer;

use App\Exceptions\InvalidStateException;

final class TransferNotInTransitException extends InvalidStateException
{
    public function __construct(string $message = "Ce transfert n'est pas en transit.")
    {
        parent::__construct($message);
    }
}
