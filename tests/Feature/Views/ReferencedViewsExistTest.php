<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Chaque view('…') du code doit avoir son fichier Blade : une vue manquante
 * ne se voit qu'en production, par une erreur 500 sur la page concernée.
 */
final class ReferencedViewsExistTest extends TestCase
{
    public function test_every_view_called_in_the_code_exists(): void
    {
        $missing = [];

        foreach (File::allFiles(app_path()) as $file) {
            preg_match_all("/\bview\(\s*['\"]([a-z0-9_.\-]+)['\"]/", $file->getContents(), $matches);

            foreach ($matches[1] as $view) {
                if (! view()->exists($view)) {
                    $missing[] = "{$view} (" . $file->getRelativePathname() . ')';
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), 'Vues introuvables');
    }
}
