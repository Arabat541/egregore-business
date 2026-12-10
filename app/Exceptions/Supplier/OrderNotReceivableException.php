<?php

declare(strict_types=1);

namespace App\Exceptions\Supplier;

use App\Exceptions\BusinessRuleException;

/**
 * Commande déjà réceptionnée ou annulée : la recevoir ajouterait le stock une seconde fois.
 */
final class OrderNotReceivableException extends BusinessRuleException
{
    public function __construct(string $message = 'Cette commande a déjà été réceptionnée ou est annulée.')
    {
        parent::__construct($message);
    }
}
