<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Entity;

use AnzuSystems\CommonBundle\Log\Model\ApiLogClient;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\Contracts\Entity\Interfaces\IdentifiableInterface;
use AnzuSystems\Contracts\Entity\Traits\IdentityIntTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\MappedSuperclass]
abstract class AbstractApiUsageHourly implements IdentifiableInterface
{
    use IdentityIntTrait;

    // Enum columns of the unique key stay short: 255 utf8mb4 characters each exceed the 3 072-byte InnoDB key.
    public const int ENUM_MAX_LENGTH = 32;
    public const int OPERATION_MAX_LENGTH = 128;
    public const int CREDENTIAL_NAME_MAX_LENGTH = 255;
    public const int CREDENTIAL_CLIENT_ID_MAX_LENGTH = 255;
    // The SQL digest of an hour sums these fields, getDigestCounters() the same counters: a counter missing in one of
    // them makes the digests always differ, and every run rewrites the recent hours.
    public const array DIGEST_COUNTER_FIELDS = [
        'calls',
        'writes',
        'confirmations',
        'errors',
        'denied',
        'limited',
        'authFailures',
        'unknownTokenFailures',
        'distinctIps',
    ];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    protected DateTimeImmutable $hour;

    #[ORM\Column(length: self::ENUM_MAX_LENGTH, enumType: ApiLogChannel::class)]
    protected ApiLogChannel $channel = ApiLogChannel::Default;

    #[ORM\Column(length: self::ENUM_MAX_LENGTH, nullable: true, enumType: ApiLogSubjectType::class)]
    protected ?ApiLogSubjectType $subjectType = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    protected ?int $subjectId = null;

    #[ORM\Column(length: self::ENUM_MAX_LENGTH, nullable: true, enumType: McpAuthMethod::class)]
    protected ?McpAuthMethod $credentialType = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    protected ?int $credentialId = null;

    #[ORM\Column(length: self::OPERATION_MAX_LENGTH, nullable: true)]
    protected ?string $operation = null;

    // Names that differ only in letter case or accents are different clients, as in PHP and in the API log.
    #[ORM\Column(length: self::CREDENTIAL_NAME_MAX_LENGTH, nullable: true, options: ['collation' => 'utf8mb4_bin'])]
    protected ?string $credentialName = null;

    #[ORM\Column(length: self::CREDENTIAL_CLIENT_ID_MAX_LENGTH, nullable: true)]
    protected ?string $credentialClientId = null;

    #[ORM\Column(length: ApiLogClient::NAME_MAX_LENGTH, nullable: true)]
    protected ?string $clientName = null;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $calls = 0;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $writes = 0;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $confirmations = 0;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $errors = 0;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $denied = 0;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $limited = 0;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $authFailures = 0;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $unknownTokenFailures = 0;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $distinctIps = 0;

    #[ORM\Column(type: Types::INTEGER)]
    protected int $durationMsMax = 0;

    #[ORM\Column(type: Types::BIGINT)]
    protected int $durationMsSum = 0;

    #[ORM\Column(type: Types::BIGINT)]
    protected int $responseBytesSum = 0;

    /**
     * @var array<string, list<array{value: string|null, count: int}>>
     */
    #[ORM\Column(type: Types::JSON)]
    protected array $breakdown = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    protected DateTimeImmutable $lastSeenAt;

    public function __construct()
    {
        $this->hour = new DateTimeImmutable();
        $this->lastSeenAt = $this->hour;
    }

    public function getDigestCounters(): int
    {
        return $this->calls + $this->writes + $this->confirmations + $this->errors + $this->denied + $this->limited
            + $this->authFailures + $this->unknownTokenFailures + $this->distinctIps;
    }

    public function hasCounts(): bool
    {
        return $this->calls > 0
            || $this->writes > 0
            || $this->confirmations > 0
            || $this->errors > 0
            || $this->denied > 0
            || $this->limited > 0
            || $this->authFailures > 0
            || $this->unknownTokenFailures > 0;
    }

    public function getHour(): DateTimeImmutable
    {
        return $this->hour;
    }

    public function setHour(DateTimeImmutable $hour): static
    {
        $this->hour = $hour;

        return $this;
    }

    public function getChannel(): ApiLogChannel
    {
        return $this->channel;
    }

    public function setChannel(ApiLogChannel $channel): static
    {
        $this->channel = $channel;

        return $this;
    }

    public function getSubjectType(): ?ApiLogSubjectType
    {
        return $this->subjectType;
    }

    public function setSubjectType(?ApiLogSubjectType $subjectType): static
    {
        $this->subjectType = $subjectType;

        return $this;
    }

    public function getSubjectId(): ?int
    {
        return $this->subjectId;
    }

    public function setSubjectId(?int $subjectId): static
    {
        $this->subjectId = $subjectId;

        return $this;
    }

    public function getCredentialType(): ?McpAuthMethod
    {
        return $this->credentialType;
    }

    public function setCredentialType(?McpAuthMethod $credentialType): static
    {
        $this->credentialType = $credentialType;

        return $this;
    }

    public function getCredentialId(): ?int
    {
        return $this->credentialId;
    }

    public function setCredentialId(?int $credentialId): static
    {
        $this->credentialId = $credentialId;

        return $this;
    }

    public function getOperation(): ?string
    {
        return $this->operation;
    }

    public function setOperation(?string $operation): static
    {
        $this->operation = $operation;

        return $this;
    }

    public function getCredentialName(): ?string
    {
        return $this->credentialName;
    }

    public function setCredentialName(?string $credentialName): static
    {
        $this->credentialName = $credentialName;

        return $this;
    }

    public function getCredentialClientId(): ?string
    {
        return $this->credentialClientId;
    }

    public function setCredentialClientId(?string $credentialClientId): static
    {
        $this->credentialClientId = $credentialClientId;

        return $this;
    }

    public function getClientName(): ?string
    {
        return $this->clientName;
    }

    public function setClientName(?string $clientName): static
    {
        $this->clientName = $clientName;

        return $this;
    }

    public function getCalls(): int
    {
        return $this->calls;
    }

    public function setCalls(int $calls): static
    {
        $this->calls = $calls;

        return $this;
    }

    public function getWrites(): int
    {
        return $this->writes;
    }

    public function setWrites(int $writes): static
    {
        $this->writes = $writes;

        return $this;
    }

    public function getConfirmations(): int
    {
        return $this->confirmations;
    }

    public function setConfirmations(int $confirmations): static
    {
        $this->confirmations = $confirmations;

        return $this;
    }

    public function getErrors(): int
    {
        return $this->errors;
    }

    public function setErrors(int $errors): static
    {
        $this->errors = $errors;

        return $this;
    }

    public function getDenied(): int
    {
        return $this->denied;
    }

    public function setDenied(int $denied): static
    {
        $this->denied = $denied;

        return $this;
    }

    public function getLimited(): int
    {
        return $this->limited;
    }

    public function setLimited(int $limited): static
    {
        $this->limited = $limited;

        return $this;
    }

    public function getAuthFailures(): int
    {
        return $this->authFailures;
    }

    public function setAuthFailures(int $authFailures): static
    {
        $this->authFailures = $authFailures;

        return $this;
    }

    public function getUnknownTokenFailures(): int
    {
        return $this->unknownTokenFailures;
    }

    public function setUnknownTokenFailures(int $unknownTokenFailures): static
    {
        $this->unknownTokenFailures = $unknownTokenFailures;

        return $this;
    }

    public function getDistinctIps(): int
    {
        return $this->distinctIps;
    }

    public function setDistinctIps(int $distinctIps): static
    {
        $this->distinctIps = $distinctIps;

        return $this;
    }

    public function getDurationMsMax(): int
    {
        return $this->durationMsMax;
    }

    public function setDurationMsMax(int $durationMsMax): static
    {
        $this->durationMsMax = $durationMsMax;

        return $this;
    }

    public function getDurationMsSum(): int
    {
        return $this->durationMsSum;
    }

    public function setDurationMsSum(int $durationMsSum): static
    {
        $this->durationMsSum = $durationMsSum;

        return $this;
    }

    public function getResponseBytesSum(): int
    {
        return $this->responseBytesSum;
    }

    public function setResponseBytesSum(int $responseBytesSum): static
    {
        $this->responseBytesSum = $responseBytesSum;

        return $this;
    }

    /**
     * @return array<string, list<array{value: string|null, count: int}>>
     */
    public function getBreakdown(): array
    {
        return $this->breakdown;
    }

    /**
     * @param array<string, list<array{value: string|null, count: int}>> $breakdown
     */
    public function setBreakdown(array $breakdown): static
    {
        $this->breakdown = $breakdown;

        return $this;
    }

    public function getLastSeenAt(): DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(DateTimeImmutable $lastSeenAt): static
    {
        $this->lastSeenAt = $lastSeenAt;

        return $this;
    }
}
