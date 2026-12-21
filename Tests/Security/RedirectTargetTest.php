<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Xm\SymfonyBundle\Security\RedirectTarget;
use Xm\SymfonyBundle\Test\BaseTestCase;

class RedirectTargetTest extends BaseTestCase
{
    /** @return \Generator<string, array{string}> */
    public static function ownUrlProvider(): \Generator
    {
        yield 'path' => ['/admin/users'];
        yield 'path with query & fragment' => ['/profile?tab=1#section'];
        yield 'the home page' => ['/'];
        yield 'https on this site' => ['https://example.com/admin'];
    }

    #[DataProvider('ownUrlProvider')]
    public function testIsOwnUrl(string $url): void
    {
        $this->assertTrue(RedirectTarget::isOwnUrl($this->request(), $url));
    }

    /** @return \Generator<string, array{string}> */
    public static function otherUrlProvider(): \Generator
    {
        yield 'another site' => ['https://other.example.org/'];
        yield 'this site over http' => ['http://example.com/admin'];
        yield 'this site without a path' => ['https://example.com'];
        yield 'protocol relative' => ['//other.example.org'];
        yield 'backslash protocol relative' => ['/\other.example.org'];
        yield 'user info' => ['https://example.com@other.example.org'];
        yield 'a longer host' => ['https://example.com.other.example.org/'];
        yield 'a tab after the slash' => ["/\t/other.example.org"];
        yield 'a newline after the slash' => ["/\n/other.example.org"];
        yield 'a carriage return in the path' => ["/admin\r\nLocation: https://other.example.org/"];
        yield 'a space' => ['/ /other.example.org'];
        yield 'a tab in an https URL' => ["https://example.com/\t"];
        yield 'a null byte' => ["/admin\0"];
        yield 'delete' => ["/admin\x7F"];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'empty' => [''];
    }

    #[DataProvider('otherUrlProvider')]
    public function testIsntOwnUrl(string $url): void
    {
        $this->assertFalse(RedirectTarget::isOwnUrl($this->request(), $url));
    }

    private function request(): Request
    {
        return Request::create('https://example.com/login');
    }
}
