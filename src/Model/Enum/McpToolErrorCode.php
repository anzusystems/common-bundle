<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Model\Enum;

use AnzuSystems\Contracts\Model\Enum\BaseEnumTrait;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;

enum McpToolErrorCode: string implements EnumInterface
{
    use BaseEnumTrait;

    case ToolNotGranted = 'toolNotGranted';
    case AccessDenied = 'accessDenied';
    case WriteLimitExceeded = 'writeLimitExceeded';
    case Rejected = 'rejected';
    case InvalidInput = 'invalidInput';
    case BackendError = 'backendError';
    case InternalError = 'internalError';
    case ToolError = 'toolError';

    public const McpToolErrorCode Default = self::InternalError;

    public function getOutcome(): ApiLogOutcome
    {
        return match ($this) {
            self::ToolNotGranted, self::AccessDenied => ApiLogOutcome::Denied,
            self::WriteLimitExceeded => ApiLogOutcome::Limited,
            self::Rejected, self::InvalidInput, self::BackendError, self::InternalError, self::ToolError => ApiLogOutcome::Error,
        };
    }
}
