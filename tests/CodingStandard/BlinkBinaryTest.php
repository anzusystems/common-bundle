<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\CodingStandard;

use AnzuSystems\CommonBundle\CodingStandard\BlinkBinary;
use PHPUnit\Framework\TestCase;

final class BlinkBinaryTest extends TestCase
{
    /**
     * Fails when a new ECS needs a new binary, see "Upgrade of ECS" in coding_standard.md.
     *
     * @runInSeparateProcess
     */
    public function testRegistersTheBinaryForTheInstalledEcs(): void
    {
        if ('Linux' !== PHP_OS_FAMILY || 'x86_64' !== php_uname('m')) {
            self::markTestSkipped('The binary is built for Linux on amd64.');
        }
        putenv('ECS_BLINK_BIN');

        BlinkBinary::register();

        $binary = (string) getenv('ECS_BLINK_BIN');
        self::assertSame(dirname(__DIR__, 2) . '/tools/ecs/bin/ecs-linux-amd64', $binary);
        self::assertTrue(is_executable($binary));
    }
}
