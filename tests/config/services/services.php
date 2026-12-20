<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use AnzuSystems\CommonBundle\AnzuSystemsCommonBundle;
use AnzuSystems\CommonBundle\DataFixtures\FixturesLoader;
use AnzuSystems\CommonBundle\Domain\ApiUsage\ApiUsageAnomalyDetectorInterface;
use AnzuSystems\CommonBundle\Domain\ApiUsage\ApiUsageProcessLock;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Facade\ApiUsageProcessFacade;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Finder\ApiUsageHourlyFinder;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Repository\ApiUsageHourlyRepository;
use AnzuSystems\CommonBundle\Tests\AnzuTap\TestAnzuTapEditor;
use AnzuSystems\CommonBundle\Tests\Data\Controller\DummyController;
use AnzuSystems\CommonBundle\Tests\Data\Controller\JobController;
use AnzuSystems\CommonBundle\Tests\Data\Domain\ApiUsage\RecordingApiUsageAnomalyDetector;
use AnzuSystems\CommonBundle\Tests\Data\Domain\Job\Processor\JobUserDataDeleteProcessor;
use AnzuSystems\CommonBundle\Tests\Data\Fixtures\ExampleFixtures;
use AnzuSystems\CommonBundle\Tests\Data\Fixtures\UserFixtures;
use AnzuSystems\CommonBundle\Tests\Data\Repository\ExampleRepository;
use AnzuSystems\CommonBundle\Tests\Data\Repository\UserRepository;
use AnzuSystems\CommonBundle\Tests\Data\Security\TestHeaderAuthenticator;
use AnzuSystems\CommonBundle\Util\ResourceLocker;
use AnzuSystems\SerializerBundle\Serializer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Redis;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();

    $services->alias(ResourceLocker::class . '.test', ResourceLocker::class);

    $services->set('TestRedis', Redis::class)
        ->call('connect', [env('string:REDIS_HOST'), env('int:REDIS_PORT')])
        ->call('select', [env('int:REDIS_DB')])
        ->call('setOption', [Redis::OPT_PREFIX, 'common_bundle_' . env('string:APP_ENV')])
    ;

    $services->set(DummyController::class)
        ->autowire(true)
        ->autoconfigure(true)
        ->call('setSerializer', [service(Serializer::class)])
        ->call('setResourceLocker', [service(ResourceLocker::class)])
    ;

    $services->set(JobController::class)
        ->autowire(true)
        ->autoconfigure(true)
        ->call('setSerializer', [service(Serializer::class)])
        ->call('setResourceLocker', [service(ResourceLocker::class)])
    ;

    $services->set(TestHeaderAuthenticator::class)
        ->autowire(true)
        ->autoconfigure(true)
    ;

    $services->set(UserFixtures::class)
        ->call('setEntityManager', [service(EntityManagerInterface::class)])
        ->tag(AnzuSystemsCommonBundle::TAG_DATA_FIXTURE)
    ;

    $services->set(ExampleFixtures::class)
        ->call('setEntityManager', [service(EntityManagerInterface::class)])
        ->tag(AnzuSystemsCommonBundle::TAG_DATA_FIXTURE)
    ;

    $services->set(JobUserDataDeleteProcessor::class)
        ->tag(AnzuSystemsCommonBundle::TAG_JOB_PROCESSOR)
    ;

    $services->set(UserRepository::class)
        ->arg('$registry', service(ManagerRegistry::class))
        ->tag('doctrine.repository_service')
    ;

    $services->set(ExampleRepository::class)
        ->arg('$registry', service(ManagerRegistry::class))
        ->tag('doctrine.repository_service')
    ;

    $services->alias(FixturesLoader::class . '.test', FixturesLoader::class)
        ->public()
    ;

    $services->alias(ApiUsageHourlyFinder::class . '.test', ApiUsageHourlyFinder::class)
        ->public()
    ;

    $services->set(RecordingApiUsageAnomalyDetector::class)
        ->arg('$apiUsageProcessLock', service(ApiUsageProcessLock::class))
        ->arg('$apiUsageHourlyRepository', service(ApiUsageHourlyRepository::class))
        ->arg('$testRedis', service('TestRedis'))
        ->public()
    ;

    $services->alias(ApiUsageAnomalyDetectorInterface::class, RecordingApiUsageAnomalyDetector::class);

    $services->set(ApiUsageProcessFacade::class . '.withoutAnomalyDetector')
        ->parent(ApiUsageProcessFacade::class)
        ->arg('$anomalyDetector', null)
        ->public()
    ;

    $services->set(ApiUsageProcessFacade::class . '.withoutRetention')
        ->parent(ApiUsageProcessFacade::class)
        ->arg('$usageHourlyRetentionDays', null)
        ->public()
    ;

    $configurator->services()
        ->set(TestAnzuTapEditor::class)
        ->autowire()
        ->public();
};
