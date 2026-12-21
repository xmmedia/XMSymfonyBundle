<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\Infrastructure\Stripe;

use Carbon\Carbon;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Xm\SymfonyBundle\Infrastructure\Stripe\StripeWebhookIps;
use Xm\SymfonyBundle\Test\BaseTestCase;

class StripeWebhookIpsTest extends BaseTestCase
{
    private ArrayAdapter $cache;

    #[\Override]
    protected function setUp(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 21, 12, 0, 0, 'UTC'));
        $this->cache = new ArrayAdapter();
    }

    #[\Override]
    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function testFetchesTheList(): void
    {
        $httpClient = new MockHttpClient([new MockResponse("3.18.12.63\n3.130.192.231\n")]);
        $ips = new StripeWebhookIps($httpClient, $this->cache);

        $this->assertTrue($ips->contains('3.18.12.63'));
        $this->assertTrue($ips->contains('3.130.192.231'));
        $this->assertFalse($ips->contains('10.0.0.1'));
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    public function testReadsCarriageReturnsAndBlankLines(): void
    {
        $ips = new StripeWebhookIps(new MockHttpClient(new MockResponse("3.18.12.63\r\n\r\n 3.130.192.231 \r\n")), $this->cache);

        $this->assertTrue($ips->contains('3.18.12.63'));
        $this->assertTrue($ips->contains('3.130.192.231'));
        $this->assertFalse($ips->contains(''));
    }

    public function testFetchesTheListEveryTime(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse("3.18.12.63\n"),
            new MockResponse("3.130.192.231\n"),
        ]);
        $ips = new StripeWebhookIps($httpClient, $this->cache);

        $this->assertTrue($ips->contains('3.18.12.63'));
        $this->assertTrue($ips->contains('3.130.192.231'));
        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    public function testFailedFetchUsesTheCachedList(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse("3.18.12.63\n"),
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('', ['error' => 'timed out']),
        ]);
        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')
            ->twice()
            ->with('Stripe\'s webhook IPs couldn\'t be fetched, so the cached copy is used.', \Mockery::type('array'));
        $ips = new StripeWebhookIps($httpClient, $this->cache, $logger);

        $this->assertTrue($ips->contains('3.18.12.63'));

        // another request (a new instance), while stripe.com's down
        $ips = new StripeWebhookIps($httpClient, $this->cache, $logger);
        $this->assertTrue($ips->contains('3.18.12.63'));
        $this->assertTrue($ips->contains('3.18.12.63'));
        $this->assertSame(3, $httpClient->getRequestsCount());
    }

    public function testFailedFetchWithoutACachedList(): void
    {
        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('error')
            ->once()
            ->with('Stripe\'s webhook IPs couldn\'t be fetched & there\'s no cached copy, so the webhook is rejected.', \Mockery::type('array'));
        $ips = new StripeWebhookIps(new MockHttpClient(new MockResponse('', ['error' => 'timed out'])), $this->cache, $logger);

        $this->assertFalse($ips->contains('3.18.12.63'));
    }

    public function testListWithoutIpsDoesntReplaceTheCachedList(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse("3.18.12.63\n"),
            new MockResponse('<html><body>Something went wrong</body></html>'),
            new MockResponse('', ['http_code' => 503]),
        ]);
        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')->twice();
        $ips = new StripeWebhookIps($httpClient, $this->cache, $logger);

        $this->assertTrue($ips->contains('3.18.12.63'));
        $this->assertFalse($ips->contains('<html><body>Something went wrong</body></html>'));
        // still the first list
        $this->assertTrue($ips->contains('3.18.12.63'));
    }

    public function testMatchesIpv6WrittenAnotherWay(): void
    {
        $ips = new StripeWebhookIps(new MockHttpClient(new MockResponse("3.18.12.63\n2600:1f18:1::1\n")), $this->cache);

        $this->assertTrue($ips->contains('2600:1F18:1:0::1'));
    }

    public function testCapsTheTotalTime(): void
    {
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::assertSame(3.0, (float) $options['max_duration']);

            return new MockResponse("3.18.12.63\n");
        });

        $this->assertTrue(new StripeWebhookIps($httpClient, $this->cache)->contains('3.18.12.63'));
    }

    public function testRequestsStripesList(): void
    {
        $httpClient = new MockHttpClient(static function (string $method, string $url): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame(StripeWebhookIps::URL, $url);

            return new MockResponse("3.18.12.63\n");
        });

        $this->assertTrue(new StripeWebhookIps($httpClient, $this->cache)->contains('3.18.12.63'));
    }
}
