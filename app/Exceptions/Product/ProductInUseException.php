<?php

declare(strict_types=1);

namespace App\Exceptions\Product;

use App\Exceptions\InvalidStateException;

final class ProductInUseException extends InvalidStateException
{
    public function __construct(string $message = 'Impossible de supprimer ce produit car il est lié à des ventes ou réparations.')
    {
        parent::__construct($message);
    }
}
