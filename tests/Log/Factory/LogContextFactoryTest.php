<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\Factory;

use AnzuSystems\CommonBundle\Log\Factory\LogContextFactory;
use AnzuSystems\CommonBundle\Log\Helper\AuditLogResourceHelper;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use Symfony\Component\HttpFoundation\Request;

final class LogContextFactoryTest extends AnzuKernelTestCase
{
    private const string PATH = '/token';
    private const string BODY = '{"token":"secret"}';

    /**
     * @dataProvider contentProvider
     */
    public function testContentOfTheRequest(bool $excludeContent, string $expectedContent): void
    {
        $request = Request::create(uri: self::PATH, method: Request::METHOD_POST, content: self::BODY);
        if ($excludeContent) {
            AuditLogResourceHelper::excludeContentFromLogs($request);
        }

        $context = self::getContainer()->get(LogContextFactory::class)->buildFromRequest($request);

        self::assertSame($expectedContent, $context->getContent());
        self::assertSame(self::PATH, $context->getPath());
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function contentProvider(): array
    {
        return [
            'excluded content' => [true, ''],
            'whole body' => [false, self::BODY],
        ];
    }
}
