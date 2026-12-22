<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\DependencyInjection;

use AnzuSystems\CommonBundle\AnzuSystemsCommonBundle;
use AnzuSystems\CommonBundle\DependencyInjection\AnzuSystemsCommonExtension;
use AnzuSystems\CommonBundle\Mcp\Security\McpDeleteDependencyProviderInterface;
use AnzuSystems\CommonBundle\Mcp\Security\McpDeleteGuard;
use AnzuSystems\CommonBundle\Mcp\Security\McpPreviewHashReservation;
use AnzuSystems\CommonBundle\Mcp\Security\McpWriteConfirmation;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\DeletableExample;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Security\DeletableExampleDependencyProvider;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

final class AnzuSystemsCommonExtensionTest extends TestCase
{
    private const string EXTENSION_ALIAS = 'anzu_systems_common';
    private const string APP_REDIS_ID = 'app.redis';
    private const string CACHE_POOL_ID = 'example.cache';
    private const string LOG_TRANSPORT = 'log';
    private const string MONGO_URI = 'mongodb://localhost:27017';
    private const string MONGO_DATABASE = 'logs';

    public function testDeleteDependencyProvidersReachTheDeleteGuardByEntityClass(): void
    {
        $container = $this->buildContainer();
        $container->register(DeletableExampleDependencyProvider::class, DeletableExampleDependencyProvider::class)
            ->setAutoconfigured(true);

        $autoconfigured = $container->getAutoconfiguredInstanceof()[McpDeleteDependencyProviderInterface::class];
        self::assertTrue($autoconfigured->hasTag(AnzuSystemsCommonBundle::TAG_MCP_DELETE_DEPENDENCY_PROVIDER));

        self::assertInstanceOf(
            ServiceLocatorArgument::class,
            $container->getDefinition(McpDeleteGuard::class)->getArgument('$dependencyProviders'),
        );

        new ResolveInstanceofConditionalsPass()
            ->process($container);
        new ServiceLocatorTagPass()
            ->process($container);
        $dependencyProviders = $container->getDefinition(McpDeleteGuard::class)
            ->getArgument('$dependencyProviders');
        self::assertSame(
            [DeletableExample::class],
            $container->getDefinition((string) $dependencyProviders)
                ->getArgument(0) |> array_keys(...),
        );
    }

    public function testWriteConfirmationReachesTheWriteConfirmation(): void
    {
        $container = $this->buildContainer(mcp: ['write_confirmation' => true]);

        self::assertTrue($container->getDefinition(McpWriteConfirmation::class)->getArgument('$enabled'));
    }

    public function testPreviewHashReservationUsesTheCachePoolOfTheRateLimiter(): void
    {
        $container = $this->buildContainer(rateLimiter: ['cache_pool' => self::CACHE_POOL_ID]);

        self::assertEquals(
            new Reference(self::CACHE_POOL_ID),
            $container->getDefinition(McpPreviewHashReservation::class)->getArgument('$cachePool'),
        );
    }

    public function testMcpWithoutTheLogToolsPermissionFailsAtCompileTime(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('log_tools_permission');

        $this->buildContainer(mcp: ['log_tools_permission' => null]);
    }

    private function buildContainer(array $rateLimiter = [], array $mcp = [], array $apiLog = [], bool $logsEnabled = true): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->registerExtension($this->createMcpExtension());
        $container->prependExtensionConfig(self::EXTENSION_ALIAS, $this->createConfig(rateLimiter: $rateLimiter, mcp: $mcp, apiLog: $apiLog, logsEnabled: $logsEnabled));

        $extension = new AnzuSystemsCommonExtension();
        $extension->prepend($container);
        $extension->load([], $container);

        return $container;
    }

    private function createConfig(array $rateLimiter, array $mcp, array $apiLog, bool $logsEnabled): array
    {
        $mongo = [
            'uri' => self::MONGO_URI,
            'username' => 'anzu',
            'password' => 'anzu',
            'database' => self::MONGO_DATABASE,
        ];

        return [
            'settings' => [
                'app_redis' => self::APP_REDIS_ID,
            ],
            'logs' => [
                'enabled' => $logsEnabled,
                'messenger_transport' => [
                    'name' => self::LOG_TRANSPORT,
                    'dsn' => 'in-memory://',
                ],
                'journal' => [
                    'mongo' => $mongo,
                ],
                'audit' => [
                    'mongo' => $mongo,
                ],
            ],
            'mcp' => $mcp + [
                'enabled' => true,
                'server_name' => 'example',
                'allowed_hosts' => ['mcp.localhost'],
                'log_tools_permission' => 'mcp_tool_searchAppLogs',
                'rate_limiter' => $rateLimiter,
            ],
            'api_log' => $apiLog,
        ];
    }

    private function createMcpExtension(): Extension
    {
        return new class() extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'mcp';
            }
        };
    }
}
