<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Auth;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Reporion\Auth\Totp;

final class TotpTest extends TestCase
{
    /** RFC 6238 Appendix B, SHA1 column: the ASCII secret "12345678901234567890", 8 digits */
    public static function rfcVectors(): array
    {
        return [
            [59, '94287082'],
            [1111111109, '07081804'],
            [1111111111, '14050471'],
            [1234567890, '89005924'],
            [2000000000, '69279037'],
            [20000000000, '65353130'],
        ];
    }

    #[DataProvider('rfcVectors')]
    public function testMatchesTheRfc6238Vectors(int $time, string $expected): void
    {
        $secret = Totp::base32Encode('12345678901234567890');

        self::assertSame($expected, Totp::code($secret, Totp::step($time), 'sha1', 8));
    }

    public function testBase32RoundTripsAndIsLenientOnInput(): void
    {
        $bytes = random_bytes(20);
        $secret = Totp::base32Encode($bytes);

        self::assertSame(32, \strlen($secret));
        self::assertSame($bytes, Totp::base32Decode($secret));
        self::assertSame($bytes, Totp::base32Decode(strtolower(implode(' ', str_split($secret, 4)))));
        self::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', Totp::base32Encode('12345678901234567890'));
    }

    public function testRejectsAnInvalidSecret(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Totp::base32Decode('NOT*BASE32');
    }

    public function testAcceptsTheCurrentAndAdjacentStepsOnly(): void
    {
        $secret = Totp::newSecret();
        $time = 1_800_000_000;
        $now = Totp::step($time);

        self::assertSame($now, Totp::verify($secret, Totp::code($secret, $now), $time));
        self::assertSame($now - 1, Totp::verify($secret, Totp::code($secret, $now - 1), $time));
        self::assertSame($now + 1, Totp::verify($secret, Totp::code($secret, $now + 1), $time));
        self::assertNull(Totp::verify($secret, Totp::code($secret, $now - 2), $time));
        self::assertNull(Totp::verify($secret, Totp::code($secret, $now + 2), $time));
    }

    public function testACodeIsGoodOnce(): void
    {
        $secret = Totp::newSecret();
        $time = 1_800_000_000;
        $code = Totp::code($secret, Totp::step($time));

        $step = Totp::verify($secret, $code, $time);
        self::assertNotNull($step);
        self::assertNull(Totp::verify($secret, $code, $time, $step));
    }

    public function testIgnoresSpacesAndRefusesMalformedCodes(): void
    {
        $secret = Totp::newSecret();
        $time = 1_800_000_000;
        $code = Totp::code($secret, Totp::step($time));

        self::assertNotNull(Totp::verify($secret, substr($code, 0, 3) . ' ' . substr($code, 3), $time));
        self::assertNull(Totp::verify($secret, '12345', $time));
        self::assertNull(Totp::verify($secret, 'abcdef', $time));
        self::assertNull(Totp::verify($secret, '', $time));
    }

    public function testBuildsAnOtpauthUri(): void
    {
        $uri = Totp::uri('Reporion', 'ana', 'JBSWY3DPEHPK3PXP');

        self::assertSame('otpauth://totp/Reporion:ana?secret=JBSWY3DPEHPK3PXP&issuer=Reporion&algorithm=SHA1&digits=6&period=30', $uri);
    }
}
