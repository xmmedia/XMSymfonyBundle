<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\EventListener;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;
use Xm\SymfonyBundle\EventListener\WorkerLogListener;
use Xm\SymfonyBundle\Test\BaseTestCase;

final class WorkerLogListenerTest extends BaseTestCase
{
    use EventListenerAttributeTrait;

    private TestHandler $handler;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->handler = new TestHandler();
    }

    public function testListensTo(): void
    {
        $this->assertSame(WorkerStartedEvent::class, $this->eventListenerAttribute(WorkerLogListener::class, 'started')->event);
        $this->assertSame(WorkerStoppedEvent::class, $this->eventListenerAttribute(WorkerLogListener::class, 'stopped')->event);
        $this->assertSame(
            WorkerMessageHandledEvent::class,
            $this->eventListenerAttribute(WorkerLogListener::class, 'handled')->event,
        );
        $failed = $this->eventListenerAttribute(WorkerLogListener::class, 'failed');
        $this->assertSame(WorkerMessageFailedEvent::class, $failed->event);
        $this->assertLessThan(0, $failed->priority, 'After Messenger\'s retry listener, so willRetry() is known.');
    }

    public function testLogsTheWorkerStartingAndStoppingWithItsTransports(): void
    {
        $worker = new Worker(
            ['async' => \Mockery::mock(ReceiverInterface::class), 'scheduler_default' => \Mockery::mock(ReceiverInterface::class)],
            \Mockery::mock(MessageBusInterface::class),
        );

        $this->listener()->started(new WorkerStartedEvent($worker));
        $this->listener()->stopped(new WorkerStoppedEvent($worker));

        $this->assertSame(
            ['Worker started: async, scheduler_default', 'Worker stopped: async, scheduler_default'],
            $this->messages(),
        );
    }

    public function testLogsAHandledMessageWithAScheduledCommandsInput(): void
    {
        $this->listener()->handled(new WorkerMessageHandledEvent(
            new Envelope(new RunCommandMessage('app:payment:import')),
            'scheduler_default',
        ));
        $this->listener()->handled(new WorkerMessageHandledEvent(new Envelope(new \stdClass()), 'async'));

        $this->assertSame(
            ['Handled RunCommandMessage (app:payment:import) from scheduler_default', 'Handled stdClass from async'],
            $this->messages(),
        );
    }

    public function testLogsAFailedMessageWithItsErrorAndWhetherItllBeRetried(): void
    {
        $error = $this->faker()->sentence();
        $envelope = new Envelope(new \stdClass());
        $retried = new WorkerMessageFailedEvent($envelope, 'async', new HandlerFailedException($envelope, [new \RuntimeException($error)]));
        $retried->setForRetry();

        $this->listener()->failed($retried);
        $this->listener()->failed(new WorkerMessageFailedEvent($envelope, 'async', new \RuntimeException($error)));

        $this->assertSame(
            [
                'Failed stdClass from async (will retry): '.$error,
                'Failed stdClass from async (not retried): '.$error,
            ],
            $this->messages(),
        );
        $this->assertTrue($this->handler->hasWarningRecords());
    }

    public function testLogsTheWorkersProcessId(): void
    {
        $worker = new Worker(['async' => \Mockery::mock(ReceiverInterface::class)], \Mockery::mock(MessageBusInterface::class));
        $envelope = new Envelope(new \stdClass());

        $this->listener()->started(new WorkerStartedEvent($worker));
        $this->listener()->handled(new WorkerMessageHandledEvent($envelope, 'async'));
        $this->listener()->failed(new WorkerMessageFailedEvent($envelope, 'async', new \RuntimeException()));
        $this->listener()->stopped(new WorkerStoppedEvent($worker));

        $this->assertSame(
            array_fill(0, 4, getmypid()),
            array_map(static fn ($record): int => $record->context['process_id'], $this->handler->getRecords()),
        );
    }

    private function listener(): WorkerLogListener
    {
        return new WorkerLogListener(new Logger('worker', [$this->handler]));
    }

    /**
     * @return list<string>
     */
    private function messages(): array
    {
        return array_map(static fn ($record): string => $record->message, $this->handler->getRecords());
    }
}
