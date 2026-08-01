<?php

declare(strict_types=1);

namespace App\Exceptions\Expense;

use App\Exceptions\InvalidStateException;

final class ExpenseNotPendingException extends InvalidStateException
{
    public function __construct(string $message = 'Cette dépense a déjà été traitée.')
    {
        parent::__construct($message);
    }
}
