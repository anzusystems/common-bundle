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
    private const string ENV = 'ECS_BLINK_BIN';

    // ECS loads ecs.php more than once in a run
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        if (false !== getenv(self::ENV) || 'Linux' !== PHP_OS_FAMILY || false === in_array(php_uname('m'), ['x86_64', 'amd64'], true)) {
            return;
        }

        $toolsDir = dirname(__DIR__, 2) . '/tools/ecs';
        $ecsVersionFile = dirname((string) (new ReflectionClass(ECSConfig::class))->getFileName(), 3) . '/bin/blink.version';
        $version = trim((string) file_get_contents($toolsDir . '/blink.version'));
        $ecsVersion = is_file($ecsVersionFile) ? trim((string) file_get_contents($ecsVersionFile)) : '';
        if ($version !== $ecsVersion) {
            fwrite(STDERR, sprintf("[WARNING] The blink binary of anzusystems/common-bundle is %s, ECS needs %s, so ECS runs in its PHP engine.\n", $version, $ecsVersion));

            return;
        }

        $binary = $toolsDir . '/bin/ecs-linux-amd64';
        // archive extraction can drop the executable bit, ECS does the same for its bundled binary
        if (false === is_executable($binary)) {
            chmod($binary, 0755);
        }
        putenv(self::ENV . '=' . $binary);
    }
}
