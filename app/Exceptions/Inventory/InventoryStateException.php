<?php

declare(strict_types=1);

namespace App\Exceptions\Inventory;

use App\Exceptions\InvalidStateException;

/** Action impossible dans l'état actuel de l'inventaire (message affiché tel quel). */
final class InventoryStateException extends InvalidStateException
{
}
