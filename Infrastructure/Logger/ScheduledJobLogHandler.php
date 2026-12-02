<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\Logger;

use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\ProcessIdProcessor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes each scheduled job's records to var/log/scheduler.<job>.log, from the record's "job" context (see
 * ScheduledJobLogListener), so a new job gets its own file without config. The file's opened for each record, so
 * the project's logrotate rotates it like the other logs. Each line has the worker's process ID, as messenger.log
 * does (WorkerLogListener), so a run can be matched with the worker that ran it.
 */
final class ScheduledJobLogHandler extends AbstractProcessingHandler
{
    private const string UNKNOWN_JOB = 'unknown';

    public function __construct(
        #[Autowire(param: 'kernel.logs_dir')]
        private readonly string $logsDir,
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);

        $this->pushProcessor(new ProcessIdProcessor());
    }

    public function path(string $job): string
    {
        $job = preg_replace('/[^a-z0-9_-]+/i', '_', $job);
        if (null === $job || '' === trim($job, '_')) {
            $job = self::UNKNOWN_JOB;
        }

        return \sprintf('%s/scheduler.%s.log', rtrim($this->logsDir, '/'), $job);
    }

    #[\Override]
    protected function write(LogRecord $record): void
    {
        if (!is_dir($this->logsDir) && !@mkdir($this->logsDir, 0o777, true) && !is_dir($this->logsDir)) {
            throw new \UnexpectedValueException(
                \sprintf('The log directory "%s" could not be created.', $this->logsDir),
            );
        }

        file_put_contents(
            $this->path((string) ($record->context['job'] ?? self::UNKNOWN_JOB)),
            (string) $record->formatted,
            \FILE_APPEND | \LOCK_EX,
        );
    }

    #[\Override]
    protected function getDefaultFormatter(): FormatterInterface
    {
        return new LineFormatter(
            "[%datetime%] %level_name% (pid %extra.process_id%): %message%\n",
            'Y-m-d H:i:s T',
            true,
        );
    }
}
