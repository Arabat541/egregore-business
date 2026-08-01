<?php

declare(strict_types=1);

namespace App\Exceptions\Expense;

use App\Exceptions\BusinessRuleException;

final class CategoryInUseException extends BusinessRuleException
{
    public function __construct(string $message = 'Cette catégorie contient des dépenses et ne peut pas être supprimée.')
    {
        parent::__construct($message);
    }
}
