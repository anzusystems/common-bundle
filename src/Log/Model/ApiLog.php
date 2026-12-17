<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model;

use AnzuSystems\CommonBundle\Helper\MongoHelper;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Serializer\Handler\Handlers\RawObjectHandler;
use AnzuSystems\SerializerBundle\Attributes\Serialize;
use DateTimeImmutable;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use UnexpectedValueException;

final class ApiLog
{
    public const string COLLECTION_NAME = 'apiLogs';
    public const int RETENTION_DAYS = 31;
    public const int PARAMS_TEXT_MAX_LENGTH = 1_000;
    public const int ERROR_MAX_LENGTH = 500;
    public const int USER_AGENT_MAX_LENGTH = 300;
    public const int PARAMS_MAX_BYTES = 16_384;
    public const string PARAMS_TRUNCATED_KEY = '_truncatedBytes';

    public const string KEY_TYPE = 'type';
    public const string KEY_ID = 'id';
    public const string KEY_NAME = 'name';
    public const string KEY_CLIENT_ID = 'clientId';
    public const string KEY_VERSION = 'version';

    public const string FIELD_ID = MongoHelper::FIELD_ID;
    public const string FIELD_DATETIME = 'datetime';
    public const string FIELD_CHANNEL = 'channel';
    public const string FIELD_EVENT = 'event';
    public const string FIELD_CONTEXT_ID = 'contextId';
    public const string FIELD_SUBJECT = 'subject';
    public const string FIELD_SUBJECT_TYPE = self::FIELD_SUBJECT . '.' . self::KEY_TYPE;
    public const string FIELD_SUBJECT_ID = self::FIELD_SUBJECT . '.' . self::KEY_ID;
    public const string FIELD_USER_ID = 'userId';
    public const string FIELD_CREDENTIAL = 'credential';
    public const string FIELD_CREDENTIAL_TYPE = self::FIELD_CREDENTIAL . '.' . self::KEY_TYPE;
    public const string FIELD_CREDENTIAL_ID = self::FIELD_CREDENTIAL . '.' . self::KEY_ID;
    public const string FIELD_CREDENTIAL_NAME = self::FIELD_CREDENTIAL . '.' . self::KEY_NAME;
    public const string FIELD_CREDENTIAL_CLIENT_ID = self::FIELD_CREDENTIAL . '.' . self::KEY_CLIENT_ID;
    public const string FIELD_CLIENT = 'client';
    public const string FIELD_CLIENT_NAME = self::FIELD_CLIENT . '.' . self::KEY_NAME;
    public const string FIELD_CLIENT_VERSION = self::FIELD_CLIENT . '.' . self::KEY_VERSION;
    public const string FIELD_OPERATION = 'operation';
    public const string FIELD_PARAMS = 'params';
    public const string FIELD_OUTCOME = 'outcome';
    public const string FIELD_HTTP_STATUS = 'httpStatus';
    public const string FIELD_ERROR_CODE = 'errorCode';
    public const string FIELD_ERROR = 'error';
    public const string FIELD_FAILURE_REASON = 'failureReason';
    public const string FIELD_TOKEN_KIND = 'tokenKind';
    public const string FIELD_WRITE = 'write';
    public const string FIELD_DURATION_MS = 'durationMs';
    public const string FIELD_RESPONSE_BYTES = 'responseBytes';
    public const string FIELD_IP = 'ip';
    public const string FIELD_COUNTRY = 'country';
    public const string FIELD_ASN = 'asn';
    public const string FIELD_USER_AGENT = 'userAgent';

    private const int PARAMS_JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
    private const string MILLISECONDS_FORMAT = 'Uv';

    #[Serialize]
    public ?int $userId = null;
    public ?ApiLogSubject $subject = null;

    #[Serialize]
    public ?ApiLogCredential $credential = null;

    #[Serialize]
    public ?ApiLogClient $client = null;

    #[Serialize]
    public ?string $operation = null;

    /**
     * @var array<array-key, mixed>|null
     */
    #[Serialize(handler: RawObjectHandler::class)]
    public ?array $params = null {
        set => null === $value ? null : $this->limitParams($value);
    }

    #[Serialize]
    public ?int $httpStatus = null;

    #[Serialize]
    public ?string $errorCode = null;

    #[Serialize]
    public ?string $error = null {
        set => null === $value ? null : mb_substr(string: $value, start: 0, length: self::ERROR_MAX_LENGTH);
    }

    #[Serialize]
    public ?string $failureReason = null;

    #[Serialize]
    public ?string $tokenKind = null;

    #[Serialize]
    public ?bool $write = null;

    #[Serialize]
    public ?int $durationMs = null;

    #[Serialize]
    public ?int $responseBytes = null;

    #[Serialize]
    public ?string $ip = null;

    #[Serialize]
    public ?string $country = null;

    #[Serialize]
    public ?int $asn = null;

    #[Serialize]
    public ?string $userAgent = null {
        set => null === $value ? null : mb_substr(string: $value, start: 0, length: self::USER_AGENT_MAX_LENGTH);
    }

    public function __construct(
        #[Serialize]
        public readonly string $id,
        #[Serialize]
        public readonly DateTimeImmutable $datetime,
        #[Serialize]
        public readonly ApiLogChannel $channel,
        #[Serialize]
        public readonly ApiLogEvent $event,
        #[Serialize]
        public readonly ApiLogOutcome $outcome,
        #[Serialize]
        public readonly string $contextId,
    ) {
    }

    /**
     * @param array<string, mixed> $document
     */
    public static function createFromDocument(array $document): self
    {
        $datetime = $document[self::FIELD_DATETIME];
        if (false === $datetime instanceof UTCDateTime) {
            throw new UnexpectedValueException(sprintf('The API log document has no "%s" date.', self::FIELD_DATETIME));
        }

        return new self(
            id: (string) $document[self::FIELD_ID],
            datetime: DateTimeImmutable::createFromInterface($datetime->toDateTime()),
            channel: ApiLogChannel::from((string) $document[self::FIELD_CHANNEL]),
            event: ApiLogEvent::from((string) $document[self::FIELD_EVENT]),
            outcome: ApiLogOutcome::from((string) $document[self::FIELD_OUTCOME]),
            contextId: (string) $document[self::FIELD_CONTEXT_ID],
        )->fillFromDocument($document);
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    public static function createDocument(string $id, array $record): array
    {
        return [
            self::FIELD_ID => new ObjectId($id),
            ...$record,
            self::FIELD_DATETIME => new UTCDateTime((int) $record[self::FIELD_DATETIME]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toRecord(): array
    {
        return [
            self::FIELD_DATETIME => (int) $this->datetime->format(self::MILLISECONDS_FORMAT),
            self::FIELD_CHANNEL => $this->channel->value,
            self::FIELD_EVENT => $this->event->value,
            self::FIELD_CONTEXT_ID => $this->contextId,
            self::FIELD_SUBJECT => $this->createSubjectRecord(),
            self::FIELD_USER_ID => $this->userId,
            self::FIELD_CREDENTIAL => $this->createCredentialRecord(),
            self::FIELD_CLIENT => $this->createClientRecord(),
            self::FIELD_OPERATION => $this->operation,
            self::FIELD_PARAMS => $this->params,
            self::FIELD_OUTCOME => $this->outcome->value,
            self::FIELD_HTTP_STATUS => $this->httpStatus,
            self::FIELD_ERROR_CODE => $this->errorCode,
            self::FIELD_ERROR => $this->error,
            self::FIELD_FAILURE_REASON => $this->failureReason,
            self::FIELD_TOKEN_KIND => $this->tokenKind,
            self::FIELD_WRITE => $this->write,
            self::FIELD_DURATION_MS => $this->durationMs,
            self::FIELD_RESPONSE_BYTES => $this->responseBytes,
            self::FIELD_IP => $this->ip,
            self::FIELD_COUNTRY => $this->country,
            self::FIELD_ASN => $this->asn,
            self::FIELD_USER_AGENT => $this->userAgent,
        ];
    }

    /**
     * @param array<string, mixed> $document
     */
    private function fillFromDocument(array $document): self
    {
        $this->subject = $this->readSubject($document[self::FIELD_SUBJECT] ?? null);
        $this->userId = $this->readInt($document, self::FIELD_USER_ID);
        $this->credential = $this->readCredential($document[self::FIELD_CREDENTIAL] ?? null);
        $this->client = $this->readClient($document[self::FIELD_CLIENT] ?? null);
        $this->operation = $this->readString($document, self::FIELD_OPERATION);
        $params = $document[self::FIELD_PARAMS] ?? null;
        $this->params = is_array($params) ? $params : null;
        $this->httpStatus = $this->readInt($document, self::FIELD_HTTP_STATUS);
        $this->errorCode = $this->readString($document, self::FIELD_ERROR_CODE);
        $this->error = $this->readString($document, self::FIELD_ERROR);
        $this->failureReason = $this->readString($document, self::FIELD_FAILURE_REASON);
        $this->tokenKind = $this->readString($document, self::FIELD_TOKEN_KIND);
        $write = $document[self::FIELD_WRITE] ?? null;
        $this->write = is_bool($write) ? $write : null;
        $this->durationMs = $this->readInt($document, self::FIELD_DURATION_MS);
        $this->responseBytes = $this->readInt($document, self::FIELD_RESPONSE_BYTES);
        $this->ip = $this->readString($document, self::FIELD_IP);
        $this->country = $this->readString($document, self::FIELD_COUNTRY);
        $this->asn = $this->readInt($document, self::FIELD_ASN);
        $this->userAgent = $this->readString($document, self::FIELD_USER_AGENT);

        return $this;
    }

    private function readSubject(mixed $subject): ?ApiLogSubject
    {
        if (false === is_array($subject)) {
            return null;
        }

        return new ApiLogSubject(
            type: ApiLogSubjectType::from((string) $subject[self::KEY_TYPE]),
            id: (int) $subject[self::KEY_ID],
        );
    }

    private function readCredential(mixed $credential): ?ApiLogCredential
    {
        if (false === is_array($credential)) {
            return null;
        }

        return new ApiLogCredential(
            type: McpAuthMethod::from((string) $credential[self::KEY_TYPE]),
            id: (int) $credential[self::KEY_ID],
            name: (string) $credential[self::KEY_NAME],
            clientId: $this->readString($credential, self::KEY_CLIENT_ID),
        );
    }

    private function readClient(mixed $client): ?ApiLogClient
    {
        if (false === is_array($client)) {
            return null;
        }

        return ApiLogClient::create(
            name: (string) $client[self::KEY_NAME],
            version: $this->readString($client, self::KEY_VERSION),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function readString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function readInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * @return array{type: string, id: int}|null
     */
    private function createSubjectRecord(): ?array
    {
        if (null === $this->subject) {
            return null;
        }

        return [
            self::KEY_TYPE => $this->subject->type->value,
            self::KEY_ID => $this->subject->id,
        ];
    }

    /**
     * @return array{type: string, id: int, name: string, clientId: string|null}|null
     */
    private function createCredentialRecord(): ?array
    {
        if (null === $this->credential) {
            return null;
        }

        return [
            self::KEY_TYPE => $this->credential->type->value,
            self::KEY_ID => $this->credential->id,
            self::KEY_NAME => $this->credential->name,
            self::KEY_CLIENT_ID => $this->credential->clientId,
        ];
    }

    /**
     * @return array{name: string, version: string|null}|null
     */
    private function createClientRecord(): ?array
    {
        if (null === $this->client) {
            return null;
        }

        return [
            self::KEY_NAME => $this->client->name,
            self::KEY_VERSION => $this->client->version,
        ];
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array<array-key, mixed>
     */
    private function limitParams(array $params): array
    {
        $truncated = $this->truncateTexts($params);
        $bytes = json_encode(value: $truncated, flags: self::PARAMS_JSON_FLAGS) |> strlen(...);
        if ($bytes > self::PARAMS_MAX_BYTES) {
            return [self::PARAMS_TRUNCATED_KEY => $bytes];
        }

        return $truncated;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private function truncateTexts(array $values): array
    {
        return array_map(
            fn (mixed $value): mixed => match (true) {
                is_string($value) => mb_substr(string: $value, start: 0, length: self::PARAMS_TEXT_MAX_LENGTH),
                is_array($value) => $this->truncateTexts($value),
                default => $value,
            },
            $values,
        );
    }
}
