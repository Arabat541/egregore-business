<?php

declare(strict_types=1);

namespace App\Exceptions\Reseller;

use App\Exceptions\BusinessRuleException;

final class AtLeastOneDuplicateRequiredException extends BusinessRuleException
{
    public function __construct(string $message = 'Au moins un doublon est requis.')
    {
        parent::__construct($message);
    }
}
