<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Mcp\Model\Decorator;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Mcp\Attribute\McpField;
use AnzuSystems\CommonBundle\Mcp\Log\McpLogger;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Serializer\Handler\Handlers\RawArrayHandler;
use AnzuSystems\SerializerBundle\Attributes\Serialize;
use MongoDB\BSON\UTCDateTime;

final class McpToolCallLogDecorator extends AbstractMcpLogDecorator
{
    private const string NO_CONNECTION_DESCRIPTION = 'Null for a call without an MCP connection or a record written before the field existed.';

    #[Serialize]
    public ?string $levelName {
        get => $this->readString($this->document, McpLogger::FIELD_LEVEL_NAME);
    }

    #[Serialize]
    public ?string $tool {
        get => $this->readString($this->document, McpLogger::FIELD_TOOL);
    }

    /**
     * @var array<string, mixed>
     */
    #[McpField(description: 'The arguments of the call. A record read from the API log has every text cut to its first ' . ApiLog::PARAMS_TEXT_MAX_LENGTH . ' characters without any mark, so a text of exactly that length is probably incomplete. Arguments longer than ' . ApiLog::PARAMS_MAX_BYTES . ' bytes of JSON or nested deeper than ' . ApiLog::PARAMS_MAX_DEPTH . ' levels are replaced there by {"' . ApiLog::PARAMS_TRUNCATED_KEY . '": length in bytes}.')]
    #[Serialize(handler: RawArrayHandler::class)]
    public array $params {
        get => $this->readArray($this->document, McpLogger::FIELD_PARAMS);
    }

    #[Serialize]
    public ?int $userId {
        get => $this->readInt($this->document, McpLogger::FIELD_USER_ID);
    }

    #[McpField(description: 'The name the MCP client reports about itself, not verified, null when it sent none. The connection fields name the connection the server verified.')]
    #[Serialize]
    public ?string $client {
        get => $this->readString($this->document, McpLogger::FIELD_CLIENT);
    }

    #[McpField(description: 'How the request authenticated, verified on the server: "' . McpAuthMethod::OAuth->value . '" or "' . McpAuthMethod::PersonalAccessToken->value . '". ' . self::NO_CONNECTION_DESCRIPTION)]
    #[Serialize]
    public ?string $connectionAuthMethod {
        get => $this->readString($this->document, McpLogger::FIELD_CONNECTION_AUTH_METHOD);
    }

    #[McpField(description: 'The id of the OAuth connection or of the personal access token the request authenticated with. ' . self::NO_CONNECTION_DESCRIPTION)]
    #[Serialize]
    public ?int $connectionId {
        get => $this->readInt($this->document, McpLogger::FIELD_CONNECTION_ID);
    }

    #[McpField(description: 'The client ID of the OAuth connection, the URL of its metadata document checked at the consent; null for a personal access token. ' . self::NO_CONNECTION_DESCRIPTION)]
    #[Serialize]
    public ?string $connectionClientId {
        get => $this->readString($this->document, McpLogger::FIELD_CONNECTION_CLIENT_ID);
    }

    #[McpField(description: 'The client name of the OAuth consent, or the name of the personal access token. ' . self::NO_CONNECTION_DESCRIPTION)]
    #[Serialize]
    public ?string $connectionClientName {
        get => $this->readString($this->document, McpLogger::FIELD_CONNECTION_CLIENT_NAME);
    }

    #[Serialize]
    public ?string $contextId {
        get => $this->readString($this->document, McpLogger::FIELD_CONTEXT_ID);
    }

    #[Serialize]
    public ?int $durationMs {
        get => $this->readInt($this->document, McpLogger::FIELD_DURATION_MS);
    }

    #[McpField(description: self::TRUNCATED_DESCRIPTION . ' An error read from the API log is cut to its first ' . ApiLog::ERROR_MAX_LENGTH . ' characters without that ending, so one of exactly that length is probably incomplete.')]
    #[Serialize]
    public ?string $error {
        get => $this->readTruncated($this->document, McpLogger::FIELD_ERROR);
    }

    public static function createFromApiLog(ApiLog $apiLog): self
    {
        return new self([
            McpLogger::FIELD_DATETIME => new UTCDateTime($apiLog->datetime),
            McpLogger::FIELD_LEVEL_NAME => null === $apiLog->error ? McpLogger::LEVEL_NAME_INFO : McpLogger::LEVEL_NAME_ERROR,
            McpLogger::FIELD_TOOL => $apiLog->operation,
            McpLogger::FIELD_PARAMS => $apiLog->params ?? [],
            McpLogger::FIELD_USER_ID => $apiLog->userId,
            McpLogger::FIELD_CLIENT => $apiLog->client?->name,
            McpLogger::FIELD_CONNECTION_AUTH_METHOD => $apiLog->credential?->type->value,
            McpLogger::FIELD_CONNECTION_ID => $apiLog->credential?->id,
            McpLogger::FIELD_CONNECTION_CLIENT_ID => $apiLog->credential?->clientId,
            McpLogger::FIELD_CONNECTION_CLIENT_NAME => $apiLog->credential?->name,
            McpLogger::FIELD_CONTEXT_ID => $apiLog->contextId,
            McpLogger::FIELD_DURATION_MS => $apiLog->durationMs,
            McpLogger::FIELD_ERROR => $apiLog->error,
        ]);
    }
}
