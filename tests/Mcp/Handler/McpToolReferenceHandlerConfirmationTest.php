<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Handler;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Mcp\Exception\McpWriteRejectedException;
use AnzuSystems\CommonBundle\Mcp\Log\McpLogger;
use AnzuSystems\CommonBundle\Mcp\Log\McpToolCallLogger;
use AnzuSystems\CommonBundle\Mcp\Security\McpWriteConfirmation;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\ExampleWriteRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Response\ExampleWritePreviewResponse;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExampleWriteTool;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Implementation;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Result\InputRequiredResult;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use Mcp\Server\Stateless\RequestMeta;

final class McpToolReferenceHandlerConfirmationTest extends AbstractMcpToolReferenceHandlerTestCase
{
    private const string OTHER_PREVIEW_HASH = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string OTHER_CONFIRM_KEY = McpWriteConfirmation::CONFIRM_KEY_PREFIX . self::OTHER_PREVIEW_HASH;
    private const int CONFIRM_KEY_LENGTH = 72;
    private const string LOCALE_SK = 'sk';
    private const string ACTION_DECLINE = 'decline';

    public function testRoundOneAsksWithTheTranslatedMessageAndWritesNothing(): void
    {
        $handler = $this->createWriteHandler(userLocale: self::LOCALE_SK, logger: $this->createRecordingLogger());

        $result = $this->callWriteTool($handler, $this->createModernArguments());

        self::assertInstanceOf(InputRequiredResult::class, $result);
        self::assertSame(self::CONFIRM_KEY_LENGTH, strlen(self::CONFIRM_KEY));
        self::assertSame(
            [
                'resultType' => InputRequiredResult::RESULT_TYPE,
                'inputRequests' => [
                    self::CONFIRM_KEY => [
                        'method' => 'elicitation/create',
                        'params' => [
                            'message' => $this->translated(ExampleWritePreviewResponse::MESSAGE_KEY, self::LOCALE_SK),
                            'requestedSchema' => [
                                'type' => 'object',
                                'properties' => [
                                    McpWriteConfirmation::CONFIRM_FIELD => [
                                        'type' => 'boolean',
                                        'title' => $this->translated(McpWriteConfirmation::FIELD_TITLE_KEY, self::LOCALE_SK),
                                    ],
                                ],
                                'required' => [McpWriteConfirmation::CONFIRM_FIELD],
                            ],
                        ],
                    ],
                ],
            ],
            json_decode(json: json_encode($result, JSON_THROW_ON_ERROR), associative: true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertInstanceOf(ExampleWriteRequest::class, $this->previewInput);
        self::assertSame(1, $this->previewRuns);
        self::assertSame(0, $this->writeRuns);
        self::assertSame([], $this->insertedDocuments);
        self::assertCount(1, $this->logRecords);
        self::assertSame(McpToolCallLogger::CONFIRMATION_ASKED_LOG_MESSAGE, $this->logRecords[0]['message']);
        self::assertSame(ExampleWriteTool::NAME, $this->logRecords[0]['context']['tool']);
        self::assertSame(self::USER_ID, $this->logRecords[0]['context']['userId']);
        self::assertSame(self::TITLE, $this->logRecords[0]['context']['params'][self::TITLE_FIELD]);
        self::assertArrayHasKey('durationMs', $this->logRecords[0]['context']);
    }

    public function testRoundOneIsSentToTheApiLogAsAConfirmation(): void
    {
        $handler = $this->createWriteHandler(apiLogEnabled: true);
        $session = new Session(new InMemorySessionStore());
        $session->set(RequestMeta::class, self::createRequestMeta(
            new ClientCapabilities(elicitationForm: true),
            new Implementation(self::CLIENT_NAME, self::CLIENT_VERSION),
        ));

        $result = $this->callWriteTool($handler, self::WRITE_ARGUMENTS + [
            self::SESSION_ARGUMENT => $session,
            self::REQUEST_ARGUMENT => new CallToolRequest(ExampleWriteTool::NAME, self::WRITE_ARGUMENTS),
        ]);

        self::assertInstanceOf(InputRequiredResult::class, $result);
        self::assertSame([], $this->insertedDocuments);
        $records = $this->getSentApiLogRecords();
        self::assertCount(1, $records);
        self::assertSame(ApiLogEvent::Confirmation->value, $records[0][ApiLog::FIELD_EVENT]);
        self::assertSame(ApiLogOutcome::Confirmation->value, $records[0][ApiLog::FIELD_OUTCOME]);
        self::assertSame(ExampleWriteTool::NAME, $records[0][ApiLog::FIELD_OPERATION]);
        self::assertTrue($records[0][ApiLog::FIELD_WRITE]);
        self::assertSame(
            [ApiLog::KEY_NAME => self::CLIENT_NAME, ApiLog::KEY_VERSION => self::CLIENT_VERSION],
            $records[0][ApiLog::FIELD_CLIENT],
        );
        self::assertNull($records[0][ApiLog::FIELD_RESPONSE_BYTES]);
        self::assertNull($records[0][ApiLog::FIELD_ERROR_CODE]);
    }

    public function testAcceptedConfirmationChecksThePreviewAgainAndWrites(): void
    {
        $handler = $this->createWriteHandler();

        $result = $this->callWriteTool($handler, $this->createModernArguments(
            inputResponses: [self::CONFIRM_KEY => $this->createAcceptedAnswer()],
        ));

        self::assertInstanceOf(CallToolResult::class, $result);
        self::assertFalse($result->isError);
        self::assertSame(1, $this->writeRuns);
        self::assertSame(1, $this->previewRuns);
        self::assertSame(McpLogger::LEVEL_NAME_INFO, $this->insertedDocuments[0][McpLogger::FIELD_LEVEL_NAME]);
    }

    /**
     * @dataProvider refusedAnswerProvider
     *
     * @param array<string, mixed> $answer
     */
    public function testAnyOtherAnswerRefusesTheWrite(array $answer): void
    {
        $handler = $this->createWriteHandler();

        $result = $this->callWriteTool($handler, $this->createModernArguments(
            inputResponses: [self::CONFIRM_KEY => $answer],
        ));

        $expectedError = McpWriteRejectedException::createConfirmationRefused(ExampleWriteTool::NAME)->getMessage();
        $this->assertToolError($expectedError, $result);
        self::assertSame(0, $this->writeRuns);
        self::assertSame(0, $this->previewRuns);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function refusedAnswerProvider(): array
    {
        return [
            'accept with confirm false' => [[
                self::ACTION_FIELD => self::ACTION_ACCEPT,
                self::CONTENT_FIELD => [McpWriteConfirmation::CONFIRM_FIELD => false],
            ]],
            'accept with a confirm that is not a boolean' => [[
                self::ACTION_FIELD => self::ACTION_ACCEPT,
                self::CONTENT_FIELD => [McpWriteConfirmation::CONFIRM_FIELD => 'true'],
            ]],
            'decline with confirm true' => [[
                self::ACTION_FIELD => self::ACTION_DECLINE,
                self::CONTENT_FIELD => [McpWriteConfirmation::CONFIRM_FIELD => true],
            ]],
            'unknown action' => [[
                self::ACTION_FIELD => 'maybe',
                self::CONTENT_FIELD => [McpWriteConfirmation::CONFIRM_FIELD => true],
            ]],
        ];
    }

    public function testAnswerToAnotherKeyAsksAgain(): void
    {
        $handler = $this->createWriteHandler();

        $result = $this->callWriteTool($handler, $this->createModernArguments(
            inputResponses: [self::OTHER_CONFIRM_KEY => $this->createAcceptedAnswer()],
        ));

        self::assertInstanceOf(InputRequiredResult::class, $result);
        self::assertSame([self::CONFIRM_KEY], array_keys($result->inputRequests));
        self::assertSame(1, $this->previewRuns);
        self::assertSame(0, $this->writeRuns);
    }

    public function testClosedAccessFailsBeforeThePreview(): void
    {
        $handler = $this->createWriteHandler(toolGranted: true, writeGranted: false);

        $result = $this->callWriteTool($handler, $this->createModernArguments());

        $this->assertToolError(McpWriteRejectedException::createNotGranted(ExampleWriteTool::NAME)->getMessage(), $result);
        self::assertSame(0, $this->previewRuns);
        self::assertSame(0, $this->writeRuns);
    }

    public function testClientWithoutFormElicitationIsNotAsked(): void
    {
        $handler = $this->createWriteHandler();

        $result = $this->callWriteTool($handler, $this->createModernArguments(capabilities: new ClientCapabilities()));

        self::assertInstanceOf(CallToolResult::class, $result);
        self::assertFalse($result->isError);
        self::assertSame(1, $this->writeRuns);
        self::assertSame(1, $this->previewRuns);
    }

    public function testDisabledConfirmationIsNeverAsked(): void
    {
        $handler = $this->createWriteHandler(writeConfirmation: false);

        $result = $this->callWriteTool($handler, $this->createModernArguments());

        self::assertInstanceOf(CallToolResult::class, $result);
        self::assertFalse($result->isError);
        self::assertSame(1, $this->writeRuns);
        self::assertSame(1, $this->previewRuns);
    }

    public function testHandshakeClientIsNeverAsked(): void
    {
        $handler = $this->createWriteHandler();
        $session = new Session(new InMemorySessionStore());
        $session->set('protocol_version', ProtocolVersion::V2025_11_25->value);
        $session->set('client_capabilities', ['elicitation' => []]);
        $session->set('client_info', ['name' => self::CLIENT_NAME, 'version' => self::CLIENT_VERSION]);

        $result = $this->callWriteTool($handler, self::WRITE_ARGUMENTS + [
            self::SESSION_ARGUMENT => $session,
            self::REQUEST_ARGUMENT => new CallToolRequest(ExampleWriteTool::NAME, self::WRITE_ARGUMENTS),
        ]);

        self::assertInstanceOf(CallToolResult::class, $result);
        self::assertFalse($result->isError);
        self::assertSame(1, $this->writeRuns);
        self::assertSame(1, $this->previewRuns);
    }
}
