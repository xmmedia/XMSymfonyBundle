<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Security;

use Symfony\Component\HttpFoundation\Request;

/**
 * Whether a URL to redirect to after signing in (or anything else that comes from the request) is on this site.
 *
 * The target can come from the query string (`_target_path`), so anyone can put anything in it, & Symfony's success
 * handler follows any absolute URL: HttpUtils can check the host, but only once its domain regexps are set, which the
 * security bundle doesn't do. Only a path or an https URL on the request's host is allowed. "//example.com" &
 * "/\example.com" aren't paths a site links to, so they're turned down too (HttpUtils would keep them on the site).
 * Neither is a URL with a space or control character in it: browsers strip tabs & newlines before parsing, so
 * "/<tab>/example.com" would be "//example.com" to a caller that sends it as it is, & a newline breaks the header.
 */
final class RedirectTarget
{
    public static function isOwnUrl(Request $request, string $url): bool
    {
        if (1 === preg_match('/[\x00-\x20\x7F]/', $url)) {
            return false;
        }

        if (str_starts_with($url, '/')
            && !str_starts_with($url, '//')
            && !str_starts_with($url, '/\\')
        ) {
            return true;
        }

        return str_starts_with($url, 'https://'.$request->getHttpHost().'/');
    }
}
