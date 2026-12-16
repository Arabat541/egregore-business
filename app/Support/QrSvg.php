<?php

declare(strict_types=1);

namespace App\Support;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/** QR code au format SVG (tickets, étiquettes, double authentification). */
final class QrSvg
{
    public static function make(string $data, int $size, int $margin = 0): string
    {
        $renderer = new ImageRenderer(new RendererStyle($size, $margin), new SvgImageBackEnd());

        // Encodage par défaut (ISO-8859-1) comme l'ancienne bibliothèque : les codes restent identiques
        return (new Writer($renderer))->writeString($data);
    }
}
