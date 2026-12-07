<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Event\Subscriber;

use AnzuSystems\CommonBundle\Event\Subscriber\CommandLockSubscriber;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use Redis;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\NullOutput;

final class CommandLockSubscriberTest extends AnzuKernelTestCase
{
    private const string COMMAND_NAME = 'anzu:test:import';

    /**
     * @var list<array{CommandLockSubscriber, ConsoleCommandEvent}>
     */
    private array $running = [];

    protected function tearDown(): void
    {
        foreach ($this->running as [$subscriber, $event]) {
            $subscriber->releaseLock(
                new ConsoleTerminateEvent(command: $event->getCommand(), input: $event->getInput(), output: $event->getOutput(), exitCode: Command::SUCCESS)
            );
        }
        $this->running = [];
    }

    /**
     * @dataProvider secondRunDataProvider
     */
    public function testSecondRunWhileTheFirstHoldsItsLock(string $firstName, string $secondName, bool $secondRuns): void
    {
        self::assertTrue($this->startRun($firstName)->commandShouldRun());

        self::assertSame($secondRuns, $this->startRun($secondName)->commandShouldRun());
    }

    public function secondRunDataProvider(): array
    {
        return [
            'arguments differing only in a digit' => ['content-hub-agency-photo-import-petitpress-0', 'content-hub-agency-photo-import-petitpress-1', true],
            'same arguments' => ['content-hub-agency-photo-import-petitpress-0', 'content-hub-agency-photo-import-petitpress-0', false],
        ];
    }

    private function startRun(string $name): ConsoleCommandEvent
    {
        $command = new Command(self::COMMAND_NAME);
        $input = new ArrayInput(
            ['name' => $name],
            new InputDefinition([new InputArgument('name', InputArgument::REQUIRED)])
        );
        $event = new ConsoleCommandEvent(command: $command, input: $input, output: new NullOutput());
        /** @var Redis $redis */
        $redis = static::getContainer()->get('TestRedis');
        $subscriber = new CommandLockSubscriber($redis, []);

        $subscriber->acquireLock($event);
        if ($event->commandShouldRun()) {
            $this->running[] = [$subscriber, $event];
        }

        return $event;
    }
}
