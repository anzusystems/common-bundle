<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\CodingStandard;

use ReflectionClass;
use Symplify\EasyCodingStandard\Config\ECSConfig;

/**
 * The blink binary in tools/ecs, which knows the fixers of this bundle. Pass it to withBlinkBinary() in ecs.php.
 */
final class BlinkBinary
{
    private const array AMD64_MACHINES = ['x86_64', 'amd64'];

    // ECS loads ecs.php more than once in a run, the warning comes once
    private static bool $resolved = false;
    private static ?string $path = null;

    /**
     * Null, when the binary does not fit this platform or the installed ECS, keeps the default lookup of ECS.
     */
    public static function path(): ?string
    {
        if (self::$resolved) {
            return self::$path;
        }
        self::$resolved = true;
        if ('Linux' !== PHP_OS_FAMILY || false === in_array(php_uname('m'), self::AMD64_MACHINES, true)) {
            return null;
        }

        // ECSConfig is in src/Config of the ECS package
        $ecsDir = dirname((string) (new ReflectionClass(ECSConfig::class))->getFileName(), 3);
        $toolsDir = dirname(__DIR__, 2) . '/tools/ecs';
        $version = trim((string) file_get_contents($toolsDir . '/blink.version'));
        $ecsVersion = trim((string) file_get_contents($ecsDir . '/bin/blink.version'));
        if ($version !== $ecsVersion) {
            fwrite(STDERR, sprintf(
                '[WARNING] The blink binary of anzusystems/common-bundle is %s, ECS needs %s, so ECS runs in its PHP engine.' . PHP_EOL,
                $version,
                $ecsVersion,
            ));

            return null;
        }

        return self::$path = $toolsDir . '/bin/ecs-linux-amd64';
    }
}
