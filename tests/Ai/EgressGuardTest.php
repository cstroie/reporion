<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Reporion\Tests\Ai;

use PHPUnit\Framework\TestCase;
use Reporion\Exception\AiException;
use Reporion\Service\Ai\EgressGuard;

/** Where the assistant may send report text: this network always, outside with the acknowledgement, and with `ai.eu_only` only an `eu` server */
final class EgressGuardTest extends TestCase
{
    private function guard(): EgressGuard
    {
        return new EgressGuard(static fn (string $host): array => $host === 'llm.example.com' ? ['93.184.216.34'] : ['10.0.0.5']);
    }

    public function testALocalServerIsAlwaysAllowed(): void
    {
        $this->guard()->assertAllowed('http://gpu.lan:8080/v1', false, '', true);
        $this->addToAssertionCount(1);
    }

    public function testAnOutsideServerNeedsTheAcknowledgement(): void
    {
        $this->expectException(AiException::class);
        $this->guard()->assertAllowed('https://llm.example.com/v1', false);
    }

    public function testWithoutEuOnlyAnyAcknowledgedRegionPasses(): void
    {
        $this->guard()->assertAllowed('https://llm.example.com/v1', true, 'non_eu', false);
        $this->guard()->assertAllowed('https://llm.example.com/v1', true, '', false);
        $this->addToAssertionCount(2);
    }

    public function testEuOnlyRefusesAServerNotStatedEu(): void
    {
        $this->guard()->assertAllowed('https://llm.example.com/v1', true, 'eu', true);
        foreach (['non_eu', ''] as $region) {
            try {
                $this->guard()->assertAllowed('https://llm.example.com/v1', true, $region, true);
                self::fail('refused: ' . $region);
            } catch (AiException $e) {
                self::assertSame('egress_region', $e->reason);
            }
        }
    }
}
