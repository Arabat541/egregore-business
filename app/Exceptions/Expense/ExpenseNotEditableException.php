<?php

declare(strict_types=1);

namespace App\Exceptions\Expense;

use App\Exceptions\InvalidStateException;

final class ExpenseNotEditableException extends InvalidStateException
{
    public function __construct(string $message = 'Cette dépense ne peut plus être modifiée.')
    {
        parent::__construct($message);
    }
}
