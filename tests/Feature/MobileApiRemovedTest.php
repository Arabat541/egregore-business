<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/** L'API de l'application mobile a été retirée (jamais utilisée) : plus aucune porte /api ouverte. */
final class MobileApiRemovedTest extends TestCase
{
    public function test_mobile_api_endpoints_no_longer_exist(): void
    {
        $this->postJson('/api/login', ['email' => 'a@b.c', 'password' => 'x'])->assertNotFound();
        $this->getJson('/api/products')->assertNotFound();
        $this->getJson('/api/repairs')->assertNotFound();
    }
}
