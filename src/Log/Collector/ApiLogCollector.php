<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Collector;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailure;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Log\Model\ApiLogSubject;
use AnzuSystems\CommonBundle\Log\Model\ApiLogToolCall;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Messenger\Message\ApiLogMessage;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogConnectionOperation;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;
use AnzuSystems\Contracts\AnzuApp;
use DateTimeImmutable;
use LogicException;
use MongoDB\BSON\ObjectId;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;

final class ApiLogCollector implements ResetInterface
{
    public const string ENABLED_PARAM = 'anzu_systems_common.api_log.enabled';

    private const string COUNTRY_HEADER = 'CF-IPCountry';
    private const string ASN_HEADER = 'X-Client-Asn';
    private const string COUNTRY_PATTERN = '/^[A-Z0-9]{2}$/';

    /**
     * @var list<ApiLog>
     */
    private array $recorded = [];

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RequestStack $requestStack,
        private readonly bool $enabled,
    ) {
    }

    public function recordToolCall(
        ApiLogToolCall $toolCall,
        ApiLogOutcome $outcome,
        ?string $errorCode,
        ?string $error,
        ?int $responseBytes,
    ): void {
        $apiLog = $this->createToolCallApiLog(toolCall: $toolCall, event: ApiLogEvent::ToolCall, outcome: $outcome);
        $apiLog->errorCode = $errorCode;
        $apiLog->error = $error;
        $apiLog->responseBytes = $responseBytes;
        $this->record($apiLog);
    }

    public function recordConfirmation(ApiLogToolCall $toolCall): void
    {
        $this->record($this->createToolCallApiLog(
            toolCall: $toolCall,
            event: ApiLogEvent::Confirmation,
            outcome: ApiLogOutcome::Confirmation,
        ));
    }

    /**
     * @param array<string, mixed>|null $params
     */
    public function recordRejected(
        ApiLogEvent $event,
        ?int $userId,
        ?McpConnection $connection,
        ?string $operation = null,
        ?array $params = null,
        ?int $durationMs = null,
        ?string $errorCode = null,
    ): void {
        $apiLog = $this->createApiLog(
            channel: $this->resolveChannel($connection),
            event: $event,
            outcome: match ($event) {
                ApiLogEvent::RateLimited => ApiLogOutcome::Limited,
                ApiLogEvent::AccessDenied => ApiLogOutcome::Denied,
                default => throw new LogicException(sprintf('The API log event "%s" is not a rejection.', $event->value)),
            },
            userId: $userId,
            connection: $connection,
        );
        $apiLog->operation = $operation;
        $apiLog->params = $params;
        $apiLog->durationMs = $durationMs;
        $apiLog->errorCode = $errorCode;
        $this->record($apiLog);
    }

    public function recordAuthFailure(ApiLogAuthFailure $authFailure): void
    {
        $apiLog = $this->createApiLog(
            channel: $authFailure->channel,
            event: ApiLogEvent::AuthFailure,
            outcome: ApiLogOutcome::Unauthenticated,
            userId: $authFailure->userId,
            connection: $authFailure->connection,
        );
        $apiLog->failureReason = $authFailure->failureReason;
        $apiLog->tokenKind = $authFailure->tokenKind;
        $apiLog->params = $authFailure->params;
        $this->record($apiLog);
    }

    /**
     * @param array<string, mixed>|null $params
     */
    public function recordConnectionEvent(
        McpConnection $connection,
        int $userId,
        ApiLogConnectionOperation $operation,
        ?array $params = null,
    ): void {
        $apiLog = $this->createApiLog(
            channel: $this->resolveChannel($connection),
            event: ApiLogEvent::Connection,
            outcome: ApiLogOutcome::Ok,
            userId: $userId,
            connection: $connection,
        );
        $apiLog->operation = $operation->value;
        $apiLog->params = $params;
        $this->record($apiLog);
    }

    public function sendRecorded(Request $request, Response $response): void
    {
        $recorded = $this->recorded;
        $this->recorded = [];
        foreach ($recorded as $apiLog) {
            $apiLog->httpStatus = $response->getStatusCode();
            $apiLog->ip = $request->getClientIp();
            $apiLog->country = $this->resolveCountry($request);
            $apiLog->asn = $this->resolveAsn($request);
            $apiLog->userAgent = $request->headers->get('User-Agent');
            $this->send($apiLog);
        }
    }

    public function reset(): void
    {
        $this->recorded = [];
    }

    private function createToolCallApiLog(ApiLogToolCall $toolCall, ApiLogEvent $event, ApiLogOutcome $outcome): ApiLog
    {
        $apiLog = $this->createApiLog(
            channel: $this->resolveChannel($toolCall->connection),
            event: $event,
            outcome: $outcome,
            userId: $toolCall->userId,
            connection: $toolCall->connection,
        );
        $apiLog->operation = $toolCall->operation;
        $apiLog->params = $toolCall->params;
        $apiLog->client = $toolCall->client;
        $apiLog->write = $toolCall->write;
        $apiLog->durationMs = $toolCall->durationMs;

        return $apiLog;
    }

    private function createApiLog(
        ApiLogChannel $channel,
        ApiLogEvent $event,
        ApiLogOutcome $outcome,
        ?int $userId,
        ?McpConnection $connection,
    ): ApiLog {
        $datetime = new DateTimeImmutable();
        $apiLog = new ApiLog(
            id: (string) new ObjectId(),
            datetime: $datetime,
            channel: $channel,
            event: $event,
            outcome: $outcome,
            contextId: AnzuApp::getContextId(),
        );
        $apiLog->userId = $userId;
        if (is_int($userId)) {
            $apiLog->subject = new ApiLogSubject(type: ApiLogSubjectType::User, id: $userId);
        }
        if ($connection instanceof McpConnection) {
            $apiLog->credential = ApiLogCredential::createFromConnection($connection);
        }

        return $apiLog;
    }

    private function resolveChannel(?McpConnection $connection): ApiLogChannel
    {
        return $connection->channel ?? ApiLogChannel::Default;
    }

    private function record(ApiLog $apiLog): void
    {
        if (false === $this->enabled) {
            return;
        }
        if (null === $this->requestStack->getMainRequest()) {
            $this->send($apiLog);

            return;
        }
        $this->recorded[] = $apiLog;
    }

    private function send(ApiLog $apiLog): void
    {
        $this->messageBus->dispatch(new ApiLogMessage(id: $apiLog->id, record: $apiLog->toRecord()));
    }

    private function resolveCountry(Request $request): ?string
    {
        $country = (string) $request->headers->get(self::COUNTRY_HEADER);
        if (1 === preg_match(self::COUNTRY_PATTERN, $country)) {
            return $country;
        }

        return null;
    }

    private function resolveAsn(Request $request): ?int
    {
        $asn = filter_var($request->headers->get(self::ASN_HEADER), FILTER_VALIDATE_INT);

        return is_int($asn) ? $asn : null;
    }
}
