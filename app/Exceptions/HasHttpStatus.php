<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Marqueur pour toutes les exceptions métier de l'application.
 * Utilisé par bootstrap/app.php pour un rendu centralisé (JSON ou redirection
 * avec message flash) et pour exclure ces exceptions attendues des logs d'erreur.
 */
interface HasHttpStatus
{
    public function getStatusCode(): int;
}
