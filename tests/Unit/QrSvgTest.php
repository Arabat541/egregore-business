<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\QrSvg;
use PHPUnit\Framework\TestCase;

final class QrSvgTest extends TestCase
{
    public function test_it_draws_an_svg_of_the_requested_size(): void
    {
        $svg = QrSvg::make('https://egregore-business.org/suivi/abc123', 150, 1);

        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringContainsString('width="150"', $svg);
        $this->assertStringContainsString('height="150"', $svg);
    }

    public function test_two_different_links_give_two_different_codes(): void
    {
        $this->assertNotSame(
            QrSvg::make('https://egregore-business.org/suivi/aaa', 80),
            QrSvg::make('https://egregore-business.org/suivi/bbb', 80),
        );
    }
}
