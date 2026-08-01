<?php

declare(strict_types=1);

namespace App\Exceptions\Sav;

use App\Exceptions\BusinessRuleException;
use Carbon\Carbon;

final class WarrantyExpiredException extends BusinessRuleException
{
    public static function forSale(Carbon $expiry, int $warrantyDays): self
    {
        return new self(
            "La garantie de cette vente a expiré le {$expiry->format('d/m/Y')}. Aucun retour/échange n'est possible après {$warrantyDays} jours."
        );
    }

    public static function forRepair(Carbon $expiry, int $warrantyDays): self
    {
        return new self(
            "La garantie de cette réparation a expiré le {$expiry->format('d/m/Y')}. Aucune réclamation n'est possible après {$warrantyDays} jours."
        );
    }
}
