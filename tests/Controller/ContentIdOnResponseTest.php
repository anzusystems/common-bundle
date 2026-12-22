<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Controller;

use AnzuSystems\CommonBundle\Helper\StringHelper;
use AnzuSystems\CommonBundle\Kernel\AnzuKernel;
use AnzuSystems\Contracts\AnzuApp;
use JsonException;
use Symfony\Component\HttpFoundation\Request;

final class ContentIdOnResponseTest extends AbstractControllerTest
{
    /**
     * @throws JsonException
     */
    public function testContextId(): void
    {
        $this->get(uri: '/something');

        $this->assertTrue(self::$client->getResponse()->headers->has(AnzuKernel::CONTEXT_IDENTITY_HEADER));
        $this->assertSame(
            AnzuApp::getContextId(),
            self::$client->getResponse()->headers->get(AnzuKernel::CONTEXT_IDENTITY_HEADER),
        );
    }

    /**
     * @dataProvider requestContextIdProvider
     */
    public function testContextIdOfTheRequestIsKeptOnlyAsAValidUuid(string $requestContextId, bool $expectedKept): void
    {
        self::$client->request(method: Request::METHOD_GET, uri: '/something', server: ['HTTP_X_CONTEXT_ID' => $requestContextId]);

        $contextId = (string) self::$client->getResponse()->headers->get(AnzuKernel::CONTEXT_IDENTITY_HEADER);
        $this->assertTrue(uuid_is_valid($contextId));
        $this->assertSame($expectedKept, StringHelper::isSame($requestContextId, $contextId));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function requestContextIdProvider(): array
    {
        return [
            'valid UUID' => ['0190b1c2-7e1a-7c00-8000-0123456789ab', true],
            'text' => ['my-context', false],
            'invalid UTF-8' => ["\xFF\xFE", false],
            'empty' => ['', false],
        ];
    }
}
