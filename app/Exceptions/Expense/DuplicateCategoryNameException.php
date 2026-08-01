<?php

declare(strict_types=1);

namespace App\Exceptions\Expense;

use App\Exceptions\BusinessRuleException;

final class DuplicateCategoryNameException extends BusinessRuleException
{
    public function __construct(string $message = 'Cette catégorie existe déjà.')
    {
        parent::__construct($message);
    }
}
