<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Event\Listener;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogAuthFailure;
use AnzuSystems\CommonBundle\Mcp\Security\McpConnection;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogAuthFailureTestException;
use AnzuSystems\CommonBundle\Tests\Data\Log\ApiLogTestTrait;
use AnzuSystems\CommonBundle\Tests\Data\Security\TestHeaderAuthenticator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

final class ApiLogAuthFailureListenerTest extends AnzuKernelTestCase
{
    use ApiLogTestTrait;

    private const string FAILURE_REASON = 'revokedToken';
    private const string TOKEN_KIND = 'oauthAccessToken';
    private const int CONNECTION_ID = 12;
    private const int USER_ID = 7;
    private const string FIREWALL = 'main';

    protected function setUp(): void
    {
        $this->clearApiLogs();
    }

    public function testExceptionWithARecordIsWritten(): void
    {
        $this->dispatchLoginFailure(ApiLogAuthFailureTestException::create(new ApiLogAuthFailure(
            channel: ApiLogChannel::Mcp,
            failureReason: self::FAILURE_REASON,
            tokenKind: self::TOKEN_KIND,
            connection: new McpConnection(
                authMethod: McpAuthMethod::OAuth,
                id: self::CONNECTION_ID,
                clientId: 'https://client.example.com/oauth/client-metadata',
                clientName: 'Example Client',
            ),
            userId: self::USER_ID,
        )));

        $documents = $this->findApiLogDocuments();
        self::assertCount(1, $documents);
        self::assertSame(ApiLogEvent::AuthFailure->value, $documents[0][ApiLog::FIELD_EVENT]);
        self::assertSame(self::FAILURE_REASON, $documents[0][ApiLog::FIELD_FAILURE_REASON]);
        self::assertSame(self::TOKEN_KIND, $documents[0][ApiLog::FIELD_TOKEN_KIND]);
        self::assertSame(self::USER_ID, $documents[0][ApiLog::FIELD_USER_ID]);
        self::assertSame(McpAuthMethod::OAuth->value, $documents[0][ApiLog::FIELD_CREDENTIAL][ApiLog::KEY_TYPE]);
        self::assertSame(self::CONNECTION_ID, $documents[0][ApiLog::FIELD_CREDENTIAL][ApiLog::KEY_ID]);
    }

    /**
     * @dataProvider notWrittenProvider
     */
    public function testExceptionWithoutARecordIsNotWritten(AuthenticationException $exception): void
    {
        $this->dispatchLoginFailure($exception);

        self::assertSame([], $this->findApiLogDocuments());
    }

    /**
     * @return array<string, array{AuthenticationException}>
     */
    public static function notWrittenProvider(): array
    {
        return [
            'record withheld by its own limit' => [ApiLogAuthFailureTestException::create(null)],
            'other authentication exception' => [new BadCredentialsException()],
        ];
    }

    private function dispatchLoginFailure(AuthenticationException $exception): void
    {
        self::getContainer()->get('event_dispatcher')->dispatch(new LoginFailureEvent(
            exception: $exception,
            authenticator: self::getContainer()->get(TestHeaderAuthenticator::class),
            request: new Request(),
            response: null,
            firewallName: self::FIREWALL,
        ));
    }
}
