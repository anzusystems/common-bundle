<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\CodingStandard;

use AnzuSystems\CommonBundle\CodingStandard\BlinkBinary;
use PHPUnit\Framework\TestCase;

final class BlinkBinaryTest extends TestCase
{
    /**
     * Fails when a new ECS needs a new binary, see "Upgrade of ECS" in coding_standard.md.
     */
    public function testBinaryFitsTheInstalledEcs(): void
    {
        if ('Linux' !== PHP_OS_FAMILY || 'x86_64' !== php_uname('m')) {
            self::markTestSkipped('The binary is built for Linux on amd64.');
        }

        $binary = BlinkBinary::path();

        self::assertSame(dirname(__DIR__, 2) . '/tools/ecs/bin/ecs-linux-amd64', $binary);
        self::assertTrue(is_executable($binary));
    }
}
