<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Expression;

use Nowo\WorkflowBundle\Expression\GuardExpression;
use Nowo\WorkflowBundle\Expression\GuardExpressionException;
use Nowo\WorkflowBundle\Model\WorkflowSubjectVariables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function implode;
use function range;
use function str_repeat;

/**
 * The condition language is a sandbox: only whitelisted scalar variables compared with literals; no function, method,
 * property, index, arithmetic or escape; bounded size and depth; strict types; every error fails closed.
 */
final class GuardExpressionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function conditions(): iterable
    {
        yield 'number <=' => ['days <= 2', true];
        yield 'number >' => ['days > 2', false];
        yield 'number <' => ['days < 3', true];
        yield 'number >=' => ['days >= 2', true];
        yield 'number ==' => ['days == 2', true];
        yield 'number !=' => ['days != 2', false];
        yield 'float' => ['ratio >= 0.5', true];
        yield 'negative' => ['days > -1', true];
        yield 'string ==' => ["type == 'vacation'", true];
        yield 'string !=' => ["type != 'vacation'", false];
        yield 'bool' => ['urgent == false', true];
        yield 'bool variable' => ['not urgent', true];
        yield 'null ==' => ['manager == null', true];
        yield 'null !=' => ['days != null', true];
        yield 'and' => ["days <= 2 and type == 'vacation'", true];
        yield 'or' => ['days > 5 or urgent == false', true];
        yield 'not and parentheses' => ['not (days > 5 or urgent)', true];
        yield 'short-circuit and' => ['days > 5 and missing == 1', false];
        yield 'short-circuit or' => ['days < 5 or missing == 1', true];
        yield 'literal true' => ['true', true];
        yield 'whitespace' => ["  days\t<=\n2 ", true];
        // Since 2.5: the `in` operator.
        yield 'in numbers' => ['days in [1, 2]', true];
        yield 'in numbers miss' => ['days in [3, 4]', false];
        yield 'in int matches float' => ['days in [2.0]', true];
        yield 'float in ints' => ['ratio in [1, 2]', false];
        yield 'in strings' => ["type in ['sick', 'vacation']", true];
        yield 'in single item' => ["type in ['sick']", false];
        yield 'in booleans' => ['urgent in [false]', true];
        yield 'not in' => ['days not in [6, 7]', true];
        yield 'not in miss' => ['days not in [2]', false];
        yield 'not (in)' => ['not (days in [2])', false];
        yield 'null in list' => ['manager in [1, 2]', false];
        yield 'null not in list' => ['manager not in [1, 2]', true];
        yield 'in list variable' => ['type in topics', false];
        yield 'in list variable hit' => ["'vacation' in leave_types", true];
        yield 'in empty list variable' => ['days in none', false];
        yield 'in combined' => ["days in [1, 2] and type in ['vacation']", true];
        yield 'literal in literal' => ["'a' in ['a', 'b']", true];
        yield 'in fifty items' => ['days in [' . implode(', ', range(1, 50)) . ']', true];
    }

    #[Test]
    #[DataProvider('conditions')]
    public function itEvaluatesComparisonsOfWhitelistedVariables(string $condition, bool $expected): void
    {
        self::assertSame($expected, GuardExpression::evaluate($condition, $this->variables()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function escapes(): iterable
    {
        yield 'method call' => ['subject.getDays() > 1'];
        yield 'property access' => ['subject.days > 1'];
        yield 'arrow access' => ['subject->days > 1'];
        yield 'function call' => ["constant('PHP_VERSION') == '8'"];
        yield 'function call without args' => ['system() == 1'];
        yield 'index access' => ['days[0] == 1'];
        yield 'arithmetic' => ['days + 1 > 2'];
        yield 'string concatenation' => ["type ~ 'x' == 'y'"];
        yield 'double quotes' => ['type == "vacation"'];
        yield 'escape in string' => ["type == 'a\\'b'"];
        yield 'upper-case identifier' => ['Days > 1'];
        yield 'class constant' => ['App::X == 1'];
        yield 'variable sigil' => ['$days > 1'];
        yield 'ternary' => ['days ? true : false'];
        yield 'assignment' => ['days = 1'];
        yield 'regex match' => ["type matches '/x/'"];
        yield 'unterminated string' => ["type == 'vacation"];
        yield 'control character in string' => ["type == 'va\x01cation'"];
        yield 'number glued to name' => ['2days > 1'];
        yield 'leading zero' => ['days == 01'];
        yield 'missing operand' => ['days <='];
        yield 'dangling operator' => ['days <= 2 and'];
        yield 'unbalanced parenthesis' => ['(days <= 2'];
        yield 'extra parenthesis' => ['days <= 2)'];
        yield 'empty' => ['   '];
        yield 'too long' => ['days == 1 or ' . str_repeat('days == 1 or ', 50) . 'days == 1'];
        yield 'too many tokens' => [str_repeat('x<1 or ', 33) . 'x<1'];
        yield 'too deep' => [str_repeat('(', 17) . 'true' . str_repeat(')', 17)];
        yield 'too deep not' => [str_repeat('not ', 17) . 'true'];
        yield 'in without list' => ['days in 2'];
        yield 'in without anything' => ['days in'];
        yield 'empty list literal' => ['days in []'];
        yield 'list with null' => ['days in [1, null]'];
        yield 'list with variable' => ['days in [days]'];
        yield 'mixed list' => ["days in [1, 'a']"];
        yield 'unclosed list' => ['days in [1, 2'];
        yield 'trailing comma' => ['days in [1, ]'];
        yield 'list too long' => ['days in [' . implode(', ', range(1, 51)) . ']'];
        yield 'bare list' => ['[1, 2]'];
        yield 'nested list' => ['days in [[1]]'];
        yield 'not without in' => ['days not 2'];
    }

    #[Test]
    #[DataProvider('escapes')]
    public function anythingOutsideTheLanguageIsRefused(string $condition): void
    {
        $this->expectException(GuardExpressionException::class);
        GuardExpression::evaluate($condition, $this->variables());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function typeErrors(): iterable
    {
        yield 'number with string' => ["days == '2'"];
        yield 'string ordering' => ["type < 'z'"];
        yield 'bool ordering' => ['urgent < true'];
        yield 'bool with number' => ['urgent == 0'];
        yield 'null ordering' => ['manager < 1'];
        yield 'non-boolean condition' => ['days'];
        yield 'non-boolean literal' => ["'x'"];
        yield 'non-boolean and' => ['days and true'];
        yield 'non-boolean not' => ['not days'];
        yield 'missing variable' => ['missing == 1'];
        // Since 2.5: `in` is as strict as `==`.
        yield 'number in strings' => ["days in ['2']"];
        yield 'string in numbers' => ['type in [1, 2]'];
        yield 'bool in numbers' => ['urgent in [0, 1]'];
        yield 'in missing list variable' => ['days in missing'];
        yield 'in scalar variable' => ['days in type'];
        yield 'list variable compared' => ["topics == 'x'"];
        yield 'list variable as condition' => ['topics'];
        yield 'in non-boolean' => ['days in [2] and days'];
    }

    #[Test]
    #[DataProvider('typeErrors')]
    public function typeErrorsAndMissingVariablesFailClosed(string $condition): void
    {
        $this->expectException(GuardExpressionException::class);
        GuardExpression::evaluate($condition, $this->variables());
    }

    #[Test]
    public function validationChecksTheWhitelist(): void
    {
        GuardExpression::validate('days <= 2 and days >= 0', ['days']);
        self::assertSame(['days', 'type'], GuardExpression::variables("days <= 2 and type == 'x' or days == 1"));

        try {
            GuardExpression::validate("type == 'x'", ['days']);
            self::fail('type is not whitelisted');
        } catch (GuardExpressionException $exception) {
            self::assertStringContainsString('"type"', $exception->getMessage());
        }

        $this->expectExceptionMessage('allowed: none');
        GuardExpression::validate('days == 1', []);
    }

    #[Test]
    public function listVariablesAreValidatedAgainstTheWhitelist(): void
    {
        GuardExpression::validate('type in topics and days not in [1]', ['type', 'topics', 'days']);
        self::assertSame(['type', 'topics'], GuardExpression::variables('type in topics'));
        self::assertSame('number', GuardExpression::kind(1.5));
        self::assertSame('bool', GuardExpression::kind(true));
        self::assertSame('string', GuardExpression::kind('x'));

        $this->expectExceptionMessage('Unknown variable "topics"');
        GuardExpression::validate('type in topics', ['type']);
    }

    #[Test]
    public function aHugeExpressionIsRefusedBeforeTokenizing(): void
    {
        $this->expectException(GuardExpressionException::class);
        GuardExpression::variables(str_repeat('a', 501));
    }

    private function variables(): WorkflowSubjectVariables
    {
        return new WorkflowSubjectVariables(['days' => 2, 'ratio' => 0.5, 'type' => 'vacation', 'urgent' => false, 'manager' => null, 'topics' => ['reports', 'time'], 'leave_types' => ['sick', 'vacation'], 'none' => []]);
    }
}
