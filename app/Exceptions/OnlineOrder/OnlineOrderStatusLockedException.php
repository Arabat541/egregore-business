<?php

declare(strict_types=1);

namespace App\Exceptions\OnlineOrder;

use App\Exceptions\InvalidStateException;

final class OnlineOrderStatusLockedException extends InvalidStateException
{
    public static function cancelled(): self
    {
        return new self('Cette commande est annulée : son statut ne peut plus changer. Le client doit repasser commande.');
    }

    public static function paid(?string $invoiceNumber): self
    {
        return new self('Le paiement de cette commande est déjà encaissé'
            . ($invoiceNumber ? " (vente {$invoiceNumber})" : '')
            . ' : pour rembourser le client, annulez cette vente depuis la caisse.');
    }

    public static function delivered(): self
    {
        return new self('Une commande livrée a un statut définitif : elle ne peut plus être modifiée ni annulée. Enregistrez un retour à la place.');
    }
}
