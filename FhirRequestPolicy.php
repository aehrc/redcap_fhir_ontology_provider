<?php
/**
 *
 *
 * CSIRO Open Source Software Licence Agreement (variation of the BSD / MIT License)
 * Copyright (c) 2018, Commonwealth Scientific and Industrial Research Organisation (CSIRO) ABN 41 687 119 230.
 * All rights reserved. CSIRO is willing to grant you a licence to this FhirOntologyAutocompleteModule on the following terms, except where otherwise indicated for third party material.
 * Redistribution and use of this software in source and binary forms, with or without modification, are permitted provided that the following conditions are met:
 * Redistributions of source code must retain the above copyright notice, this list of conditions and the following disclaimer.
 * Redistributions in binary form must reproduce the above copyright notice, this list of conditions and the following disclaimer in the documentation and/or other materials provided with the distribution.
 * Neither the name of CSIRO nor the names of its contributors may be used to endorse or promote products derived from this software without specific prior written permission of CSIRO.
 * EXCEPT AS EXPRESSLY STATED IN THIS AGREEMENT AND TO THE FULL EXTENT PERMITTED BY APPLICABLE LAW, THE SOFTWARE IS PROVIDED "AS-IS". CSIRO MAKES NO REPRESENTATIONS, WARRANTIES OR CONDITIONS OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO ANY REPRESENTATIONS, WARRANTIES OR CONDITIONS REGARDING THE CONTENTS OR ACCURACY OF THE SOFTWARE, OR OF TITLE, MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE, NON-INFRINGEMENT, THE ABSENCE OF LATENT OR OTHER DEFECTS, OR THE PRESENCE OR ABSENCE OF ERRORS, WHETHER OR NOT DISCOVERABLE.
 * TO THE FULL EXTENT PERMITTED BY APPLICABLE LAW, IN NO EVENT SHALL CSIRO BE LIABLE ON ANY LEGAL THEORY (INCLUDING, WITHOUT LIMITATION, IN AN ACTION FOR BREACH OF CONTRACT, NEGLIGENCE OR OTHERWISE) FOR ANY CLAIM, LOSS, DAMAGES OR OTHER LIABILITY HOWSOEVER INCURRED.  WITHOUT LIMITING THE SCOPE OF THE PREVIOUS SENTENCE THE EXCLUSION OF LIABILITY SHALL INCLUDE: LOSS OF PRODUCTION OR OPERATION TIME, LOSS, DAMAGE OR CORRUPTION OF DATA OR RECORDS; OR LOSS OF ANTICIPATED SAVINGS, OPPORTUNITY, REVENUE, PROFIT OR GOODWILL, OR OTHER ECONOMIC LOSS; OR ANY SPECIAL, INCIDENTAL, INDIRECT, CONSEQUENTIAL, PUNITIVE OR EXEMPLARY DAMAGES, ARISING OUT OF OR IN CONNECTION WITH THIS AGREEMENT, ACCESS OF THE SOFTWARE OR ANY OTHER DEALINGS WITH THE SOFTWARE, EVEN IF CSIRO HAS BEEN ADVISED OF THE POSSIBILITY OF SUCH CLAIM, LOSS, DAMAGES OR OTHER LIABILITY.
 * APPLICABLE LEGISLATION SUCH AS THE AUSTRALIAN CONSUMER LAW MAY APPLY REPRESENTATIONS, WARRANTIES, OR CONDITIONS, OR IMPOSES OBLIGATIONS OR LIABILITY ON CSIRO THAT CANNOT BE EXCLUDED, RESTRICTED OR MODIFIED TO THE FULL EXTENT SET OUT IN THE EXPRESS TERMS OF THIS CLAUSE ABOVE "CONSUMER GUARANTEES".  TO THE EXTENT THAT SUCH CONSUMER GUARANTEES CONTINUE TO APPLY, THEN TO THE FULL EXTENT PERMITTED BY THE APPLICABLE LEGISLATION, THE LIABILITY OF CSIRO UNDER THE RELEVANT CONSUMER GUARANTEE IS LIMITED (WHERE PERMITTED AT CSIRO'S OPTION) TO ONE OF FOLLOWING REMEDIES OR SUBSTANTIALLY EQUIVALENT REMEDIES:
 * (a)               THE REPLACEMENT OF THE SOFTWARE, THE SUPPLY OF EQUIVALENT SOFTWARE, OR SUPPLYING RELEVANT SERVICES AGAIN;
 * (b)               THE REPAIR OF THE SOFTWARE;
 * (c)               THE PAYMENT OF THE COST OF REPLACING THE SOFTWARE, OF ACQUIRING EQUIVALENT SOFTWARE, HAVING THE RELEVANT SERVICES SUPPLIED AGAIN, OR HAVING THE SOFTWARE REPAIRED.
 * IN THIS CLAUSE, CSIRO INCLUDES ANY THIRD PARTY AUTHOR OR OWNER OF ANY PART OF THE SOFTWARE OR MATERIAL DISTRIBUTED WITH IT.  CSIRO MAY ENFORCE ANY RIGHTS ON BEHALF OF THE RELEVANT THIRD PARTY.
 * Third Party Components
 * The following third party components are distributed with the Software.  You agree to comply with the licence terms for these components as part of accessing the Software.  Other third party software may also be identified in separate files distributed with the Software.
 *
 *
 *
 */

namespace AEHRC\FhirOntologyAutocompleteExternalModule;

/**
 * Pure decision logic for outbound FHIR requests. Deliberately free of I/O,
 * REDCap and the External Modules framework, so it can be exercised by
 * tests/run.php without a REDCap instance - the module has no other
 * automated verification.
 *
 * The module keeps the settings reads and writes; this class only decides.
 */
class FhirRequestPolicy
{
    /** Fallback timeout (seconds) used when the 'fhir_timeout' setting is blank or invalid. */
    const DEFAULT_TIMEOUT = 10;
    /** Consecutive failures required before the circuit breaker opens. */
    const BREAKER_FAILURE_THRESHOLD = 3;
    /** How long (seconds) the breaker stays open before allowing a trial request. */
    const BREAKER_OPEN_SECONDS = 60;
    /**
     * Fraction of the timeout a call must consume before it is treated as evidence
     * of server health. A fast rejection (e.g. a malformed valueset url returning
     * 4xx) must not trip a system-wide breaker.
     */
    const SLOW_CALL_RATIO = 0.8;

    public static function resolveTimeout($setting, $default = self::DEFAULT_TIMEOUT)
    {
        if (is_numeric($setting) && (int)$setting > 0) {
            return (int)$setting;
        }
        return $default;
    }

    /**
     * Whether a lookup's answer shows the server accepted the client-credentials token it carried:
     * a result, or a refusal that comes after the token was checked (a 403, a 404 for an unknown
     * code, a 400 or 422 for a bad request). Not a 401, nor a proxy's 407 or a gateway's 408 or
     * 429, which can come before any token check; a timeout, a connection or certificate failure,
     * or a 5xx shows nothing either.
     *
     * @param string|false|null $result
     */
    public static function tokenWasAccepted($result, ?int $status): bool
    {
        return is_string($result)
            || ($status !== null && $status >= 400 && $status < 500 && !in_array($status, [401, 407, 408, 429], true));
    }

    public static function countsAsFailure($elapsedSeconds, $timeout)
    {
        return $elapsedSeconds >= (self::SLOW_CALL_RATIO * $timeout);
    }

    /** True while the breaker is open and callers should fail fast. */
    public static function isOpen($openUntil, $now)
    {
        return (int)$openUntil > 0 && $now < (int)$openUntil;
    }

    /** True when a window was set but has elapsed, so the caller should re-arm and probe. */
    public static function needsRearm($openUntil, $now)
    {
        return (int)$openUntil > 0 && $now >= (int)$openUntil;
    }

    public static function nextFailureCount($current)
    {
        return (int)$current + 1;
    }

    public static function opensBreaker($failureCount, $threshold = self::BREAKER_FAILURE_THRESHOLD)
    {
        return (int)$failureCount >= $threshold;
    }

    /**
     * Whether a checkbox setting is ticked. The EM config dialog saves a checkbox as a JSON
     * boolean; never saved is null. Strict, so a stray string such as "false" isn't ticked.
     *
     * @param mixed $value
     */
    public static function isTicked($value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /**
     * Whether an HTTP status is a redirect: any 3xx but 304 Not Modified, which sends you nowhere.
     * (libcurl follows a Location on any of them, 300 Multiple Choices included.)
     *
     * @param mixed $status
     */
    public static function isRedirectStatus($status): bool
    {
        $status = (int) $status;
        return $status >= 300 && $status <= 399 && $status !== 304;
    }

    /**
     * The status of a stream-wrapper response (from its first header line), or null if there is none.
     *
     * @param array<int, string> $responseHeaders
     */
    public static function responseStatus(array $responseHeaders): ?int
    {
        if (!isset($responseHeaders[0]) || preg_match('#^HTTP/\S+\s+(\d{3})\b#', (string) $responseHeaders[0], $m) !== 1) {
            return null;
        }
        return (int) $m[1];
    }

    /**
     * Whether a curl error number means the server's TLS certificate couldn't be verified:
     * CURLE_PEER_FAILED_VERIFICATION (60, which absorbed CURLE_SSL_CACERT) or its old number 51.
     */
    public static function isCertificateError(int $errno): bool
    {
        return $errno === 60 || $errno === 51;
    }

    /**
     * Whether a curl error number means PHP's own CA bundle couldn't be loaded (CURLE_SSL_CACERT_BADFILE,
     * 77: curl.cainfo names a file that isn't there or isn't a bundle) - this server's setup, not the
     * remote certificate.
     */
    public static function isCaBundleError(int $errno): bool
    {
        return $errno === 77;
    }

    /** Below this many seconds left, a retry with REDCap's CA bundle isn't worth sending. */
    public const MIN_BUNDLE_RETRY_SECONDS = 0.1;

    /**
     * Whether a request whose certificate check failed may be sent once more with REDCap's CA bundle,
     * and how long that retry may take: null for no retry, INF when there's no timeout, else the
     * seconds left of $timeout after $elapsed.
     *
     * Only when REDCap's bundle is to be used ($haveBundle: core's "CA certificates" setting is on,
     * the module's skip setting isn't ticked, the file is there) and the failure came on the first
     * connection ($redirectCount 0). A certificate failure there is in the TLS handshake, before any
     * of the request is sent, so the retry never sends a request twice; after a followed redirect the
     * earlier server already had it.
     *
     * @param mixed $timeout the module's timeout setting, in seconds
     */
    public static function bundleRetryTimeLeft(bool $haveBundle, int $redirectCount, $timeout, float $elapsed): ?float
    {
        if (!$haveBundle || $redirectCount > 0) {
            return null;
        }
        if (!is_numeric($timeout) || (float) $timeout <= 0) {
            return INF;
        }
        $left = (float) $timeout - $elapsed;
        return $left >= self::MIN_BUNDLE_RETRY_SECONDS ? $left : null;
    }

    /**
     * Whether the stream wrapper's warnings say PHP's own CA file couldn't be loaded (openssl.cafile
     * names a file that isn't there, or holds no certificates) - this server's setup, as curl's
     * errno 77 is, not the remote certificate.
     *
     * @param array<int, string> $warnings
     */
    public static function isCaFileWarning(array $warnings): bool
    {
        foreach ($warnings as $warning) {
            if (stripos($warning, 'failed loading cafile') !== false || stripos($warning, 'no valid certs found cafile') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the stream wrapper's warnings say the server's TLS certificate couldn't be verified:
     * OpenSSL's "certificate verify failed" (untrusted, self-signed, expired), or PHP's own host name
     * check ("Peer certificate CN=... did not match expected CN=..."). Not "Failed to enable crypto"
     * on its own, which any failed handshake gives.
     *
     * @param array<int, string> $warnings
     */
    public static function isCertificateWarning(array $warnings): bool
    {
        foreach ($warnings as $warning) {
            if (stripos($warning, 'certificate verify failed') !== false
                || preg_match('/Peer certificate .* did not match expected/i', $warning) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a stream-wrapper response (its $http_response_header lines) is a redirect - which
     * the file_get_contents fallback doesn't follow, since the Authorization header would go with it.
     *
     * @param array<int, string> $responseHeaders
     */
    public static function isRedirectResponse(array $responseHeaders): bool
    {
        $status = self::responseStatus($responseHeaders);
        return $status !== null && self::isRedirectStatus($status);
    }

    /**
     * A redirect's Location made absolute against the URL that was requested: an absolute URL is
     * returned as is, '//host/path' takes the request's scheme, '/path' its origin, a '?query' its
     * path, an empty Location or a '#fragment' its path and query (RFC 3986 5.2.2), and any other
     * relative reference its directory (dot segments are left as they are). Null if the request
     * URL can't be parsed.
     */
    public static function resolveLocation(string $location, string $requestUrl): ?string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return $location;
        }
        $base = parse_url($requestUrl);
        if (!is_array($base) || !isset($base['scheme'], $base['host'])) {
            return null;
        }
        if (strpos($location, '//') === 0) {
            return $base['scheme'] . ':' . $location;
        }
        $origin = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
        if (strpos($location, '/') === 0) {
            return $origin . $location;
        }
        $path = $base['path'] ?? '/';
        if ($location === '' || $location[0] === '#') {
            return $origin . $path . (isset($base['query']) ? '?' . $base['query'] : '') . $location;
        }
        if ($location[0] === '?') {
            return $origin . $path . $location;
        }
        return $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    /** A URL without its query string and fragment. */
    public static function withoutQuery(string $url): string
    {
        return preg_replace('/[?#].*$/s', '', $url) ?? $url;
    }

    /**
     * Where a stream-wrapper response's redirect points: its Location header (the last, if there
     * are several), or null if it has none.
     *
     * @param array<int, string> $responseHeaders
     */
    public static function redirectLocation(array $responseHeaders): ?string
    {
        $location = null;
        foreach ($responseHeaders as $line) {
            if (preg_match('/^Location:\s*(.*?)\s*$/i', (string) $line, $m) === 1 && $m[1] !== '') {
                $location = $m[1];
            }
        }
        return $location;
    }

    /**
     * The access token a token endpoint returned, if it can be sent in an Authorization header,
     * else null: printable ASCII with no spaces or control characters, so above all no CR/LF to
     * inject headers into every FHIR request. (Looser than RFC 6750's b64token on purpose: real
     * servers issue tokens with ! # | and the like, which can't inject anything. \z, not $: $
     * also matches before a trailing newline.)
     *
     * @param mixed $value
     * @psalm-taint-escape header
     */
    public static function bearerToken($value): ?string
    {
        // (a JSON-number token - unusual, but it worked before this check - is its digits)
        if (is_int($value)) {
            $value = (string) $value;
        }
        return (is_string($value) && preg_match('/^[\x21-\x7E]+\z/', $value) === 1) ? $value : null;
    }

    /**
     * True when $url addresses the same origin as $baseUri, sits at or below its
     * path, carries no embedded credentials other than a copy of the base's own,
     * and contains no dot-segment traversal. Every URL this module constructs
     * before handing it to the HTTP helper is checked against this, so a
     * malformed or hostile setting cannot make the module request a path or
     * host outside the configured FHIR server *at the point this check runs*.
     *
     * Specifically: scheme, host and port must match; the path must be the base
     * or a descendant; and dot-segment traversal (., .., etc.) is rejected in
     * literal, percent-encoded, double-encoded, backslash-separated, and
     * ;-parameter-stripped forms. The path is inspected after iterative percent-
     * decoding (up to 5 iterations), backslash normalisation, and parameter
     * stripping, to catch multiple encoding layers and obfuscation techniques.
     *
     * The guarantee is specific to dot-segment traversal and the path component.
     * Query strings are not inspected. Encoding techniques that modern servers
     * reject per the Unicode spec (e.g. overlong UTF-8 sequences) are not blocked
     * — the module constructs every outbound path from fixed components so such
     * sequences never appear in practice.
     *
     * This is NOT a general SSRF guard. It performs no DNS resolution, so a
     * configured host that resolves (now or later) to a link-local or private
     * address passes unchanged. It also does not see what happens after the
     * request leaves this check. The module refuses HTTP redirects by default,
     * so a terminology server that replies
     * 302 -> http://169.254.169.254/latest/meta-data/ is not followed there; but
     * an admin who ticks "Follow HTTP redirects from the terminology server" turns
     * that back on, and then the redirect target is not checked here. DNS
     * rebinding is also outside what this check covers.
     */
    public static function isWithinBase($url, $baseUri)
    {
        if (!is_string($url) || !is_string($baseUri) || '' === $url || '' === $baseUri) {
            return false;
        }
        $u = parse_url($url);
        $b = parse_url($baseUri);
        if (!is_array($u) || !is_array($b)) {
            return false;
        }
        // Credentials in the URL can disguise the host, so they are rejected unless
        // they exactly match the userinfo already configured on the base itself -
        // otherwise a site that legitimately configures fhir_api_url as
        // https://user:pass@host/fhir would have every request rejected, failing
        // silently with an empty result rather than the useful error this PR is
        // trying to surface elsewhere.
        $uUser = isset($u['user']) ? $u['user'] : null;
        $uPass = isset($u['pass']) ? $u['pass'] : null;
        if (null !== $uUser || null !== $uPass) {
            $bUser = isset($b['user']) ? $b['user'] : null;
            $bPass = isset($b['pass']) ? $b['pass'] : null;
            if ($uUser !== $bUser || $uPass !== $bPass) {
                return false;
            }
        }
        foreach (array('scheme', 'host') as $part) {
            if (!isset($u[$part]) || !isset($b[$part])) {
                return false;
            }
            if (strtolower($u[$part]) !== strtolower($b[$part])) {
                return false;
            }
        }
        // Scheme is already confirmed equal above, but that alone does not make it
        // a valid HTTP(S) URL - without this, isWithinBase($baseOverride, $baseOverride)
        // (used by validateSettings() as a well-formedness check) would accept
        // schemes such as gopher:// or ftp:// as well-formed.
        if (!in_array(strtolower($u['scheme']), array('http', 'https'))) {
            return false;
        }
        if (self::port($u) !== self::port($b)) {
            return false;
        }
        $urlPath = isset($u['path']) ? $u['path'] : '/';
        $basePath = isset($b['path']) ? rtrim($b['path'], '/') : '';

        // Reject paths containing dot segments (literal or percent-encoded).
        if (self::containsDotSegment($urlPath)) {
            return false;
        }

        if ('' === $basePath) {
            return true;
        }
        // Exact match, or a descendant - "/fhirX" must not pass against base "/fhir".
        return $urlPath === $basePath || 0 === strpos($urlPath, $basePath . '/');
    }

    private static function port($parts)
    {
        if (isset($parts['port'])) {
            return (int)$parts['port'];
        }
        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        if ('https' === $scheme) {
            return 443;
        }
        if ('http' === $scheme) {
            return 80;
        }
        return 0;
    }

    /**
     * Returns true if $path contains any dot segment (. or .. or longer all-dot
     * sequences) either literal, percent-encoded, or hidden behind path parameters
     * and backslash separators. The check decodes all percent escapes iteratively
     * (up to 5 times to prevent loops), normalizes backslashes to forward slashes,
     * and strips path parameters (;-delimited) before checking segment names.
     */
    private static function containsDotSegment($path)
    {
        // Iteratively decode all percent escapes to handle multi-encoded forms,
        // up to 5 iterations to prevent infinite loops.
        for ($i = 0; $i < 5; $i++) {
            $before = $path;
            $path = rawurldecode($path);
            if ($path === $before) {
                break; // No more decoding possible.
            }
        }

        // Normalize backslashes to forward slashes so they are treated as path separators.
        $path = str_replace('\\', '/', $path);

        // Split by / and check each segment.
        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            // Strip path parameters (everything after the first ;).
            $paramPos = strpos($segment, ';');
            if (false !== $paramPos) {
                $segment = substr($segment, 0, $paramPos);
            }

            // Reject segments that consist entirely of dots (., .., ..., etc).
            if ('' !== $segment && strlen($segment) === substr_count($segment, '.')) {
                return true;
            }
        }
        return false;
    }
}
