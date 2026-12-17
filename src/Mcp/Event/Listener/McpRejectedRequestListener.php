<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Mcp\Event\Listener;

use AnzuSystems\CommonBundle\Domain\User\CurrentAnzuUserProvider;
use AnzuSystems\CommonBundle\Helper\StringHelper;
use AnzuSystems\CommonBundle\Log\Collector\ApiLogCollector;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnectionProviderInterface;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\Contracts\AnzuApp;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class McpRejectedRequestListener
{
    // symfony/mcp-bundle RouteLoader names the endpoint route so.
    public const string ROUTE_NAME_FORMAT = '_mcp_endpoint_%s';

    private const string ROUTE_ATTRIBUTE = '_route';
    private const string LIMITER_KEY_FORMAT = '%s:%s';

    public function __construct(
        private ApiLogCollector $apiLogCollector,
        private CurrentAnzuUserProvider $currentUserProvider,
        private string $routeName,
        private ?McpConnectionProviderInterface $connectionProvider = null,
        private ?RateLimiterFactoryInterface $rejectedRequestRateLimiter = null,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (false === $event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (StringHelper::isNotSame($this->routeName, (string) $request->attributes->get(self::ROUTE_ATTRIBUTE))) {
            return;
        }
        $apiLogEvent = match ($event->getResponse()->getStatusCode()) {
            Response::HTTP_FORBIDDEN => ApiLogEvent::AccessDenied,
            Response::HTTP_TOO_MANY_REQUESTS => ApiLogEvent::RateLimited,
            default => null,
        };
        if (null === $apiLogEvent) {
            return;
        }
        $userId = $this->resolveUserId();
        if (false === $this->isAccepted(apiLogEvent: $apiLogEvent, userId: $userId, request: $request)) {
            return;
        }
        $connection = $this->connectionProvider?->provideConnection();
        if ($apiLogEvent->is(ApiLogEvent::AccessDenied)) {
            $this->apiLogCollector->recordAccessDenied($userId, $connection);

            return;
        }
        $this->apiLogCollector->recordRateLimited($userId, $connection);
    }

    private function isAccepted(ApiLogEvent $apiLogEvent, ?int $userId, Request $request): bool
    {
        if (null === $this->rejectedRequestRateLimiter) {
            return true;
        }
        $key = sprintf(self::LIMITER_KEY_FORMAT, $apiLogEvent->value, $userId ?? $request->getClientIp());
        try {
            return $this->rejectedRequestRateLimiter->create($key)->consume()->isAccepted();
        } catch (LockAcquiringException|LockReleasingException) {
            // The limit only guards the log; an unavailable lock must not drop the record.
            return true;
        }
    }

    private function resolveUserId(): ?int
    {
        $userId = $this->currentUserProvider->getCurrentUser()->getId();
        if (AnzuApp::getUserIdAnonymous() === $userId) {
            return null;
        }

        return $userId;
    }
}
