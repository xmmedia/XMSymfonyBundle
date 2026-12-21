<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Xm\SymfonyBundle\DependencyInjection\Configuration;
use Xm\SymfonyBundle\Test\BaseTestCase;

class ConfigurationTest extends BaseTestCase
{
    public function testSessionExpiryEnabledByDefault(): void
    {
        $this->assertSame(['enabled' => true], $this->process([])['session_expiry']);
    }

    public function testSessionExpiryDisabled(): void
    {
        $this->assertSame(['enabled' => false], $this->process(['session_expiry' => false])['session_expiry']);
        $this->assertSame(
            ['enabled' => false],
            $this->process(['session_expiry' => ['enabled' => false]])['session_expiry'],
        );
    }

    public function testPasswordCheckDefaults(): void
    {
        $this->assertSame(
            [
                'limit'    => 10,
                'interval' => '15 minutes',
            ],
            $this->process([])['password_check'],
        );
    }

    public function testPasswordCheckLimitMustBePositive(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['password_check' => ['limit' => 0]]);
    }

    #[DataProvider('validIntervals')]
    public function testPasswordCheckTakesARelativeTime(string $interval): void
    {
        $this->assertSame($interval, $this->process(['password_check' => ['interval' => $interval]])['password_check']['interval']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validIntervals(): iterable
    {
        yield 'minutes' => ['15 minutes'];
        yield 'an hour' => ['1 hour'];
        yield 'a second' => ['1 second'];
    }

    /**
     * The framework only reads the interval when the limiter's first used, so a bad one would boot & deploy, then 500.
     */
    #[DataProvider('invalidIntervals')]
    public function testPasswordCheckRejectsAnIntervalTheLimiterCantUse(mixed $interval): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['password_check' => ['interval' => $interval]]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidIntervals(): iterable
    {
        yield 'a typo' => ['15 minuets'];
        yield 'a bare number' => ['900'];
        yield 'zero' => ['0 seconds'];
        yield 'negative' => ['-5 minutes'];
        yield 'an ISO duration' => ['PT15M'];
        yield 'not a string' => [900];
    }

    public function testPasswordCheckCannotBeDisabled(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['password_check' => false]);
    }

    public function testMaintenanceEnabledByDefault(): void
    {
        $this->assertSame(
            ['enabled' => true, 'file' => '%kernel.project_dir%/var/maintenance', 'time_zone' => null],
            $this->process([])['maintenance'],
        );
    }

    public function testMaintenanceConfigured(): void
    {
        $maintenance = $this->process([
            'maintenance' => ['file' => '/tmp/maintenance', 'time_zone' => 'America/Edmonton'],
        ])['maintenance'];

        $this->assertTrue($maintenance['enabled']);
        $this->assertSame('/tmp/maintenance', $maintenance['file']);
        $this->assertSame('America/Edmonton', $maintenance['time_zone']);
    }

    public function testMaintenanceDisabled(): void
    {
        $this->assertFalse($this->process(['maintenance' => false])['maintenance']['enabled']);
    }

    public function testSentryScrubberDisabledByDefault(): void
    {
        $this->assertSame(
            ['enabled' => false, 'paths' => [], 'query_params' => [], 'patterns' => [], 'body_keys' => []],
            $this->process([])['sentry_scrubber'],
        );
    }

    public function testSentryScrubberConfigured(): void
    {
        $scrubber = $this->process(['sentry_scrubber' => [
            'paths'        => ['activate' => ['prefix' => '/activate/']],
            'query_params' => ['login_link' => ['path' => '/login-link', 'param' => 'hash']],
            'patterns'     => ['api_key' => ['regex' => '~api_key: \\w+~', 'replacement' => 'api_key: x']],
        ]])['sentry_scrubber'];

        $this->assertTrue($scrubber['enabled']);
        $this->assertSame(
            ['activate' => ['prefix' => '/activate/', 'segment' => null, 'replacement' => '[Filtered]']],
            $scrubber['paths'],
        );
        $this->assertSame(
            ['login_link' => ['path' => '/login-link', 'param' => 'hash', 'replacement' => '[Filtered]']],
            $scrubber['query_params'],
        );
        $this->assertSame(
            ['api_key' => ['regex' => '~api_key: \\w+~', 'replacement' => 'api_key: x']],
            $scrubber['patterns'],
        );
    }

    public function testSentryScrubberMergesConfigsByName(): void
    {
        $scrubber = (new Processor())->processConfiguration(new Configuration(), [
            ['sentry_scrubber' => ['paths' => ['activate' => ['prefix' => '/activate/']]]],
            ['sentry_scrubber' => ['paths' => ['client' => ['prefix' => '/client/', 'segment' => '[a-z]{43}']]]],
        ])['sentry_scrubber'];

        $this->assertSame(['activate', 'client'], array_keys($scrubber['paths']));
    }

    public function testSentryScrubberAddsUpTheBodyKeys(): void
    {
        $scrubber = (new Processor())->processConfiguration(new Configuration(), [
            ['sentry_scrubber' => ['body_keys' => ['code']]],
            ['sentry_scrubber' => ['body_keys' => ['credential']]],
        ])['sentry_scrubber'];

        $this->assertSame(['code', 'credential'], $scrubber['body_keys']);
    }

    public function testSentryScrubberRejectsAnInvalidSegment(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['sentry_scrubber' => ['paths' => ['bad' => ['prefix' => '/a/', 'segment' => '[a-z']]]]);
    }

    public function testSentryScrubberRejectsAnInvalidRegex(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['sentry_scrubber' => ['patterns' => ['bad' => ['regex' => 'no delimiters']]]]);
    }

    private function process(array $config): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [$config]);
    }
}
