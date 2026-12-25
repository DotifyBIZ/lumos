<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Auth\LegacyHash;
use PHPUnit\Framework\TestCase;

/** Hashes made by WordPress 7.2 itself (wp_hash_password, and its class-phpass.php with 8 rounds, portable). */
final class LegacyHashTest extends TestCase
{
    public const WORDPRESS = '$wp$2y$10$7pt/j.yLpUiW0qGFutx/pe8Ju6petwVjJL8mFaAmjgyeEI/heKUhK';
    public const PHPASS = '$P$Bz731dOjszXzjXq/DOuD/jtCoo77Am0';

    public function testWordPressBcryptOfAnHmac(): void
    {
        self::assertTrue(LegacyHash::usable(self::WORDPRESS));
        self::assertTrue(LegacyHash::verify('nowe hasło WP', self::WORDPRESS));
        self::assertFalse(LegacyHash::verify('nowe hasło wp', self::WORDPRESS));
    }

    public function testPhpassPortableHashes(): void
    {
        self::assertTrue(LegacyHash::verify('stare hasło 1', self::PHPASS));
        self::assertTrue(LegacyHash::verify('kot123', '$P$B5kmlbtMpEbB8ISDLY9v8tUV8a4pAF1'));
        self::assertFalse(LegacyHash::verify('stare hasło 2', self::PHPASS));
        self::assertTrue(LegacyHash::verify('stare hasło 1', '$H$' . substr(self::PHPASS, 3)), "phpBB's prefix, the same hash.");
    }

    public function testPlainBcryptAndOldMd5(): void
    {
        $bcrypt = '$2y$04$ekbCtPhC18BeoZHtHjv7Ge7uZC.Eox1gwnI1yiZVFFQCViGuJSWWm';
        self::assertTrue(LegacyHash::verify('zwykły bcrypt', $bcrypt));
        self::assertFalse(LegacyHash::verify('zwykły', $bcrypt));
        self::assertTrue(LegacyHash::verify('bardzo stare', 'a00cc2cdde8ecf1e4b58d0641a9e8a97'));
        self::assertFalse(LegacyHash::verify('bardzo nowe', 'a00cc2cdde8ecf1e4b58d0641a9e8a97'));
    }

    public function testAnythingElseIsNotUsable(): void
    {
        $garbage = [
            '', 'hasło', '$argon2id$v=19$m=65536,t=4,p=1$c2FsdA$aGFzaA', '$P$' . str_repeat('a', 31), '$P$1' . str_repeat('a', 30),
            '$P$Bz731dOjsz', 'A00CC2CDDE8ECF1E4B58D0641A9E8A97', '$wp$' . self::PHPASS,
        ];
        foreach ($garbage as $hash) {
            self::assertFalse(LegacyHash::usable($hash), $hash);
            self::assertFalse(LegacyHash::verify('', $hash), $hash);
        }
    }
}
