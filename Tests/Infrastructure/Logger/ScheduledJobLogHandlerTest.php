<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\Infrastructure\Logger;

use Carbon\CarbonImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use Xm\SymfonyBundle\Infrastructure\Logger\ScheduledJobLogHandler;
use Xm\SymfonyBundle\Test\BaseTestCase;

class ScheduledJobLogHandlerTest extends BaseTestCase
{
    private string $logsDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->logsDir = sys_get_temp_dir().'/scheduled-job-log-'.bin2hex(random_bytes(6));
        mkdir($this->logsDir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->logsDir.'/*') ?: []);
        rmdir($this->logsDir);

        parent::tearDown();
    }

    public function testWritesEachJobToItsOwnFile(): void
    {
        $faker = $this->faker();
        $handler = new ScheduledJobLogHandler($this->logsDir);
        $firstMessage = $faker->sentence();
        $secondMessage = $faker->sentence();

        $handler->handle($this->record($firstMessage, 'report-send'));
        $handler->handle($this->record($secondMessage, 'cache-prune'));

        $first = file_get_contents($this->logsDir.'/scheduler.report-send.log');
        $this->assertStringContainsString(\sprintf('INFO (pid %d): %s', getmypid(), $firstMessage), $first);
        $this->assertStringNotContainsString($secondMessage, $first);
        $this->assertStringContainsString(
            $secondMessage,
            file_get_contents($this->logsDir.'/scheduler.cache-prune.log'),
        );
    }

    public function testAppendsAndKeepsLineBreaks(): void
    {
        $faker = $this->faker();
        $handler = new ScheduledJobLogHandler($this->logsDir);
        $firstLine = $faker->sentence();
        $secondLine = $faker->sentence();
        $later = $faker->sentence();

        $handler->handle($this->record($firstLine."\n".$secondLine, 'report-send'));
        $handler->handle($this->record($later, 'report-send'));

        $this->assertStringContainsString(
            $firstLine."\n".$secondLine."\n",
            file_get_contents($this->logsDir.'/scheduler.report-send.log'),
        );
        $this->assertStringEndsWith(
            $later."\n",
            file_get_contents($this->logsDir.'/scheduler.report-send.log'),
        );
    }

    public function testCreatesTheLogsDir(): void
    {
        $logsDir = $this->logsDir.'/log';
        $handler = new ScheduledJobLogHandler($logsDir);
        $message = $this->faker()->sentence();

        try {
            $handler->handle($this->record($message, 'report-send'));

            $this->assertStringContainsString(
                $message,
                file_get_contents($logsDir.'/scheduler.report-send.log'),
            );
        } finally {
            array_map(unlink(...), glob($logsDir.'/*') ?: []);
            if (is_dir($logsDir)) {
                rmdir($logsDir);
            }
        }
    }

    public function testJobNameCantLeaveTheLogsDir(): void
    {
        $handler = new ScheduledJobLogHandler($this->logsDir);

        $this->assertSame($this->logsDir.'/scheduler._etc_passwd.log', $handler->path('../etc/passwd'));
    }

    public function testNoJobIsUnknown(): void
    {
        $handler = new ScheduledJobLogHandler($this->logsDir);
        $message = $this->faker()->sentence();

        $handler->handle(new LogRecord(CarbonImmutable::now(), 'scheduler', Level::Error, $message));

        $this->assertStringContainsString(
            \sprintf('ERROR (pid %d): %s', getmypid(), $message),
            file_get_contents($this->logsDir.'/scheduler.unknown.log'),
        );
        $this->assertSame($this->logsDir.'/scheduler.unknown.log', $handler->path('../'));
    }

    private function record(string $message, string $job): LogRecord
    {
        return new LogRecord(CarbonImmutable::now(), 'scheduler', Level::Info, $message, ['job' => $job]);
    }
}
