<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\EventListener;

use Carbon\CarbonImmutable;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Exception\RunCommandFailedException;
use Symfony\Component\Console\Messenger\RunCommandContext;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CallbackTrigger;
use Xm\SymfonyBundle\EventListener\ScheduledJobLogListener;
use Xm\SymfonyBundle\Test\BaseTestCase;

class ScheduledJobLogListenerTest extends BaseTestCase
{
    use EventListenerAttributeTrait;

    public function testListensTo(): void
    {
        $this->assertSame(
            PreRunEvent::class,
            $this->eventListenerAttribute(ScheduledJobLogListener::class, 'preRun')->event,
        );
        $this->assertSame(
            PostRunEvent::class,
            $this->eventListenerAttribute(ScheduledJobLogListener::class, 'postRun')->event,
        );
        $this->assertSame(
            FailureEvent::class,
            $this->eventListenerAttribute(ScheduledJobLogListener::class, 'failure')->event,
        );
    }

    public function testJobName(): void
    {
        $this->assertSame(
            'report-send',
            ScheduledJobLogListener::jobName(new RunCommandMessage('app:report:send --no-progress')),
        );
        $this->assertSame(
            'cache-pool-prune',
            ScheduledJobLogListener::jobName(new RunCommandMessage(' cache:pool:prune')),
        );
        $this->assertSame('stdClass', ScheduledJobLogListener::jobName(new \stdClass()));
    }

    public function testLogsTheRunWithTheOutput(): void
    {
        $output = $this->faker()->sentence();
        $message = new RunCommandMessage('app:report:send --no-progress');
        $context = $this->messageContext();

        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')
            ->once()
            ->withArgs(static fn (string $logged, array $loggedContext): bool => 1 === preg_match(
                '/^Finished in \d+\.\d{2}s \(exit code 0\)\n'.preg_quote($output, '/').'$/',
                $logged,
            ) && ['job' => 'report-send'] === $loggedContext);

        $listener = new ScheduledJobLogListener($logger);
        $listener->preRun(new PreRunEvent($this->schedule(), $context, $message));
        $listener->postRun(new PostRunEvent(
            $this->schedule(),
            $context,
            $message,
            new RunCommandContext($message, 0, "\n".$output."\n\n"),
        ));
    }

    public function testLogsARunWithoutAStartOrOutput(): void
    {
        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')
            ->once()
            ->with('Finished', ['job' => 'stdClass']);

        new ScheduledJobLogListener($logger)->postRun(
            new PostRunEvent($this->schedule(), $this->messageContext(), new \stdClass()),
        );
    }

    public function testLogsAFailedCommandWithItsOutput(): void
    {
        $reason = $this->faker()->sentence();
        $output = $this->faker()->sentence();
        $message = new RunCommandMessage('app:report:send --no-progress');
        $error = new RunCommandFailedException($reason, new RunCommandContext($message, 1, $output));

        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('error')
            ->once()
            ->with("Failed (exit code 1)\n".$reason."\n".$output, ['job' => 'report-send']);

        new ScheduledJobLogListener($logger)->failure(
            new FailureEvent($this->schedule(), $this->messageContext(), $message, $error),
        );
    }

    public function testLogsAWrappedFailedCommand(): void
    {
        $reason = $this->faker()->sentence();
        $message = new RunCommandMessage('app:report:send --no-progress');
        $error = new HandlerFailedException(
            new Envelope($message),
            [new RunCommandFailedException($reason, new RunCommandContext($message, 2, ''))],
        );

        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('error')
            ->once()
            ->with("Failed (exit code 2)\n".$reason, ['job' => 'report-send']);

        new ScheduledJobLogListener($logger)->failure(
            new FailureEvent($this->schedule(), $this->messageContext(), $message, $error),
        );
    }

    public function testLogsAnotherFailure(): void
    {
        $error = $this->faker()->sentence();

        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('error')
            ->once()
            ->with("Failed\n".$error, ['job' => 'stdClass']);

        new ScheduledJobLogListener($logger)->failure(new FailureEvent(
            $this->schedule(),
            $this->messageContext(),
            new \stdClass(),
            new \RuntimeException($error),
        ));
    }

    private function messageContext(): MessageContext
    {
        return new MessageContext(
            'default',
            $this->faker()->uuid(),
            new CallbackTrigger(static fn (): null => null),
            CarbonImmutable::now(),
        );
    }

    private function schedule(): ScheduleProviderInterface
    {
        $schedule = \Mockery::mock(ScheduleProviderInterface::class);
        $schedule->shouldReceive('getSchedule')
            ->andReturn(new Schedule());

        return $schedule;
    }
}
