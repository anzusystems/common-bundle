<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Prompt;

use AnzuSystems\CommonBundle\Mcp\Exception\McpConfigurationException;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Prompt\ExamplePrompt;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Prompt\TextExamplePrompt;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExamplePermissionTool;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Tool\ExplicitGrantExampleTool;
use Mcp\Schema\Content\PromptMessage;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\Role;
use PHPUnit\Framework\TestCase;

final class McpPromptMessageTraitTest extends TestCase
{
    private const string TOPIC = 'elections';

    public function testToolPlaceholdersBecomeToolNamesAndArgumentsTheirValues(): void
    {
        $message = new ExamplePrompt()(self::TOPIC);

        self::assertSame(Role::User, $message->role);
        self::assertSame(
            sprintf('Summarize "%s": list it with %s, then read it with %s.', self::TOPIC, ExamplePermissionTool::NAME, ExplicitGrantExampleTool::NAME),
            $this->getText($message),
        );
    }

    public function testArgumentValueIsNotRenderedAgain(): void
    {
        $value = '{{ example_permission }}';

        $message = new TextExamplePrompt()
            ->render('Use {{ example_permission }} for "{{ topic }}".', ['topic' => $value]);

        self::assertSame(sprintf('Use %s for "%s".', ExamplePermissionTool::NAME, $value), $this->getText($message));
    }

    public function testPlaceholderOfAToolOutsideTheToolsFails(): void
    {
        $this->expectExceptionObject(McpConfigurationException::createPromptPlaceholderOutsideTools(
            TextExamplePrompt::NAME,
            [ExplicitGrantExampleTool::NAME],
        ));

        new TextExamplePrompt()
            ->render('Use {{ example_permission }} and {{ example_explicit_grant }}.', []);
    }

    private function getText(PromptMessage $message): string
    {
        self::assertInstanceOf(TextContent::class, $message->content);

        return $message->content->text;
    }
}
