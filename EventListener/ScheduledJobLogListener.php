<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\EventListener;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Exception\RunCommandFailedException;
use Symfony\Component\Console\Messenger\RunCommandContext;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;

/**
 * Logs each scheduled run, with the command's output, to the scheduler channel, which
 * ScheduledJobLogHandler (Infrastructure\Logger) writes to a file per job.
 */
#[WithMonologChannel('scheduler')]
final class ScheduledJobLogListener
{
    /** @var array<string, int> when each job's run started (hrtime), by its recurring message ID */
    private array $started = [];

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * The job's name for its log file: the command without the "app:" prefix, eg "report-send" for
     * app:report:send.
     */
    public static function jobName(object $message): string
    {
        if ($message instanceof RunCommandMessage) {
            $command = strtok(trim($message->input), ' ');

            return str_replace(':', '-', preg_replace('/^app:/', '', (string) $command));
        }

        return new \ReflectionClass($message)->getShortName();
    }

    #[AsEventListener(PreRunEvent::class)]
    public function preRun(PreRunEvent $event): void
    {
        $this->started[$event->getMessageContext()->id] = hrtime(true);
    }

    #[AsEventListener(PostRunEvent::class)]
    public function postRun(PostRunEvent $event): void
    {
        $result = $event->getResult();
        if ($result instanceof RunCommandContext) {
            $message = $this->message('Finished', $event->getMessageContext()->id, $result->exitCode, $result->output);
        } else {
            $message = $this->message('Finished', $event->getMessageContext()->id, null, '');
        }

        $this->logger->info($message, ['job' => self::jobName($event->getMessage())]);
    }

    #[AsEventListener(FailureEvent::class)]
    public function failure(FailureEvent $event): void
    {
        $error = $event->getError();
        if ($error instanceof HandlerFailedException) {
            $wrapped = $error->getWrappedExceptions();
            $error = reset($wrapped) ?: $error;
        }

        if ($error instanceof RunCommandFailedException) {
            $message = $this->message(
                'Failed',
                $event->getMessageContext()->id,
                $error->context->exitCode,
                trim($error->getMessage()."\n".$error->context->output),
            );
        } else {
            $message = $this->message('Failed', $event->getMessageContext()->id, null, $error->getMessage());
        }

        $this->logger->error($message, ['job' => self::jobName($event->getMessage())]);
    }

    private function message(string $outcome, string $id, ?int $exitCode, string $output): string
    {
        $message = $outcome;

        $started = $this->started[$id] ?? null;
        unset($this->started[$id]);
        if (null !== $started) {
            $message .= \sprintf(' in %.2fs', (hrtime(true) - $started) / 1e9);
        }

        if (null !== $exitCode) {
            $message .= \sprintf(' (exit code %d)', $exitCode);
        }

        $output = trim($output);
        if ('' !== $output) {
            $message .= "\n".$output;
        }

        return $message;
    }
}
