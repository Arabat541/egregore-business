<?php

namespace Tests\Feature\Http;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ExceptionContextTest extends TestCase
{
    public function test_logged_errors_include_the_http_method_and_url_without_the_query_string(): void
    {
        Event::fake([MessageLogged::class]);
        Route::post('/_test/erreur', fn () => throw new RuntimeException('panne'));

        $this->post('/_test/erreur?q=0700000000')->assertStatus(500);

        $this->assertLoggedWith('POST', url('/_test/erreur'));
    }

    public function test_secret_tokens_in_the_url_are_never_logged(): void
    {
        Event::fake([MessageLogged::class]);
        Route::get('/_test/acces/{token}', fn () => throw new RuntimeException('panne'));

        $this->get('/_test/acces/jeton-secret')->assertStatus(500);

        $this->assertLoggedWith('GET', url('/_test/acces/{token}'));
    }

    private function assertLoggedWith(string $method, string $url): void
    {
        Event::assertDispatched(
            MessageLogged::class,
            fn (MessageLogged $event) => $event->message === 'panne'
                && ($event->context['method'] ?? null) === $method
                && ($event->context['url'] ?? null) === $url
        );
    }
}
