<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\BusinessRuleException;

final class EmptyPendingSaleException extends BusinessRuleException
{
    public function __construct(string $message = 'Impossible de valider une vente sans articles.')
    {
        parent::__construct($message);
    }
}
