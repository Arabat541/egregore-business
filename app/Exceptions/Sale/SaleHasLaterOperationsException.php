<?php

declare(strict_types=1);

namespace App\Exceptions\Sale;

use App\Exceptions\InvalidStateException;

/**
 * Une vente qui a déjà eu un retour ou un règlement après coup ne s'annule pas
 * directement : l'annulation rendrait l'argent et le stock une seconde fois.
 */
final class SaleHasLaterOperationsException extends InvalidStateException
{
    public static function returns(string $action = 'l\'annuler'): self
    {
        return new self(
            "Cette vente a déjà eu un retour (SAV ou retour revendeur) : {$action} remettrait les articles en stock "
            . 'une seconde fois. Annulez d\'abord le retour.'
        );
    }

    public static function paidAfterwards(): self
    {
        return new self(
            'Cette vente a été réglée en partie après coup (règlement de créance, retour de produits ou bonus fidélité) : '
            . 'l\'annuler rendrait en espèces de l\'argent qui n\'est pas entré pour elle. Annulez d\'abord ces règlements.'
        );
    }
}
