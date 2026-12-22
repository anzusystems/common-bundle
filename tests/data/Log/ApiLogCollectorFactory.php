<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Data\Log;

use AnzuSystems\CommonBundle\Log\Collector\ApiLogCollector;
use AnzuSystems\CommonBundle\Messenger\Message\ApiLogMessage;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use UnexpectedValueException;

final class ApiLogCollectorFactory
{
    private const string TRANSPORT_NAME = 'api_log';

    public static function create(
        InMemoryTransport $transport,
        bool $enabled = true,
        RequestStack $requestStack = new RequestStack(),
    ): ApiLogCollector {
        return new ApiLogCollector(
            messageBus: new MessageBus([new SendMessageMiddleware(new SendersLocator(
                [ApiLogMessage::class => [self::TRANSPORT_NAME]],
                new ServiceLocator([self::TRANSPORT_NAME => static fn (): InMemoryTransport => $transport]),
            ))]),
            requestStack: $requestStack,
            enabled: $enabled,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function getSentRecords(InMemoryTransport $transport): array
    {
        return array_map(
            static fn (Envelope $envelope): array => self::getMessage($envelope)->record,
            $transport->getSent() |> array_values(...),
        );
    }

    private static function getMessage(Envelope $envelope): ApiLogMessage
    {
        $message = $envelope->getMessage();
        if ($message instanceof ApiLogMessage) {
            return $message;
        }

        throw new UnexpectedValueException(sprintf('Unexpected message "%s".', get_debug_type($message)));
    }
}
