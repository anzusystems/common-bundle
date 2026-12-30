<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\CodingStandard;

use ReflectionClass;
use Symplify\EasyCodingStandard\Config\ECSConfig;

/**
 * Points ECS to the blink binary in tools/ecs, which knows the fixers of this bundle. Call it in ecs.php.
 */
final class BlinkBinary
{
    private const string ENV_BLINK_BIN = 'ECS_BLINK_BIN';
    private const array AMD64_MACHINES = ['x86_64', 'amd64'];

    // ECS loads ecs.php more than once in a run
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        $isLinuxAmd64 = 'Linux' === PHP_OS_FAMILY && in_array(php_uname('m'), self::AMD64_MACHINES, true);
        if (false !== getenv(self::ENV_BLINK_BIN) || false === $isLinuxAmd64) {
            return;
        }

        // ECSConfig is in src/Config of the ECS package
        $ecsDir = dirname((string) (new ReflectionClass(ECSConfig::class))->getFileName(), 3);
        if (false === is_file($ecsDir . '/bin/blink.version')) {
            self::warn('The installed ECS has no blink engine, so ECS runs in its PHP engine.');

            return;
        }

        $toolsDir = dirname(__DIR__, 2) . '/tools/ecs';
        $version = trim((string) file_get_contents($toolsDir . '/blink.version'));
        $ecsVersion = trim((string) file_get_contents($ecsDir . '/bin/blink.version'));
        if ($version !== $ecsVersion) {
            self::warn(sprintf('The blink binary of anzusystems/common-bundle is %s, ECS needs %s, so ECS runs in its PHP engine.', $version, $ecsVersion));

            return;
        }

        putenv(self::ENV_BLINK_BIN . '=' . $toolsDir . '/bin/ecs-linux-amd64');
    }

    private static function warn(string $message): void
    {
        fwrite(STDERR, '[WARNING] ' . $message . PHP_EOL);
    }
}
