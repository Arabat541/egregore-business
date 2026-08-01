<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\BusinessRuleException;

/**
 * Le prix unitaire envoyé par le client ne correspond pas au prix calculé
 * côté serveur — indique une tentative de manipulation du formulaire.
 */
final class PriceTamperedException extends BusinessRuleException
{
    public static function forProduct(string $productName, float $expectedPrice): self
    {
        return new self(
            "⚠️ SÉCURITÉ: Le prix du produit {$productName} ne peut pas être modifié! Prix attendu: {$expectedPrice} FCFA."
        );
    }
}
