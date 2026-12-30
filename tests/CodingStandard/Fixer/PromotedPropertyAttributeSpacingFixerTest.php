<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\CodingStandard\Fixer;

use AnzuSystems\CommonBundle\CodingStandard\Fixer\PromotedPropertyAttributeSpacingFixer;
use PhpCsFixer\Tokenizer\Tokens;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

final class PromotedPropertyAttributeSpacingFixerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // php-cs-fixer ships scoped inside ECS, whose bootstrap autoloads only the Symplify and prefixed classes.
        require_once dirname(__DIR__, 3) . '/vendor/symplify/easy-coding-standard/vendor/autoload.php';
    }

    /**
     * @dataProvider fixProvider
     */
    public function testFix(string $input, string $expected): void
    {
        self::assertSame($expected, $this->fix($input));
        self::assertSame($expected, $this->fix($expected));
    }

    /**
     * The cases are shared with the Rust port in tools/ecs.
     */
    public function fixProvider(): iterable
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/tools/ecs/tests/promoted_property_attribute_spacing.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $case) {
            yield $case['name'] => [$case['input'], $case['expected']];
        }
    }

    private function fix(string $code): string
    {
        $tokens = Tokens::fromCode($code);
        $fixer = new PromotedPropertyAttributeSpacingFixer();
        $fixer->fix(new SplFileInfo(__FILE__), $tokens);

        return $tokens->generateCode();
    }
}
