<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use AnzuSystems\CommonBundle\Command\ProcessApiUsageCommand;
use AnzuSystems\CommonBundle\Domain\ApiUsage\ApiUsageAnomalyDetectorInterface;
use AnzuSystems\CommonBundle\Domain\ApiUsage\ApiUsageProcessLock;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Facade\ApiUsageProcessFacade;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Factory\ApiUsageHourlyFactory;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Finder\ApiUsageHourlyFinder;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Manager\ApiUsageHourlyManager;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Repository\ApiUsageHourlyRepository;
use AnzuSystems\CommonBundle\Domain\User\CurrentAnzuUserProvider;
use AnzuSystems\CommonBundle\Log\Finder\ApiLogFinder;
use AnzuSystems\CommonBundle\Log\Resolver\UserAgentFamilyResolver;
use AnzuSystems\CommonBundle\Util\ResourceLocker;
use AnzuSystems\SerializerBundle\Serializer;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();

    $services
        ->defaults()
        ->autowire(false)
        ->autoconfigure(false)
    ;

    $services->set(ApiUsageHourlyRepository::class)
        ->arg('$registry', service(ManagerRegistry::class))
        ->arg('$entityClass', null)
        ->tag('doctrine.repository_service')
    ;

    $services->set(ApiUsageHourlyManager::class)
        ->call('setCurrentAnzuUserProvider', [service(CurrentAnzuUserProvider::class)])
        ->call('setEntityManager', [service(EntityManagerInterface::class)])
    ;

    $services->set(ApiUsageHourlyFactory::class)
        ->arg('$entityClass', null)
        ->arg('$userAgentFamilyResolver', service(UserAgentFamilyResolver::class))
        ->arg('$serializer', service(Serializer::class))
    ;

    $services->set(ApiUsageProcessLock::class)
        ->arg('$resourceLocker', service(ResourceLocker::class))
        ->public()
    ;

    $services->set(ApiUsageProcessFacade::class)
        ->arg('$apiLogFinder', service(ApiLogFinder::class))
        ->arg('$apiUsageHourlyFactory', service(ApiUsageHourlyFactory::class))
        ->arg('$apiUsageHourlyManager', service(ApiUsageHourlyManager::class))
        ->arg('$apiUsageHourlyRepository', service(ApiUsageHourlyRepository::class))
        ->arg('$apiUsageProcessLock', service(ApiUsageProcessLock::class))
        ->arg('$anomalyDetector', service(ApiUsageAnomalyDetectorInterface::class)->nullOnInvalid())
        ->arg('$usageHourlyRetentionDays', null)
    ;

    $services->set(ApiUsageHourlyFinder::class)
        ->arg('$apiUsageHourlyRepository', service(ApiUsageHourlyRepository::class))
    ;

    $services->set(ProcessApiUsageCommand::class)
        ->arg('$apiUsageProcessFacade', service(ApiUsageProcessFacade::class))
        ->arg('$appLogger', service('monolog.logger'))
        ->tag('console.command')
    ;
};
