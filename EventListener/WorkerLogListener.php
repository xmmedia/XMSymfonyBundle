<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\EventListener;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

/**
 * Logs what the Messenger workers do, to the worker channel (var/log/messenger.log), to show they're running: each
 * worker's start & stop, & each message it handles or fails. The cron starts a worker every 5 minutes unless one's
 * running, & each stops after an hour, so a worker that's running logs a start & stop at least every hour.
 */
#[WithMonologChannel('worker')]
final readonly class WorkerLogListener
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    #[AsEventListener(WorkerStartedEvent::class)]
    public function started(WorkerStartedEvent $event): void
    {
        $this->logger->info(\sprintf(
            'Worker started: %s',
            implode(', ', $event->getWorker()->getMetadata()->getTransportNames()),
        ), self::context());
    }

    #[AsEventListener(WorkerStoppedEvent::class)]
    public function stopped(WorkerStoppedEvent $event): void
    {
        $this->logger->info(\sprintf(
            'Worker stopped: %s',
            implode(', ', $event->getWorker()->getMetadata()->getTransportNames()),
        ), self::context());
    }

    #[AsEventListener(WorkerMessageHandledEvent::class)]
    public function handled(WorkerMessageHandledEvent $event): void
    {
        $this->logger->info(\sprintf(
            'Handled %s from %s',
            self::describe($event->getEnvelope()),
            $event->getReceiverName(),
        ), self::context());
    }

    /**
     * After Messenger's own retry listener, so it's known whether it'll be retried.
     */
    #[AsEventListener(WorkerMessageFailedEvent::class, priority: -100)]
    public function failed(WorkerMessageFailedEvent $event): void
    {
        $error = $event->getThrowable();
        if ($error instanceof HandlerFailedException) {
            $wrapped = $error->getWrappedExceptions();
            $error = reset($wrapped) ?: $error;
        }

        $this->logger->warning(\sprintf(
            'Failed %s from %s (%s): %s',
            self::describe($event->getEnvelope()),
            $event->getReceiverName(),
            $event->willRetry() ? 'will retry' : 'not retried',
            $error->getMessage(),
        ), self::context());
    }

    /**
     * The worker's process ID, so the lines of workers running at the same time can be told apart, & matched with the
     * scheduled jobs' logs (ScheduledJobLogHandler).
     *
     * @return array{process_id: int|false}
     */
    private static function context(): array
    {
        return ['process_id' => getmypid()];
    }

    /**
     * The message's class, & a scheduled command's input, eg "RunCommandMessage (app:report:send)".
     */
    private static function describe(Envelope $envelope): string
    {
        $message = $envelope->getMessage();
        $name = new \ReflectionClass($message)->getShortName();

        if ($message instanceof RunCommandMessage) {
            return \sprintf('%s (%s)', $name, trim($message->input));
        }

        return $name;
    }
}
