<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Ligne CSV sûre à ouvrir dans Excel : un texte qui commence par = + - @ (ou une
 * tabulation / un retour) serait exécuté comme formule. On le préfixe d'une
 * apostrophe ; les nombres (y compris négatifs) restent des nombres.
 */
final class Csv
{
    /** @param resource $handle */
    public static function put($handle, array $row, string $separator = ','): void
    {
        $row = array_map(
            fn($v) => is_string($v) && $v !== '' && !is_numeric($v) && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v,
            $row
        );

        fputcsv($handle, $row, $separator);
    }
}
