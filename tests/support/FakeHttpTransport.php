<?php

namespace AEHRC\FhirOntologyAutocompleteExternalModule {

    /**
     * Records every outbound request the module makes and returns a
     * configurable canned response - so a test can assert both what was sent
     * (e.g. the timeout, headers, or URL actually threaded through) and control
     * what comes back. Unit-test only - see tests/system/RealHttpFunctions.php
     * for the system tests' equivalent, which makes real network calls instead.
     *
     * The module makes its own curl calls directly (curlGetWithTotalTimeout()/
     * curlPostWithTotalTimeout()) rather than delegating to REDCap core's
     * http_get()/http_post(), specifically so it can set CURLOPT_TIMEOUT - core's
     * own helpers only ever set the connect timeout. So this fakes the raw
     * curl_* functions themselves, not http_get()/http_post().
     */
    class FakeHttpTransport
    {
        /** @var list<array<string, mixed>> */
        public static array $calls = [];

        /** @var string|false */
        public static $response = false;

        /** The status curl_getinfo() reports - set a 3xx to simulate a redirect. */
        public static int $httpCode = 200;

        /** curl_getinfo()'s redirect_url: where an unfollowed redirect pointed. */
        public static string $redirectUrl = '';

        /** curl_getinfo()'s redirect_count: how many redirects curl followed. */
        public static int $redirectCount = 0;

        /** curl_errno(): e.g. CURLE_OPERATION_TIMEDOUT or 60 (certificate) with an http_code of 0. */
        public static int $errno = 0;

        /** curl_getinfo(CURLINFO_HTTP_CONNECTCODE): a proxy's answer to an https CONNECT. */
        public static int $connectCode = 0;

        /**
         * Answers for the next requests, in order, each [body, http_code]: a request takes the
         * first, and the static $response/$httpCode report it. Empty = always $response/$httpCode.
         *
         * @var list<array{0: string|false, 1: int}>
         */
        public static array $queue = [];

        /** Seconds curl_exec() takes, for the circuit breaker's slow-failure rule. */
        public static float $delay = 0.0;

        public static function reset(): void
        {
            self::$calls = [];
            self::$response = false;
            self::$httpCode = 200;
            self::$redirectUrl = '';
            self::$redirectCount = 0;
            self::$errno = 0;
            self::$connectCode = 0;
            self::$queue = [];
            self::$delay = 0.0;
        }
    }

    /** A fake curl "handle" - just an object collecting every curl_setopt() call. */
    class FakeCurlHandle
    {
        /** @var array<int, mixed> */
        public array $options = [];
    }

    // Namespaced function fallback: PHP looks for a function in the CURRENT
    // namespace before falling back to the global one, so defining these here
    // shadows the real curl_*()/sameHostUrl() for this module's code
    // specifically, without touching production code at all. function_exists()
    // is unaffected by this (it always resolves against the global namespace
    // when given a plain string), so the module's own function_exists('curl_init')
    // check still sees whatever is really installed - these fakes only intercept
    // the module's own unqualified curl_init(...) etc. call sites.

    function curl_init($url = null)
    {
        $handle = new FakeCurlHandle();
        if (null !== $url) {
            $handle->options[CURLOPT_URL] = $url;
        }
        return $handle;
    }

    function curl_setopt($handle, $option, $value)
    {
        $handle->options[$option] = $value;
        return true;
    }

    function curl_exec($handle)
    {
        $isPost = array_key_exists(CURLOPT_POSTFIELDS, $handle->options);
        recordCall($handle, $isPost);
        if (FakeHttpTransport::$queue !== []) {
            [FakeHttpTransport::$response, FakeHttpTransport::$httpCode] = array_shift(FakeHttpTransport::$queue);
        }
        if (FakeHttpTransport::$delay > 0) {
            usleep((int) (FakeHttpTransport::$delay * 1000000));
        }
        return FakeHttpTransport::$response;
    }

    function curl_getinfo($handle, $opt = null)
    {
        if ($opt === CURLINFO_HTTP_CONNECTCODE) {
            return FakeHttpTransport::$connectCode;
        }
        // Reports success (200) unless a test sets FakeHttpTransport::$httpCode
        // (e.g. a 3xx with $redirectUrl, for the redirect setting). Set
        // FakeHttpTransport::$response = false to simulate a failed call instead
        // (matches the old http_get()/http_post() fakes' behavior exactly, so no
        // other test needed to change for this).
        return ['http_code' => FakeHttpTransport::$httpCode, 'redirect_url' => FakeHttpTransport::$redirectUrl,
            'redirect_count' => FakeHttpTransport::$redirectCount];
    }

    function curl_errno($handle)
    {
        return FakeHttpTransport::$errno;
    }

    function sameHostUrl($url)
    {
        return true;
    }

    function recordCall($handle, $isPost)
    {
        FakeHttpTransport::$calls[] = [
            'method' => $isPost ? 'POST' : 'GET',
            'url' => $handle->options[CURLOPT_URL] ?? null,
            'timeout' => $handle->options[CURLOPT_CONNECTTIMEOUT] ?? null,
            'total_timeout' => $handle->options[CURLOPT_TIMEOUT] ?? null,
            'headers' => $handle->options[CURLOPT_HTTPHEADER] ?? [],
            'params' => $handle->options[CURLOPT_POSTFIELDS] ?? null,
            'follow_location' => $handle->options[CURLOPT_FOLLOWLOCATION] ?? null,
            'max_redirs' => $handle->options[CURLOPT_MAXREDIRS] ?? null,
            'post_redir' => $handle->options[CURLOPT_POSTREDIR] ?? null,
            'post' => $handle->options[CURLOPT_POST] ?? null,
            'custom_request' => $handle->options[CURLOPT_CUSTOMREQUEST] ?? null,
            'verify_peer' => $handle->options[CURLOPT_SSL_VERIFYPEER] ?? null,
            'verify_host' => $handle->options[CURLOPT_SSL_VERIFYHOST] ?? null,
            'redir_protocols' => $handle->options[defined('CURLOPT_REDIR_PROTOCOLS_STR') ? CURLOPT_REDIR_PROTOCOLS_STR : CURLOPT_REDIR_PROTOCOLS] ?? null,
        ];
    }
}
