<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Util;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Validator\Constraints\UrlValidator;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class Assert extends \Webmozart\Assert\Assert
{
    /** @var (\Closure(): ?LoggerInterface)|null */
    private static ?\Closure $defaultLogger = null;

    /**
     * The logger to use when one isn't passed. Set by XmSymfonyBundle, as nothing can be injected into a static class.
     *
     * @param \Closure(): ?LoggerInterface $logger only called when there's something to log
     */
    public static function setDefaultLogger(\Closure $logger): void
    {
        self::$defaultLogger = $logger;
    }

    /**
     * Does nothing if another logger's been set since, eg by a kernel booted after the one that's shutting down.
     */
    public static function clearDefaultLogger(\Closure $logger): void
    {
        if ($logger === self::$defaultLogger) {
            self::$defaultLogger = null;
        }
    }

    public static function passwordComplexity(
        string $password,
        array $userData,
        ?int $minimum = null,
        ?PasswordStrengthInterface $passwordStrength = null,
    ): void {
        $minimum ??= 2;
        $passwordStrength ??= new PasswordStrength();

        $score = $passwordStrength($password, $userData)['score'];

        if ($score <= $minimum) {
            throw new \InvalidArgumentException(\sprintf('The password complexity is %d out of 4 (minimum: %d).', $score, $minimum));
        }
    }

    /**
     * Allows the password if haveibeenpwned.com can't be reached or its response is invalid, so an outage there doesn't
     * stop passwords from being set. That's logged as an error, to the app's logger unless one's passed.
     */
    public static function compromisedPassword(
        #[\SensitiveParameter]
        string $password,
        ?HttpClientInterface $httpClient = null,
        ?LoggerInterface $logger = null,
    ): void {
        $endpoint = 'https://api.pwnedpasswords.com/range/%s';
        $httpClient ??= HttpClient::create();

        $hash = strtoupper(sha1($password));
        $hashPrefix = substr($hash, 0, 5);
        $url = \sprintf($endpoint, $hashPrefix);

        try {
            $result = $httpClient->request('GET', $url, [
                'timeout'      => 3,
                'max_duration' => 3,
            ])->getContent();
        } catch (ExceptionInterface $e) {
            self::logger($logger)?->error('Unable to check for compromised password, so it was allowed. HTTP error: {error}', [
                // the URL in the message has the start of the password's hash
                'error' => str_replace($hashPrefix, '*****', $e->getMessage()),
            ]);

            return;
        }

        $badResponse = false;

        foreach (explode("\r\n", $result) as $line) {
            if (!preg_match('/^([0-9A-F]{35}):(\d+)$/', $line, $matches)) {
                $badResponse = true;

                continue;
            }

            // reject if in 3 or more breaches
            if ($hashPrefix.$matches[1] === $hash && 3 <= (int) $matches[2]) {
                throw new \InvalidArgumentException('The entered password has been compromised.');
            }
        }

        if ($badResponse) {
            self::logger($logger)?->error('Unable to fully check for compromised password, so it was allowed. Bad response.');
        }
    }

    private static function logger(?LoggerInterface $logger): ?LoggerInterface
    {
        if (null !== $logger || null === self::$defaultLogger) {
            return $logger;
        }

        return (self::$defaultLogger)();
    }

    public static function url(
        $value,
        $protocols = ['http', 'https'],
        string $message = '',
    ): void {
        self::notEmpty($protocols, 'At least 1 protocol is required. Got 0.');

        self::regex(
            $value,
            \sprintf(UrlValidator::PATTERN, implode('|', $protocols)),
            $message ?: 'Expected a value to be a URL with protocol(s) '.implode(',', $protocols).'. Got: %s',
        );
    }

    public static function nullOrUrl(
        $value,
        $protocols = ['http', 'https'],
        string $message = '',
    ): void {
        if (null === $value) {
            return;
        }

        self::url($value, $protocols, $message);
    }

    public static function allScalarRecursive(array $value, string $message = ''): void
    {
        foreach ($value as $key => $_value) {
            if (\is_array($_value)) {
                self::allScalarRecursive($_value, $message);
            } else {
                self::nullOrScalar($_value, $message ?: 'Expected a scalar. Got: %s for '.$key);
            }
        }
    }
}
