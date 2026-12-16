<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Command;

use Nowo\WorkflowBundle\Command\RunTimersCommand;
use Nowo\WorkflowBundle\Model\WorkflowTimerRunResult;
use Nowo\WorkflowBundle\Tests\Support\RecordingLogger;
use Nowo\WorkflowBundle\Tests\Support\RecordingWorkflowTimers;
use Nowo\WorkflowBundle\Timer\RunDueWorkflowTimers;
use Nowo\WorkflowBundle\Timer\RunDueWorkflowTimersHandler;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.5: nowo:workflow:timers:run and the Messenger handler.
 */
final class RunTimersCommandTest extends TestCase
{
    #[Test]
    public function withoutTimersTheCommandFails(): void
    {
        $tester = new CommandTester(new RunTimersCommand());
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('not enabled', $tester->getDisplay());
    }

    #[Test]
    public function itReportsTheRunAndFailsOnAFailedTimer(): void
    {
        $timers = $this->timers(new WorkflowTimerRunResult(2, ['stale' => 1, 'blocked' => 2], 1, 1, 3));
        $tester = new CommandTester(new RunTimersCommand($timers));
        self::assertSame(Command::FAILURE, $tester->execute(['--limit' => '9']));
        self::assertSame([9], $timers->limits);
        self::assertStringContainsString('Fired: 2, skipped: 3, conflicts: 1, failed: 1, held by another runner: 3.', $tester->getDisplay());
        self::assertStringContainsString('skipped (blocked): 2', $tester->getDisplay());

        $ok = $this->timers(new WorkflowTimerRunResult());
        self::assertSame(Command::SUCCESS, (new CommandTester(new RunTimersCommand($ok)))->execute(['--limit' => 'abc']));
        self::assertSame([null], $ok->limits);

        $result = (new RunDueWorkflowTimersHandler($ok))(new RunDueWorkflowTimers(4));
        self::assertSame(0, $result->fired);
        self::assertSame([null, 4], $ok->limits);
        self::assertNull((new RunDueWorkflowTimers())->limit);
    }

    #[Test]
    public function theHandlerWarnsWhenItRunsInsideARequest(): void
    {
        $logger = new RecordingLogger();
        (new RunDueWorkflowTimersHandler($this->timers(new WorkflowTimerRunResult()), new RequestStack(), $logger))(new RunDueWorkflowTimers());
        self::assertCount(0, $logger->records, 'a worker: no request on the stack');

        (new RunDueWorkflowTimersHandler($this->timers(new WorkflowTimerRunResult()), new RequestStack([Request::create('/')]), $logger))(new RunDueWorkflowTimers());
        self::assertStringContainsString('"level":"warning"', json_encode($logger->records, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('asynchronous transport', json_encode($logger->records, JSON_THROW_ON_ERROR));
    }

    private function timers(WorkflowTimerRunResult $result): RecordingWorkflowTimers
    {
        return new RecordingWorkflowTimers($result);
    }
}
