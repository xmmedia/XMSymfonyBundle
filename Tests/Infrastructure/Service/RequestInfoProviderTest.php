<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\Infrastructure\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Xm\SymfonyBundle\Infrastructure\Service\RequestInfoProvider;
use Xm\SymfonyBundle\Test\BaseTestCase;

class RequestInfoProviderTest extends BaseTestCase
{
    public function test(): void
    {
        $faker = $this->faker();
        $userAgent = $faker->userAgent();
        $ipAddress = $faker->ipv4();

        $request = Request::create('/', server: ['HTTP_USER_AGENT' => $userAgent, 'REMOTE_ADDR' => $ipAddress]);
        $provider = $this->provider($request);

        $this->assertSame($request, $provider->currentRequest());
        $this->assertSame($userAgent, $provider->userAgent());
        $this->assertSame($ipAddress, $provider->ipAddress());
    }

    public function testLongUserAgentIsCut(): void
    {
        $provider = $this->provider(Request::create('/', server: ['HTTP_USER_AGENT' => str_repeat('é', 501)]));

        $this->assertSame(str_repeat('é', 500), $provider->userAgent());
    }

    public function testNoUserAgent(): void
    {
        $request = Request::create('/');
        $request->headers->remove('User-Agent');

        $this->assertNull($this->provider($request)->userAgent());
    }

    public function testNoRequest(): void
    {
        $provider = new RequestInfoProvider(new RequestStack());

        $this->assertNull($provider->currentRequest());
        $this->assertNull($provider->userAgent());
        $this->assertNull($provider->ipAddress());
    }

    private function provider(Request $request): RequestInfoProvider
    {
        $requestStack = new RequestStack();
        $requestStack->push($request);

        return new RequestInfoProvider($requestStack);
    }
}
