<?php

declare(strict_types=1);

namespace App\Exceptions\Sav;

use App\Exceptions\InvalidStateException;

final class DuplicateActiveTicketException extends InvalidStateException
{
    public static function forRepair(string $ticketNumber): self
    {
        return new self("Un ticket SAV actif ({$ticketNumber}) existe déjà pour cette réparation. Fermez-le avant d'en créer un nouveau.");
    }

    public static function forSale(string $ticketNumber): self
    {
        return new self("Un ticket SAV actif ({$ticketNumber}) existe déjà pour cette vente. Fermez-le avant d'en créer un nouveau.");
    }
}
