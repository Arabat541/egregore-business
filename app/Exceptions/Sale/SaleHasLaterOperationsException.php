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
    public static function returns(): self
    {
        return new self(
            'Cette vente a déjà eu un retour (SAV ou retour revendeur) : l\'annuler remettrait les articles en stock '
            . 'et rembourserait le client une seconde fois. Annulez d\'abord le retour.'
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
