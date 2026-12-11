<?php

declare(strict_types=1);

namespace App\Exceptions\Sav;

use App\Exceptions\BusinessRuleException;

/**
 * Un retour SAV ne touche pas à la dette : sur une facture pas encore soldée,
 * il remettrait l'article en stock sans baisser ce que le revendeur doit.
 */
final class ReturnOnCreditSaleException extends BusinessRuleException
{
    public static function create(float $amountDue): self
    {
        return new self(
            'Cette vente n\'est pas entièrement payée (reste ' . number_format($amountDue, 0, ',', ' ') . ' F). '
            . 'Enregistrez ce retour dans le paiement du revendeur (retour de produits) : sa dette baissera du montant rendu.'
        );
    }
}
