<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Infrastructure\Stripe;

use Carbon\Carbon;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Stripe's webhook IPs (https://docs.stripe.com/ips#webhook-notifications), for checking a webhook came from Stripe, as
 * well as its signature (https://docs.stripe.com/events/set-up-events#signature-checking). Check the signature first:
 * it's local & quick, so only a signed request fetches the list.
 *
 * The list's fetched each time & the last one fetched is kept in cache.app (in the share dir from Symfony 7.4, so it's
 * kept between releases when APP_SHARE_DIR is) & used when a fetch fails. Only with no cached copy does a failed fetch
 * mean contains() is false, so the webhook's rejected (Stripe sends it again later).
 */
final readonly class StripeWebhookIps
{
    public const string URL = 'https://stripe.com/files/ips/ips_webhooks.txt';
    private const string CACHE_KEY = 'stripe_webhook_ips';
    private const int TIMEOUT = 3;

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheItemPoolInterface $cache,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Fetches Stripe's list (& saves it to the cache) each time it's called, so call it once per webhook.
     * IpUtils compares the addresses, so an IPv6 address written another way still matches.
     */
    #[\NoDiscard]
    public function contains(string $ip): bool
    {
        $ips = $this->ips();

        return [] !== $ips && IpUtils::checkIp($ip, $ips);
    }

    /**
     * @return list<string>
     */
    private function ips(): array
    {
        $item = $this->cache->getItem(self::CACHE_KEY);

        try {
            $ips = $this->fetch();
        } catch (ExceptionInterface|\UnexpectedValueException $e) {
            /** @var array{ips: list<string>, fetchedAt: int}|null $cached */
            $cached = $item->isHit() ? $item->get() : null;

            if (null === $cached) {
                $this->logger?->error('Stripe\'s webhook IPs couldn\'t be fetched & there\'s no cached copy, so the webhook is rejected.', [
                    'exception' => $e,
                ]);

                return [];
            }

            $this->logger?->warning('Stripe\'s webhook IPs couldn\'t be fetched, so the cached copy is used.', [
                'exception' => $e,
                'fetchedAt' => Carbon::createFromTimestamp($cached['fetchedAt'])->toIso8601String(),
            ]);

            return $cached['ips'];
        }

        $item->set(['ips' => $ips, 'fetchedAt' => Carbon::now()->getTimestamp()]);
        $this->cache->save($item);

        return $ips;
    }

    /**
     * @return list<string>
     */
    private function fetch(): array
    {
        $content = $this->httpClient->request('GET', self::URL, [
            'timeout'      => self::TIMEOUT,
            'max_duration' => self::TIMEOUT,
        ])->getContent();

        $ips = array_values(array_filter(
            array_map(trim(...), explode("\n", $content)),
            static fn (string $ip): bool => false !== filter_var($ip, \FILTER_VALIDATE_IP),
        ));

        if ([] === $ips) {
            throw new \UnexpectedValueException('Stripe\'s webhook IP list has no IPs in it.');
        }

        return $ips;
    }
}
