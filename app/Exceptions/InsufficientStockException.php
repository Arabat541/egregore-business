<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Quantité demandée supérieure au stock disponible pour un produit.
 * Remplace les 7 occurrences de "Stock insuffisant pour ..." dupliquées
 * dans PendingSaleService, RepairService, StockTransferService, SavService.
 */
final class InsufficientStockException extends BusinessRuleException
{
    public static function forProduct(string $productName, ?int $available = null): self
    {
        $message = "Stock insuffisant pour {$productName}.";
        if ($available !== null) {
            $message .= " Disponible : {$available}";
        }

        return new self($message);
    }
}
