<?php

declare(strict_types=1);

namespace App\Exceptions\Product;

use App\Exceptions\InvalidStateException;

/** Supprimer un produit qui a encore du stock ferait disparaître ce stock sans mouvement tracé. */
final class ProductHasStockException extends InvalidStateException
{
    public static function forQuantity(int $quantity): self
    {
        return new self("Impossible de supprimer ce produit : il a encore {$quantity} unité(s) en stock. Ramenez d'abord son stock à zéro par un inventaire ou un transfert.");
    }
}
