<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Conventions;

use PHPUnit\Framework\TestCase;

/** The bundled Lottie player (ADR 0005) is the pinned file: a changed player is a decision, not an accident. */
final class LottiePlayerTest extends TestCase
{
    /** lottie-web 5.13.0, build/player/lottie_light.min.js. */
    private const SHA256 = '9588432bec30c8ef8200bac4a67d8aaad881047bc2a6c9fa624d90ec96402410';

    public function testThePlayerIsTheFileThatWasPinned(): void
    {
        self::assertSame(self::SHA256, hash_file('sha256', LUMOS_ROOT . '/assets/blocks/lottie-web.min.js'));
        self::assertFileExists(LUMOS_ROOT . '/assets/blocks/lottie-web.LICENSE.md');
    }
}
