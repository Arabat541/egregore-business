<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\InvalidStateException;

final class PendingSaleNotEditableException extends InvalidStateException
{
    public function __construct(string $message = 'Cette vente a déjà été validée ou annulée.')
    {
        parent::__construct($message);
    }
}
