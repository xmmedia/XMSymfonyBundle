<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class RequestInfoProvider
{
    public const int USER_AGENT_MAX_LENGTH = 500;

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function currentRequest(): ?Request
    {
        return $this->requestStack->getCurrentRequest();
    }

    /**
     * Cut because it's recorded with every command & event, & can be as long as the server allows for a header (8 KB by
     * default in Apache), so a flood of requests could fill the database.
     */
    public function userAgent(): ?string
    {
        $userAgent = $this->currentRequest()?->headers->get('User-Agent');

        return null === $userAgent ? null : mb_substr($userAgent, 0, self::USER_AGENT_MAX_LENGTH);
    }

    public function ipAddress(): ?string
    {
        return $this->currentRequest()?->getClientIp();
    }
}
