<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use Tests\TestCase;

/**
 * Les notifications reprennent du texte saisi par le personnel (description SAV,
 * nom de client…). La cloche doit le neutraliser avant de l'insérer dans la page,
 * sinon une caissière peut faire exécuter du script dans le navigateur de l'admin.
 */
final class NotificationDropdownTest extends TestCase
{
    public function test_dropdown_escapes_every_notification_field(): void
    {
        $source = (string) file_get_contents(resource_path("views/components/notification-dropdown.blade.php"));

        $this->assertStringContainsString('function esc(value)', $source);
        foreach (['title', 'message', 'link', 'icon', 'color', 'time_ago'] as $field) {
            $this->assertDoesNotMatchRegularExpression(
                '/\$\{notification\.' . $field . '\b/',
                $source,
                "Le champ « {$field} » est inséré sans être neutralisé."
            );
        }
    }
}
