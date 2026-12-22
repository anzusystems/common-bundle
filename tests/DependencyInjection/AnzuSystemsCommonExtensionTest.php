<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\DependencyInjection;

use AnzuSystems\CommonBundle\AnzuSystemsCommonBundle;
use AnzuSystems\CommonBundle\Command\CreateApiLogCollectionCommand;
use AnzuSystems\CommonBundle\Command\ProcessApiUsageCommand;
use AnzuSystems\CommonBundle\DependencyInjection\AnzuSystemsCommonExtension;
use AnzuSystems\CommonBundle\DependencyInjection\CompilerPass\McpCompilerPass;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Facade\ApiUsageProcessFacade;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Factory\ApiUsageHourlyFactory;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Finder\ApiUsageHourlyFinder;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Repository\ApiUsageHourlyRepository;
use AnzuSystems\CommonBundle\Log\Collector\ApiLogCollector;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\RateLimiter\ApiLogRecordLimiter;
use AnzuSystems\CommonBundle\Mcp\Event\Listener\McpRejectedRequestListener;
use AnzuSystems\CommonBundle\Mcp\Handler\McpToolReferenceHandler;
use AnzuSystems\CommonBundle\Mcp\McpRateLimiter;
use AnzuSystems\CommonBundle\Mcp\Security\McpDeleteDependencyProviderInterface;
use AnzuSystems\CommonBundle\Mcp\Security\McpDeleteGuard;
use AnzuSystems\CommonBundle\Mcp\Security\McpPreviewHashReservation;
use AnzuSystems\CommonBundle\Mcp\Security\McpWriteConfirmation;
use AnzuSystems\CommonBundle\Messenger\Message\ApiLogMessage;
use AnzuSystems\CommonBundle\Tests\Data\Entity\ApiUsageHourly;
use AnzuSystems\CommonBundle\Tests\Data\Entity\Example;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\DeletableExample;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Security\DeletableExampleDependencyProvider;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\RedisStore;

final class AnzuSystemsCommonExtensionTest extends TestCase
{
    private const string EXTENSION_ALIAS = 'anzu_systems_common';
    private const string APP_REDIS_ID = 'app.redis';
    private const string LOCK_STORE_ID = 'anzu_systems_common.mcp.rate_limiter_lock_store';
    private const string LOCK_FACTORY_ID = 'anzu_systems_common.mcp.rate_limiter_lock_factory';
    private const string HOST_LOCK_FACTORY_ID = 'app.mcp.lock_factory';
    private const string LOCK_FACTORY_ARGUMENT = '$lockFactory';
    private const string FALLBACK_LOCALE = 'sk';
    private const string CACHE_POOL_ID = 'example.cache';
    private const string SERVER_TITLE = 'Example CMS (staging)';
    private const string LOG_TRANSPORT = 'log';
    private const string MONGO_URI = 'mongodb://localhost:27017';
    private const string MONGO_DATABASE = 'logs';
    private const string REJECTED_REQUEST_RATE_LIMITER_ID = 'limiter.mcp_rejected_request_log';
    private const string API_LOG_COLLECTION_NAME = 'exampleApiLogs';
    private const string USAGE_HOURLY_ENTITY_CLASS = 'usage_hourly_entity_class';
    private const string USAGE_HOURLY_RETENTION_DAYS = 'usage_hourly_retention_days';

    public function testRateLimiterLocksTheSlidingWindowWithARedisLockFactory(): void
    {
        $container = $this->buildContainer();

        $lockFactory = $container->getDefinition(McpRateLimiter::class)
            ->getArgument(self::LOCK_FACTORY_ARGUMENT);
        self::assertInstanceOf(Reference::class, $lockFactory);
        self::assertSame(self::LOCK_FACTORY_ID, (string) $lockFactory);

        $lockFactoryDefinition = $container->getDefinition(self::LOCK_FACTORY_ID);
        self::assertSame(LockFactory::class, $lockFactoryDefinition->getClass());
        self::assertSame(self::LOCK_STORE_ID, (string) $lockFactoryDefinition->getArgument('$store'));

        $lockStoreDefinition = $container->getDefinition(self::LOCK_STORE_ID);
        self::assertSame(RedisStore::class, $lockStoreDefinition->getClass());
        self::assertSame(self::APP_REDIS_ID, (string) $lockStoreDefinition->getArgument('$redis'));
    }

    public function testConfiguredLockFactoryReplacesTheRedisOne(): void
    {
        $container = $this->buildContainer(['lock_factory' => self::HOST_LOCK_FACTORY_ID]);

        $lockFactory = $container->getDefinition(McpRateLimiter::class)
            ->getArgument(self::LOCK_FACTORY_ARGUMENT);
        self::assertSame(self::HOST_LOCK_FACTORY_ID, (string) $lockFactory);
        self::assertFalse($container->hasDefinition(self::LOCK_FACTORY_ID));
        self::assertFalse($container->hasDefinition(self::LOCK_STORE_ID));
    }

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

    /**
     * @dataProvider confirmationFallbackLocaleProvider
     *
     * @param array<string, string> $mcp
     */
    public function testConfirmationFallbackLocaleReachesTheWriteConfirmation(array $mcp, ?string $expectedLocale): void
    {
        $container = $this->buildContainer(mcp: $mcp);

        self::assertSame(
            $expectedLocale,
            $container->getDefinition(McpWriteConfirmation::class)->getArgument('$fallbackLocale'),
        );
    }

    /**
     * @return array<string, array{array<string, string>, string|null}>
     */
    public static function confirmationFallbackLocaleProvider(): array
    {
        return [
            'default is the locale of the translator' => [[], null],
            'configured locale' => [['confirmation_fallback_locale' => self::FALLBACK_LOCALE], self::FALLBACK_LOCALE],
        ];
    }

    /**
     * @dataProvider writeConfirmationProvider
     *
     * @param array<string, bool> $mcp
     */
    public function testWriteConfirmationReachesTheWriteConfirmation(array $mcp, bool $expectedEnabled): void
    {
        $container = $this->buildContainer(mcp: $mcp);

        self::assertSame(
            $expectedEnabled,
            $container->getDefinition(McpWriteConfirmation::class)->getArgument('$enabled'),
        );
    }

    /**
     * @return array<string, array{array<string, bool>, bool}>
     */
    public static function writeConfirmationProvider(): array
    {
        return [
            'off by default' => [[], false],
            'enabled' => [['write_confirmation' => true], true],
        ];
    }

    /**
     * @dataProvider serverTitleProvider
     *
     * @param array<string, string> $mcp
     */
    public function testServerTitleReachesTheServerInfo(array $mcp, ?string $expectedTitle): void
    {
        $container = $this->buildContainer(mcp: $mcp);

        self::assertSame($expectedTitle, $container->getParameter(McpCompilerPass::SERVER_TITLE_PARAM));
    }

    /**
     * @return array<string, array{array<string, string>, string|null}>
     */
    public static function serverTitleProvider(): array
    {
        return [
            'no title by default' => [[], null],
            'configured title' => [['server_title' => self::SERVER_TITLE], self::SERVER_TITLE],
        ];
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

    public function testToolReferenceHandlerGetsTheRegistryOfTheServer(): void
    {
        $container = $this->buildContainer();

        $registry = $container->getDefinition(McpToolReferenceHandler::class)
            ->getArgument('$registry');
        self::assertInstanceOf(Reference::class, $registry);
        self::assertSame('mcp.server.example.registry', (string) $registry);
    }

    public function testApiLogMessageIsRoutedToTheLogTransport(): void
    {
        $container = $this->buildContainer();

        $routing = array_merge(...array_map(
            static fn (array $config): array => $config['messenger']['routing'] ?? [],
            $container->getExtensionConfig('framework'),
        ));
        self::assertSame(self::LOG_TRANSPORT, $routing[ApiLogMessage::class]);
    }

    public function testApiLogMongoInheritsTheJournalConnection(): void
    {
        $container = $this->buildContainer();

        self::assertSame(self::MONGO_URI, $container->getDefinition('anzu_mongo_api_log_client')->getArgument('$uri'));
        self::assertFalse($container->getParameter(ApiLogCollector::ENABLED_PARAM));
    }

    /**
     * @dataProvider apiLogCollectionProvider
     *
     * @param array<string, array<string, string>> $apiLog
     */
    public function testApiLogCollectionIsInTheJournalDatabase(array $apiLog, string $expectedCollectionName): void
    {
        $container = $this->buildContainer(apiLog: $apiLog);

        $collection = $container->getDefinition('anzu_mongo_api_log_collection');
        self::assertSame(self::MONGO_DATABASE, $collection->getArgument('$databaseName'));
        self::assertSame($expectedCollectionName, $collection->getArgument('$collectionName'));
        self::assertSame(
            $expectedCollectionName,
            $container->getDefinition(CreateApiLogCollectionCommand::class)->getArgument('$apiLogCollectionName'),
        );
    }

    /**
     * @return array<string, array{array<string, array<string, string>>, string}>
     */
    public static function apiLogCollectionProvider(): array
    {
        return [
            'default name' => [[], ApiLog::COLLECTION_NAME],
            'name from the mongo section' => [['mongo' => ['collection' => self::API_LOG_COLLECTION_NAME]], self::API_LOG_COLLECTION_NAME],
        ];
    }

    public function testDisabledLogsDisableTheApiLog(): void
    {
        $container = $this->buildContainer(mcp: ['enabled' => false], apiLog: ['enabled' => true], logsEnabled: false);

        self::assertFalse($container->getParameter(ApiLogCollector::ENABLED_PARAM));
    }

    public function testRejectedRequestListenerGetsTheRouteOfTheServerAndTheRecordLimiter(): void
    {
        $container = $this->buildContainer(apiLog: ['enabled' => true]);

        $listener = $container->getDefinition(McpRejectedRequestListener::class);
        self::assertSame('_mcp_endpoint_example', $listener->getArgument('$routeName'));
        $recordLimiter = $listener->getArgument('$apiLogRecordLimiter');
        self::assertInstanceOf(Reference::class, $recordLimiter);
        self::assertSame(ApiLogRecordLimiter::class, (string) $recordLimiter);
        self::assertTrue($container->getParameter(ApiLogCollector::ENABLED_PARAM));
    }

    /**
     * @dataProvider recordLimiterProvider
     *
     * @param array<string, string> $apiLog
     */
    public function testRecordLimiterGetsTheRateLimiterOfTheOption(array $apiLog, bool $logsAndMcpEnabled, ?Reference $expectedRateLimiter): void
    {
        $container = $this->buildContainer(mcp: ['enabled' => $logsAndMcpEnabled], apiLog: $apiLog, logsEnabled: $logsAndMcpEnabled);

        $recordLimiter = $container->getDefinition(ApiLogRecordLimiter::class);
        self::assertTrue($recordLimiter->isPublic());
        self::assertEquals($expectedRateLimiter, $recordLimiter->getArgument('$rateLimiterFactory'));
    }

    /**
     * @return array<string, array{array<string, string>, bool, Reference|null}>
     */
    public static function recordLimiterProvider(): array
    {
        $apiLog = ['rejected_request_rate_limiter' => self::REJECTED_REQUEST_RATE_LIMITER_ID];

        return [
            'with the option' => [$apiLog, true, new Reference(self::REJECTED_REQUEST_RATE_LIMITER_ID)],
            'with the option, without logs and mcp' => [$apiLog, false, new Reference(self::REJECTED_REQUEST_RATE_LIMITER_ID)],
            'without the option' => [[], true, null],
        ];
    }

    /**
     * @dataProvider apiUsageProvider
     */
    public function testApiUsageIsRegisteredOnlyWithTheEntityClass(?string $entityClass): void
    {
        $container = $this->buildContainer(apiLog: [self::USAGE_HOURLY_ENTITY_CLASS => $entityClass, self::USAGE_HOURLY_RETENTION_DAYS => 181]);

        $registered = is_string($entityClass);
        self::assertSame($registered, $container->hasDefinition(ApiUsageHourlyFinder::class));
        self::assertSame($registered, $container->hasDefinition(ApiUsageProcessFacade::class));
        self::assertSame($registered, $container->hasDefinition(ProcessApiUsageCommand::class));
        if (false === $registered) {
            return;
        }
        self::assertSame($entityClass, $container->getDefinition(ApiUsageHourlyRepository::class)->getArgument('$entityClass'));
        self::assertSame($entityClass, $container->getDefinition(ApiUsageHourlyFactory::class)->getArgument('$entityClass'));
        self::assertSame(181, $container->getDefinition(ApiUsageProcessFacade::class)->getArgument('$usageHourlyRetentionDays'));
    }

    /**
     * @return array<string, array{class-string|null}>
     */
    public static function apiUsageProvider(): array
    {
        return [
            'without the entity class' => [null],
            'with the entity class' => [ApiUsageHourly::class],
        ];
    }

    /**
     * @dataProvider invalidApiLogProvider
     *
     * @param array<string, mixed> $apiLog
     */
    public function testInvalidApiLogConfigIsRefused(array $apiLog): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->buildContainer(apiLog: $apiLog);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidApiLogProvider(): array
    {
        return [
            'entity class of another kind' => [[self::USAGE_HOURLY_ENTITY_CLASS => Example::class]],
            'retention shorter than the api log' => [[self::USAGE_HOURLY_ENTITY_CLASS => ApiUsageHourly::class, self::USAGE_HOURLY_RETENTION_DAYS => 30]],
        ];
    }

    public function testApiUsageWithoutLogsFailsAtCompileTime(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(self::USAGE_HOURLY_ENTITY_CLASS);

        $this->buildContainer(apiLog: [self::USAGE_HOURLY_ENTITY_CLASS => ApiUsageHourly::class], logsEnabled: false);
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
