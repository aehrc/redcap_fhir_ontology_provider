<?php

namespace AEHRC\FhirOntologyAutocompleteExternalModule;

use PHPUnit\Framework\TestCase;

final class FhirOntologyAutocompleteExternalModuleTest extends TestCase
{
    private FhirOntologyAutocompleteExternalModule $module;

    protected function setUp(): void
    {
        // OntologyManager is a process-wide singleton in the real framework too;
        // reset so each test starts with no provider registered.
        \OntologyManager::resetForTests();
        \REDCap::resetForTests();
        $this->module = new FhirOntologyAutocompleteExternalModule();
        FakeHttpTransport::reset();
        $_SESSION = [];
        $_GET = [];
        unset($GLOBALS['Proj']);
    }

    // --- registration with OntologyManager ----------------------------------

    public function testCreatingTheModuleRegistersNothing(): void
    {
        $this->assertSame([], \OntologyManager::getOntologyManager()->providers);
    }

    public function testEveryPageHookRegistersTheProviderOnce(): void
    {
        $this->module->redcap_every_page_before_render(1);
        $this->module->redcap_every_page_before_render(1);

        $this->assertSame(
            [$this->module->getServicePrefix() => $this->module],
            \OntologyManager::getOntologyManager()->providers
        );
    }

    // --- getFhirTimeout() ---------------------------------------------------

    public function testFhirTimeoutDefaultsWhenSettingBlank(): void
    {
        $this->assertSame(FhirRequestPolicy::DEFAULT_TIMEOUT, $this->module->getFhirTimeout());
    }

    public function testFhirTimeoutUsesConfiguredValue(): void
    {
        $this->module->systemSettings['fhir_timeout'] = '25';
        $this->assertSame(25, $this->module->getFhirTimeout());
    }

    // --- circuit breaker -----------------------------------------------------

    public function testCircuitClosedByDefault(): void
    {
        $this->assertFalse($this->module->isCircuitOpen());
    }

    public function testCircuitOpensAfterThreeFailures(): void
    {
        $this->module->recordFhirFailure();
        $this->module->recordFhirFailure();
        $this->assertFalse($this->module->isCircuitOpen(), 'two failures must not open the breaker');
        $this->module->recordFhirFailure();
        $this->assertTrue($this->module->isCircuitOpen(), 'three failures must open the breaker');
    }

    public function testRecordFhirFailureIfSlowIgnoresFastFailures(): void
    {
        $this->module->systemSettings['fhir_timeout'] = '10';
        // 0.2s against a 10s timeout is nowhere near the 80% slow-call threshold.
        $this->module->recordFhirFailureIfSlow(0.2);
        $this->module->recordFhirFailureIfSlow(0.2);
        $this->module->recordFhirFailureIfSlow(0.2);
        $this->assertFalse($this->module->isCircuitOpen(), 'fast (e.g. 4xx) failures must never trip the breaker');
    }

    public function testRecordFhirFailureIfSlowCountsSlowFailures(): void
    {
        $this->module->systemSettings['fhir_timeout'] = '10';
        $this->module->recordFhirFailureIfSlow(9.0);
        $this->module->recordFhirFailureIfSlow(9.0);
        $this->module->recordFhirFailureIfSlow(9.0);
        $this->assertTrue($this->module->isCircuitOpen());
    }

    public function testRecordFhirSuccessClearsFailureCount(): void
    {
        $this->module->recordFhirFailure();
        $this->module->recordFhirFailure();
        $this->module->recordFhirSuccess();
        $this->module->recordFhirFailure();
        $this->module->recordFhirFailure();
        $this->assertFalse($this->module->isCircuitOpen(), 'a success must reset the count, not just add to it');
    }

    public function testSearchOntologyFailsFastWithoutCallingHttpWhenBreakerOpen(): void
    {
        $this->module->recordFhirFailure();
        $this->module->recordFhirFailure();
        $this->module->recordFhirFailure();
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';

        $results = $this->module->searchOntology('http://example.test/vs', 'term', 20);

        $this->assertSame([], $results);
        $this->assertCount(0, FakeHttpTransport::$calls, 'an open breaker must fail fast without dialing out');
    }

    // --- getClientCredentialsToken() ---
    // Regression coverage for real historical bugs fixed in ontology-provider-security-audit:
    // the expires_in seconds-vs-ms bug, and the PHP 8 TypeError on a non-JSON/failed response.

    public function testTokenIsFetchedAndCachedWithExpiryInSecondsNotMilliseconds(): void
    {
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1', 'expires_in' => 3600]);
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://example.test/token';
        $this->module->systemSettings['cc_client_id'] = 'id';
        $this->module->systemSettings['cc_client_secret'] = 'secret';

        $before = time();
        $header = $this->module->getAuthHeader();
        $after = time();

        $this->assertSame('Authorization: Bearer tok-1', $header);
        $this->assertCount(1, FakeHttpTransport::$calls, 'should fetch a token on first call');

        // Regression: expires_in (seconds) was previously multiplied by 1000,
        // caching a 3600s token for ~41 days instead of ~1 hour. The real fix
        // also renews slightly early (margin = min(60, floor(lifetime/2))).
        $this->assertGreaterThanOrEqual($before + 3600 - 60, $_SESSION['FHIR_ONTOLOGY_TOKEN_EXPIRES']);
        $this->assertLessThan($after + 3600, $_SESSION['FHIR_ONTOLOGY_TOKEN_EXPIRES']);
    }

    public function testATokenThatIsNotAValidBearerTokenIsRefusedAndNotCached(): void
    {
        // (it would go into an Authorization header on every FHIR request: a CR/LF could inject headers)
        FakeHttpTransport::$response = json_encode(['access_token' => "tok\r\nX-Injected: 1", 'expires_in' => 3600]);
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://example.test/token';
        $this->module->systemSettings['cc_client_id'] = 'id';
        $this->module->systemSettings['cc_client_secret'] = 'secret';

        $this->assertFalse($this->module->getAuthHeader());
        $this->assertCount(1, FakeHttpTransport::$calls, 'the token endpoint was asked');
        $this->assertArrayNotHasKey('FHIR_ONTOLOGY_TOKEN', $_SESSION);
    }

    public function testACachedTokenThatCannotGoInAHeaderIsFetchedAgain(): void
    {
        // (e.g. cached before the check came in)
        $_SESSION['FHIR_ONTOLOGY_TOKEN'] = "old\r\nX-Injected: 1";
        $_SESSION['FHIR_ONTOLOGY_TOKEN_EXPIRES'] = time() + 3600;
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-new', 'expires_in' => 3600]);
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://example.test/token';
        $this->module->systemSettings['cc_client_id'] = 'id';
        $this->module->systemSettings['cc_client_secret'] = 'secret';

        $this->assertSame('Authorization: Bearer tok-new', $this->module->getAuthHeader());
        $this->assertCount(1, FakeHttpTransport::$calls, 'a fresh token was fetched');
    }

    public function testTheSettingsCheckReportsATokenThatCannotGoInAHeader(): void
    {
        $settings = [
            'fhir_api_url' => 'https://example.test/fhir', 'authentication_type' => 'cc',
            'cc_token_endpoint' => 'https://example.test/token', 'cc_client_id' => 'id', 'cc_client_secret' => 'secret',
            'basic_user_id' => '', 'basic_user_password' => '',
            'return_no_result' => false, 'no_result_label' => '', 'no_result_code' => '',
        ];
        FakeHttpTransport::$response = json_encode(['access_token' => "tok\r\nX-Injected: 1"]);
        $this->assertStringContainsString("can't be sent in a header", (string) $this->module->validateSettings($settings));

        FakeHttpTransport::reset();
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1']);
        $this->assertStringNotContainsString("can't be sent in a header", (string) $this->module->validateSettings($settings));
    }

    public function testTheSettingsCheckShowsAResponseWithoutATokenEscapedAndBounded(): void
    {
        $settings = [
            'fhir_api_url' => 'https://example.test/fhir', 'authentication_type' => 'cc',
            'cc_token_endpoint' => 'https://example.test/token', 'cc_client_id' => 'id', 'cc_client_secret' => 'secret',
            'basic_user_id' => '', 'basic_user_password' => '',
            'return_no_result' => false, 'no_result_label' => '', 'no_result_code' => '',
        ];
        FakeHttpTransport::$response = json_encode(['note' => '<script>alert(1)</script>' . str_repeat('x', 2000)]);
        $errors = (string) $this->module->validateSettings($settings);
        $this->assertStringContainsString('no access_token in the response', $errors);
        $this->assertStringNotContainsString('<script>', $errors);
        $this->assertLessThan(1500, strlen($errors), 'the response is bounded');
    }

    public function testCachedUnexpiredTokenIsReusedWithoutRefetching(): void
    {
        // getClientCredentialsToken()'s own httpPost() call has no way to pass a
        // $baseOverride, so it's only allowed through when it exactly matches the
        // configured cc_token_endpoint (see httpPost()'s SSRF containment check) -
        // without this, the call is silently refused before ever reaching the
        // fake transport, and the assertions below would pass for the wrong
        // reason (a rejected call also returns false-ish/no token).
        $this->module->systemSettings['cc_token_endpoint'] = 'https://example.test/token';
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1', 'expires_in' => 3600]);
        $token1 = $this->module->getClientCredentialsToken('https://example.test/token', 'id', 'secret');
        $this->assertCount(1, FakeHttpTransport::$calls);

        $token2 = $this->module->getClientCredentialsToken('https://example.test/token', 'id', 'secret');

        $this->assertSame('tok-1', $token2);
        $this->assertSame($token1, $token2);
        $this->assertCount(1, FakeHttpTransport::$calls, 'a cached, unexpired token must not trigger a second fetch');
    }

    public function testMalformedTokenResponseDoesNotCrashAndReturnsFalse(): void
    {
        // Not valid JSON - decodes to null, and array_key_exists(null) is a
        // fatal TypeError on PHP 8 if the is_array() guard regresses.
        $this->module->systemSettings['cc_token_endpoint'] = 'https://example.test/token';
        FakeHttpTransport::$response = 'not json';

        $token = $this->module->getClientCredentialsToken('https://example.test/token', 'id', 'secret');

        $this->assertFalse($token);
        $this->assertCount(1, FakeHttpTransport::$calls, 'must exercise the fake transport, not be rejected before reaching it');
    }

    public function testFailedTokenHttpCallDoesNotCrashAndReturnsFalse(): void
    {
        $this->module->systemSettings['cc_token_endpoint'] = 'https://example.test/token';
        FakeHttpTransport::$response = false;

        $token = $this->module->getClientCredentialsToken('https://example.test/token', 'id', 'secret');

        $this->assertFalse($token);
        $this->assertCount(1, FakeHttpTransport::$calls, 'must exercise the fake transport, not be rejected before reaching it');
    }

    public function testGetAuthHeaderReturnsFalseWhenTokenFetchFails(): void
    {
        FakeHttpTransport::$response = false;
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://example.test/token';

        // Regression: this used to return a malformed "Authorization: Bearer "
        // header (with token === false stringified to '') instead of false.
        $this->assertFalse($this->module->getAuthHeader());
    }

    // --- searchOntology() ---------------------------------------------------

    public function testSearchOntologySkipsEntriesWithNoCodeAndDefaultsMissingDisplayToCode(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['system' => 'http://example.test', 'display' => 'Has Everything'],
                    ['code' => 'C1', 'system' => 'http://example.test'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', 'term', 20);

        // The entry with no 'code' at all must be skipped, not templated in as "|system".
        $this->assertCount(1, $results);
        $this->assertArrayHasKey('C1|http://example.test', $results);
        // Missing 'display' falls back to the code, per the null-safety fix.
        $this->assertSame('C1', $results['C1|http://example.test']);
    }

    public function testSearchOntologyThreadsConfiguredTimeoutIntoTheHttpCall(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['fhir_timeout'] = '7';
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->searchOntology('http://example.test/vs', 'term', 20);

        $this->assertCount(1, FakeHttpTransport::$calls);
        $this->assertSame(7, FakeHttpTransport::$calls[0]['timeout']);
    }

    // --- true end-to-end request timeout ---
    // REDCap core's http_get()/http_post() only ever set curl's *connect*
    // timeout (confirmed by reading Config/init_functions.php) - a server that
    // accepts the connection and then stalls could still hold a web server
    // process open indefinitely. This module now makes its own curl calls
    // instead of delegating to core's, specifically to also set CURLOPT_TIMEOUT.

    public function testHttpGetSetsBothConnectAndTotalTimeout(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['fhir_timeout'] = '7';
        FakeHttpTransport::$response = 'ok';

        $this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']);

        $this->assertCount(1, FakeHttpTransport::$calls);
        $this->assertSame(7, FakeHttpTransport::$calls[0]['timeout'], 'connect timeout');
        $this->assertSame(7, FakeHttpTransport::$calls[0]['total_timeout'], 'the new end-to-end timeout');
    }

    public function testHttpPostSetsBothConnectAndTotalTimeout(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['fhir_timeout'] = '7';
        FakeHttpTransport::$response = 'ok';

        $this->module->httpPost(
            'https://ts.example.test/fhir/ValueSet/$expand',
            '{}',
            'application/json',
            ['User-Agent: Redcap'],
            'https://ts.example.test/fhir'
        );

        $this->assertCount(1, FakeHttpTransport::$calls);
        $this->assertSame(7, FakeHttpTransport::$calls[0]['timeout'], 'connect timeout');
        $this->assertSame(7, FakeHttpTransport::$calls[0]['total_timeout'], 'the new end-to-end timeout');
    }

    public function testHttpPostSendsContentTypeHeaderAlongsideCustomHeaders(): void
    {
        // Regression: REDCap core's own http_post() sets CURLOPT_HTTPHEADER for
        // the content-type header, then - if custom headers are also present -
        // overwrites it entirely with just those (curl_setopt() replaces, not
        // merges), silently dropping the content-type header. This module's
        // curlPostWithTotalTimeout() builds the header list once instead.
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = 'ok';

        $this->module->httpPost(
            'https://ts.example.test/fhir/ValueSet/$expand',
            '{"resourceType":"Parameters"}',
            'application/json',
            ['User-Agent: Redcap'],
            'https://ts.example.test/fhir'
        );

        $sentHeaders = FakeHttpTransport::$calls[0]['headers'];
        $this->assertContains('Content-Type: application/json', $sentHeaders);
        $this->assertContains('User-Agent: Redcap', $sentHeaders);
    }

    // --- Redirects: refused unless "Follow HTTP redirects from the terminology server" is ticked ---

    /** @return array<string, mixed> settings as the config dialog submits them */
    private function settingsForCheck(array $overrides = []): array
    {
        return array_merge([
            'fhir_api_url' => 'http://ts.example.test/fhir', 'authentication_type' => 'none',
            'cc_token_endpoint' => '', 'cc_client_id' => '', 'cc_client_secret' => '',
            'basic_user_id' => '', 'basic_user_password' => '',
            'return_no_result' => false, 'no_result_label' => '', 'no_result_code' => '',
        ], $overrides);
    }

    public function testByDefaultCurlIsToldNotToFollowRedirects(): void
    {
        // (never saved, as on a fresh install or an upgrade from 1.0.1)
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = 'ok';

        $this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']);
        $this->module->httpPost('https://ts.example.test/fhir/ValueSet/$expand', '{}', 'application/json', ['User-Agent: Redcap']);

        foreach (FakeHttpTransport::$calls as $call) {
            $this->assertFalse($call['follow_location'], $call['method']);
            $this->assertNull($call['max_redirs'], $call['method']);
        }
        $this->assertCount(2, FakeHttpTransport::$calls);
    }

    public function testByDefaultARedirectIsAFailureAndRecordsWhereItPointed(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = '<html>Moved</html>';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'http://user:pw@169.254.169.254/latest/meta-data/';

        $this->assertFalse($this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']));
        $this->assertSame('http://169.254.169.254/latest/meta-data/', $this->module->getLastRefusedRedirect(), 'credentials stripped');

        FakeHttpTransport::$httpCode = 307;
        $this->assertFalse($this->module->httpPost('https://ts.example.test/fhir/token', 'grant_type=client_credentials',
            'application/x-www-form-urlencoded', ['User-Agent: Redcap']), 'a token endpoint redirect too');

        FakeHttpTransport::$httpCode = 200;
        $this->assertSame('<html>Moved</html>', $this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']));
        $this->assertNull($this->module->getLastRefusedRedirect(), 'reset by the next call');
    }

    public function testA304IsNotTreatedAsARefusedRedirect(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 304;

        $this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']);
        $this->assertNull($this->module->getLastRefusedRedirect());
    }

    public function testWhenTickedCurlFollowsUpToTenRedirects(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['fhir_follow_redirects'] = true;
        FakeHttpTransport::$response = 'ok';

        $this->assertSame('ok', $this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']));
        $this->module->httpPost('https://ts.example.test/fhir/ValueSet/$expand', '{}', 'application/json', ['User-Agent: Redcap']);

        foreach (FakeHttpTransport::$calls as $call) {
            $this->assertTrue($call['follow_location'], $call['method']);
            $this->assertSame(10, $call['max_redirs'], $call['method']);
            $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS,
                $call['redir_protocols'], $call['method'] . ': http and https only');
        }
        $this->assertNull(FakeHttpTransport::$calls[0]['post_redir'], 'GET');
        $this->assertSame(CURL_REDIR_POST_301 | CURL_REDIR_POST_302, FakeHttpTransport::$calls[1]['post_redir'],
            'a POST keeps its body across a 301 or 302 (a 303 becomes a GET)');
    }

    public function testAStoredStringFalseDoesNotTurnOnRedirects(): void
    {
        $this->module->systemSettings['fhir_follow_redirects'] = 'false';
        $this->assertFalse($this->module->getFollowRedirects());
    }

    public function testTheSettingsCheckNamesARefusedRedirectAndBothFixes(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 301;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("Failed to get metadata for fhir server at 'http://ts.example.test/fhir'", $errors);
        $this->assertStringContainsString("redirected the request to 'https://ts.example.test/fhir',", $errors,
            'the URL to enter: /metadata, which the check added, taken off');
        $this->assertStringContainsString('Enter the URL it redirects to', $errors);
        $this->assertStringContainsString('Follow HTTP redirects from the terminology server', $errors);
    }

    public function testTheSettingsCheckDoesNotSayTickTheSettingWhenTheFallbackRefused(): void
    {
        // (curl can't complete the request; the file_get_contents fallback, which never follows, gets a 302)
        $module = new class extends FhirOntologyAutocompleteExternalModule {
            #[\Override]
            public function httpGet($fullUrl, $headers, $baseOverride = null, $followRedirectsOverride = null)
            {
                $this->simulateFallbackRefusal($fullUrl);
                return false;
            }

            public function simulateFallbackRefusal(string $fullUrl): void
            {
                $refuse = new \ReflectionMethod(FhirOntologyAutocompleteExternalModule::class, 'refuseRedirect');
                $refuse->invoke($this, $fullUrl, 'https://ts.example.test/fhir/metadata', 'test', true);
            }
        };

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_follow_redirects' => true]));

        $this->assertStringContainsString("redirected the request to 'https://ts.example.test/fhir'", $errors);
        $this->assertStringContainsString("curl extension is unavailable or can't complete the request", $errors);
        $this->assertStringNotContainsString('tick', $errors);
    }

    public function testTheSettingsCheckEscapesTheConfiguredUrlsItShows(): void
    {
        FakeHttpTransport::$response = false;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'fhir_api_url' => 'https://ts.example.test/fhir"><img src=x onerror=alert(1)>',
            'authentication_type' => 'cc', 'cc_token_endpoint' => 'https://auth.example.test/token"><b>',
            'cc_client_id' => 'id', 'cc_client_secret' => 'secret',
        ]));

        $this->assertStringContainsString('Failed to get metadata', $errors);
        $this->assertStringContainsString('Failed to get Authentication Token', $errors);
        $this->assertStringNotContainsString('<img', $errors);
        $this->assertStringNotContainsString('<b>', $errors);
    }

    public function testAnOnlineDesignerLookupThatWasRedirectedSaysAnAdminIsNeeded(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://elsewhere.test/fhir/ValueSet';

        $info = $this->module->getValueSetInfo('http://snomed.info/sct?fhir_vs');
        $this->assertFalse($info);
        $this->assertSame('The terminology server redirected the request, and the module does not follow redirects. An administrator needs to check the FHIR API URL in the module settings.',
            (new \ReflectionMethod($this->module, 'lookupFailureMessage'))->invoke($this->module));

        FakeHttpTransport::reset();
        FakeHttpTransport::$response = false;
        $this->module->getValueSetInfo('http://snomed.info/sct?fhir_vs');
        $this->assertSame('The terminology server is not responding. Please try again shortly.',
            (new \ReflectionMethod($this->module, 'lookupFailureMessage'))->invoke($this->module));
    }

    public function testTheSettingsCheckEscapesTheRedirectTarget(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://evil.test/"><script>alert(1)</script>';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('redirected the request to', $errors);
        $this->assertStringNotContainsString('<script>', $errors);
        $this->assertStringContainsString('&lt;script&gt;', $errors);
    }

    public function testTheSettingsCheckReportsARefusedTokenEndpointRedirect(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 307;
        FakeHttpTransport::$redirectUrl = 'https://other.test/token';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'authentication_type' => 'cc', 'cc_token_endpoint' => 'https://auth.example.test/token',
            'cc_client_id' => 'id', 'cc_client_secret' => 'secret',
        ]));

        $this->assertStringContainsString(
            "Failed to get Authentication Token for fhir server at 'https://auth.example.test/token' - the server redirected the request to 'https://other.test/token'",
            $errors);
    }

    public function testTheSettingsCheckUsesTheSubmittedSettingNotTheStoredOne(): void
    {
        // (stored: not ticked; the admin ticks it in this save)
        FakeHttpTransport::$response = '{"resourceType":"CapabilityStatement"}';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['fhir_follow_redirects' => true]));

        $this->assertStringNotContainsString('redirect', $errors);
        $this->assertTrue(FakeHttpTransport::$calls[0]['follow_location']);

        // ...and the other way round: stored ticked, unticked in this save
        FakeHttpTransport::reset();
        $this->module->systemSettings['fhir_follow_redirects'] = true;
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata';
        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['fhir_follow_redirects' => false]));
        $this->assertFalse(FakeHttpTransport::$calls[0]['follow_location']);
        $this->assertStringContainsString('redirected the request to', $errors);
    }

    public function testSearchOntologyReturnsConfiguredNoResultFallbackOnGenuineEmptyResult(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['return_no_result'] = true;
        $this->module->systemSettings['no_result_label'] = 'No Results Found';
        $this->module->systemSettings['no_result_code'] = '_NRF_';
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $results = $this->module->searchOntology('http://example.test/vs', 'term', 20);

        $this->assertSame(['_NRF_' => 'No Results Found'], $results);
    }

    public function testSearchOntologyDoesNotFabricateNoResultFallbackWhenTheHttpCallFailed(): void
    {
        // Distinguishes a real "the server was unreachable" failure from a
        // genuine empty result - fabricating a storable "No Results Found"
        // entry on transport failure would corrupt data on save.
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['return_no_result'] = true;
        $this->module->systemSettings['no_result_label'] = 'No Results Found';
        $this->module->systemSettings['no_result_code'] = '_NRF_';
        FakeHttpTransport::$response = false;

        $results = $this->module->searchOntology('http://example.test/vs', 'term', 20);

        $this->assertSame([], $results);
    }

    public function testSearchOntologyFiltersHideChoiceCodes(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'some_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['some_field'] = ['misc' => "@HIDECHOICE='C1'"];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Hidden'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Shown'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', 'term', 20);

        $this->assertArrayNotHasKey('C1|sys', $results);
        $this->assertArrayHasKey('C2|sys', $results);
    }

    // --- searchOntology() @FHIR-ONTOLOGY-OPTIONS ---------------------------------
    // Existing searchOntology() tests above (e.g.
    // testSearchOntologySkipsEntriesWithNoCodeAndDefaultsMissingDisplayToCode)
    // run with no @FHIR-ONTOLOGY-OPTIONS tag and already assert the exact
    // "code|system" stored format - they double as the regression guard that
    // the code-template default is byte-identical to the old hardcoded
    // $code . "|" . $system.

    public function testSearchOntologyReturnAllOmitsFilterAndRanksMatchesFirst(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'chips_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['chips_field'] = ['misc' => "@FHIR-ONTOLOGY-OPTIONS='return-all'"];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Never'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Rarely'],
                    ['code' => 'C3', 'system' => 'sys', 'display' => 'Weekly'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', 'week', 20);

        $this->assertStringNotContainsString('filter=', FakeHttpTransport::$calls[0]['url']);
        // 'week' only matches "Weekly" - it must sort first despite not being
        // the first entry the server returned, with the rest keeping their
        // original relative order after it.
        $this->assertSame(['C3|sys', 'C1|sys', 'C2|sys'], array_keys($results));
    }

    public function testSearchOntologyReturnAllWithEmptySearchTermKeepsServerOrder(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'chips_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['chips_field'] = ['misc' => "@FHIR-ONTOLOGY-OPTIONS='return-all'"];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Never'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Rarely'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', '', 20);

        $this->assertSame(['C1|sys', 'C2|sys'], array_keys($results));
    }

    public function testSearchOntologyCodeTemplateOverridesStoredFormat(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'bare_code_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['bare_code_field'] = ['misc' => '@FHIR-ONTOLOGY-OPTIONS=\'code-template=${CODE}\''];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Never'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', 'never', 20);

        // Bare code, no system suffix - and the displayed label is unaffected.
        $this->assertSame(['C1' => 'Never'], $results);
    }

    public function testSearchOntologyPriorityCodesRequestsExtraHeadroomAndSortsPriorityFirst(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'priority_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['priority_field'] = ['misc' => "@FHIR-ONTOLOGY-OPTIONS='priority-codes=C3,C1'"];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'One'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Two'],
                    ['code' => 'C3', 'system' => 'sys', 'display' => 'Three'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', 'term', 20);

        $this->assertStringContainsString('count=22', FakeHttpTransport::$calls[0]['url'], '20 + 2 priority codes');
        // Listed order is C3 then C1 - priority entries sort in that order, non-priority C2 last.
        $this->assertSame(['C3|sys', 'C1|sys', 'C2|sys'], array_keys($results));
    }

    public function testSearchOntologyReturnAllAndPriorityCodesCombinedPriorityWins(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'combo_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['combo_field'] = ['misc' => "@FHIR-ONTOLOGY-OPTIONS='return-all;priority-codes=C2'"];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Weekly'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Monthly'],
                ],
            ],
        ]);

        // Search term matches C1's display ("Weekly") but C2 is the priority code.
        $results = $this->module->searchOntology('http://example.test/vs', 'week', 20);

        // Priority (C2) must still sort first, even though it doesn't match the term.
        $this->assertSame(['C2|sys', 'C1|sys'], array_keys($results));
    }

    public function testSearchOntologyHideChoiceExcludesEvenWhenReturnAllSet(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'hide_and_options_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['hide_and_options_field'] = [
            'misc' => "@HIDECHOICE='C1' @FHIR-ONTOLOGY-OPTIONS='return-all'",
        ];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Hidden'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Shown'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', 'nomatch', 20);

        $this->assertArrayNotHasKey('C1|sys', $results);
        $this->assertArrayHasKey('C2|sys', $results);
    }

    public function testSearchOntologyFetchesFieldAnnotationOnlyOnceEvenOnSlowPath(): void
    {
        // Regression: searchOntology() needs the field's annotation for both
        // getSearchOptions() and getHideChoice() - it must fetch it once itself
        // and pass it to both, not let each independently call
        // getFieldAnnotation() again. On the fast (in-memory $Proj) path that's
        // just a duplicated array lookup, but on this slow path (project_id
        // mismatch) getFieldAnnotation() falls back to a full
        // REDCap::getDataDictionary() reload - calling it twice per search
        // would double that cost on every autocomplete keystroke.
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'my_field';
        $_GET['pid'] = '99';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17'; // a different project than requested
        \REDCap::$dataDictionary = [
            'my_field' => ['field_annotation' => "@HIDECHOICE='C1' @FHIR-ONTOLOGY-OPTIONS='return-all'"],
        ];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'Hidden'],
                    ['code' => 'C2', 'system' => 'sys', 'display' => 'Shown'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', 'nomatch', 20);

        $this->assertArrayNotHasKey('C1|sys', $results, 'sanity check: @HIDECHOICE and @FHIR-ONTOLOGY-OPTIONS were both actually read');
        $this->assertArrayHasKey('C2|sys', $results);
        $this->assertSame(1, \REDCap::$getDataDictionaryCallCount);
    }

    public function testSearchOntologyHideChoiceExcludesEvenWhenAlsoListedAsPriority(): void
    {
        // A code that is both hidden and priority-listed is excluded entirely -
        // the hide-choice check runs before an entry is even a ranking
        // candidate, so priority-codes never gets a chance to act on it.
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'hide_and_priority_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['hide_and_priority_field'] = [
            'misc' => "@HIDECHOICE='X' @FHIR-ONTOLOGY-OPTIONS='priority-codes=X,Y'",
        ];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'X', 'system' => 'sys', 'display' => 'Hidden and priority'],
                    ['code' => 'Y', 'system' => 'sys', 'display' => 'Priority only'],
                    ['code' => 'Z', 'system' => 'sys', 'display' => 'Neither'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', 'term', 20);

        $this->assertArrayNotHasKey('X|sys', $results, 'hidden even though also listed as priority');
        // Y is still prioritized normally, ahead of non-priority Z.
        $this->assertSame(['Y|sys', 'Z|sys'], array_keys($results));
    }

    public function testSearchOntologyMalformedOntologyOptionsIgnoredWithoutError(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $_GET['field'] = 'malformed_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['malformed_field'] = [
            'misc' => "@FHIR-ONTOLOGY-OPTIONS='not-a-real-option;;also-bogus=1'",
        ];
        FakeHttpTransport::$response = json_encode([
            'expansion' => [
                'contains' => [
                    ['code' => 'C1', 'system' => 'sys', 'display' => 'One'],
                ],
            ],
        ]);

        $results = $this->module->searchOntology('http://example.test/vs', 'term', 20);

        // No crash, and default (filter sent, ${CODE}|${SYSTEM} format) behavior.
        $this->assertStringContainsString('filter=term', FakeHttpTransport::$calls[0]['url']);
        $this->assertSame(['C1|sys' => 'One'], $results);
    }

    // --- getSearchOptions() / @FHIR-ONTOLOGY-OPTIONS parsing ---------------------

    public function testGetSearchOptionsDefaultsWhenNoTag(): void
    {
        $_GET['field'] = 'plain_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->metadata['plain_field'] = ['misc' => null];

        $options = $this->module->getSearchOptions();

        $this->assertSame(['return-all' => false, 'code-template' => null, 'priority-codes' => []], $options);
    }

    public function testGetSearchOptionsParsesAllThreeOptions(): void
    {
        $_GET['field'] = 'my_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->metadata['my_field'] = [
            'misc' => '@FHIR-ONTOLOGY-OPTIONS=\'return-all;code-template=${CODE};priority-codes=A, B\'',
        ];

        $options = $this->module->getSearchOptions();

        $this->assertTrue($options['return-all']);
        $this->assertSame('${CODE}', $options['code-template']);
        $this->assertSame(['A', 'B'], $options['priority-codes']);
    }

    public function testGetSearchOptionsIgnoresUnrecognizedTokensAndKeys(): void
    {
        $_GET['field'] = 'my_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->metadata['my_field'] = [
            'misc' => "@FHIR-ONTOLOGY-OPTIONS='bogus-flag;unknown-key=value;return-all'",
        ];

        $options = $this->module->getSearchOptions();

        $this->assertTrue($options['return-all']);
        $this->assertNull($options['code-template']);
        $this->assertSame([], $options['priority-codes']);
    }

    public function testGetSearchOptionsMergesMultipleTagOccurrences(): void
    {
        // Mirrors @HIDECHOICE's own tolerance for appearing more than once in
        // an annotation (see its while-loop over PREG_OFFSET_CAPTURE matches).
        $_GET['field'] = 'my_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->metadata['my_field'] = [
            'misc' => "@FHIR-ONTOLOGY-OPTIONS='return-all' @FHIR-ONTOLOGY-OPTIONS='priority-codes=A'",
        ];

        $options = $this->module->getSearchOptions();

        $this->assertTrue($options['return-all']);
        $this->assertSame(['A'], $options['priority-codes']);
    }

    // --- getHideChoice() ---
    // Regression coverage: $Proj must be pulled in via `global $Proj` or the
    // in-memory fast path never runs and every keystroke falls through to a
    // full getDataDictionary() call.

    public function testGetHideChoiceUsesInMemoryProjectMetadataFastPath(): void
    {
        $_GET['field'] = 'my_field';
        $_GET['pid'] = '17';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['my_field'] = ['misc' => "@HIDECHOICE='A,B'"];

        $hidden = $this->module->getHideChoice();

        $this->assertSame(['A', 'B'], $hidden);
        $this->assertSame(0, \REDCap::$getDataDictionaryCallCount, 'the in-memory fast path must not fall through to getDataDictionary()');
    }

    public function testGetFieldAnnotationFastPathReadsMiscKeyNotFieldAnnotationKey(): void
    {
        // Regression: $Proj->metadata[$field] stores the annotation under the
        // raw DB column name 'misc', unlike getDataDictionary()'s array (which
        // normalises it to 'field_annotation'). An earlier version of the fast
        // path read 'field_annotation' here too, so it silently returned null
        // for every real request instead of falling through to the (correct)
        // getDataDictionary() branch - confirmed live against project 16's
        // 'loinc' field, where @FHIR-ONTOLOGY-OPTIONS was saved but never applied.
        $_GET['field'] = 'my_field';
        $_GET['pid'] = '17';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['my_field'] = ['misc' => "@FHIR-ONTOLOGY-OPTIONS='return-all'"];

        $options = $this->module->getSearchOptions();

        $this->assertTrue($options['return-all']);
        $this->assertSame(0, \REDCap::$getDataDictionaryCallCount, 'the in-memory fast path must not fall through to getDataDictionary()');
    }

    public function testGetHideChoiceFallsBackToDataDictionaryWhenProjMismatchesRequestedPid(): void
    {
        $_GET['field'] = 'my_field';
        $_GET['pid'] = '99';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17'; // a different project than requested
        $GLOBALS['Proj']->metadata['my_field'] = ['misc' => "@HIDECHOICE='WRONG'"];
        \REDCap::$dataDictionary = ['my_field' => ['field_annotation' => "@HIDECHOICE='A'"]];

        $hidden = $this->module->getHideChoice();

        $this->assertSame(['A'], $hidden);
        $this->assertSame(1, \REDCap::$getDataDictionaryCallCount);
    }

    public function testGetHideChoiceUnannotatedFieldTakesFastPathNotFullDictionaryReload(): void
    {
        // Regression: an earlier fix checked isset(field_annotation) rather than
        // isset($Proj->metadata[$field]) for the fast-path condition, which is
        // NULL for the common case of a field with no annotation at all - every
        // un-annotated field fell through to a full dictionary load on every
        // keystroke.
        $_GET['field'] = 'plain_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->metadata['plain_field'] = ['misc' => null];

        $hidden = $this->module->getHideChoice();

        $this->assertSame([], $hidden);
        $this->assertSame(0, \REDCap::$getDataDictionaryCallCount);
    }

    public function testGetHideChoiceReturnsEmptyWhenNoFieldRequested(): void
    {
        $this->assertSame([], $this->module->getHideChoice());
    }

    public function testGetHideChoiceFastPathReadsMiscKeyNotFieldAnnotationKey(): void
    {
        // Regression: $Proj->metadata[$field] stores the annotation under the
        // raw DB column name 'misc', unlike getDataDictionary()'s array (which
        // normalises it to 'field_annotation'). An earlier version of the fast
        // path read 'field_annotation' here too, so it silently returned no
        // annotation - and therefore no hidden codes - for every real request,
        // despite the annotation genuinely being present in $Proj->metadata.
        $_GET['field'] = 'my_field';
        $_GET['pid'] = '17';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->project_id = '17';
        $GLOBALS['Proj']->metadata['my_field'] = ['misc' => "@HIDECHOICE='A'"];

        $hidden = $this->module->getHideChoice();

        $this->assertSame(['A'], $hidden);
        $this->assertSame(0, \REDCap::$getDataDictionaryCallCount, 'the in-memory fast path must not fall through to getDataDictionary()');
    }

    // --- @FHIR-ONTOLOGY-HIDECHOICE ---
    // A second, non-colliding tag name for the same purpose as @HIDECHOICE -
    // see the "@HIDECHOICE never actually worked..." README section for why.

    public function testGetHideChoiceRecognizesFhirOntologyHideChoiceTag(): void
    {
        $_GET['field'] = 'my_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->metadata['my_field'] = ['misc' => "@FHIR-ONTOLOGY-HIDECHOICE='X,Y'"];

        $hidden = $this->module->getHideChoice();

        $this->assertSame(['X', 'Y'], $hidden);
    }

    public function testGetHideChoiceMergesBothTagNamesWhenBothPresent(): void
    {
        $_GET['field'] = 'my_field';
        $GLOBALS['Proj'] = new \Project();
        $GLOBALS['Proj']->metadata['my_field'] = [
            'misc' => "@HIDECHOICE='A' @FHIR-ONTOLOGY-HIDECHOICE='B'",
        ];

        $hidden = $this->module->getHideChoice();

        $this->assertSame(['A', 'B'], $hidden);
    }

    // --- validateSettings() ---

    public function testValidateSettingsReturnsNoErrorsAtProjectScopeWhereThisModuleHasNoSettings(): void
    {
        // Regression: this module declares no project-level settings at all, so
        // a project-scope Configure dialog save previously called this with an
        // undefined fhir_api_url and unconditionally probed it anyway, always
        // failing with "Failed to get metadata for fhir server at ''" - even
        // though there is nothing to validate at that scope. Confirmed present
        // on `main` too (not introduced by PR #5) before this fix.
        $errors = $this->module->validateSettings([]);

        $this->assertSame('', $errors);
        $this->assertCount(0, FakeHttpTransport::$calls, 'must not probe any URL when there is nothing to validate');
    }

    public function testValidateSettingsChecksFhirServerMetadataAtSystemScope(): void
    {
        FakeHttpTransport::$response = '{"resourceType":"CapabilityStatement"}';

        $errors = $this->module->validateSettings([
            'return_no_result' => false,
            'no_result_label' => '',
            'no_result_code' => '',
            'fhir_api_url' => 'https://ts.example.test/fhir',
            'authentication_type' => 'none',
        ]);

        $this->assertSame('', $errors);
        $this->assertCount(1, FakeHttpTransport::$calls);
        $this->assertSame('https://ts.example.test/fhir/metadata', FakeHttpTransport::$calls[0]['url']);
    }

    public function testValidateSettingsReportsUnreachableFhirServer(): void
    {
        FakeHttpTransport::$response = false;

        $errors = $this->module->validateSettings([
            'return_no_result' => false,
            'no_result_label' => '',
            'no_result_code' => '',
            'fhir_api_url' => 'https://ts.example.test/fhir',
            'authentication_type' => 'none',
        ]);

        $this->assertStringContainsString('Failed to get metadata', $errors);
    }

    public function testValidateSettingsRequiresNoResultLabelAndCodeWhenReturnNoResultIsChecked(): void
    {
        FakeHttpTransport::$response = '{}';

        $errors = $this->module->validateSettings([
            'return_no_result' => true,
            'no_result_label' => '',
            'no_result_code' => '',
            'fhir_api_url' => 'https://ts.example.test/fhir',
            'authentication_type' => 'none',
        ]);

        $this->assertStringContainsString('No Result Label is required', $errors);
        $this->assertStringContainsString('No Result Code is required', $errors);
    }

    // --- httpGet()/httpPost() SSRF containment wiring ---
    // FhirRequestPolicyTest covers isWithinBase()'s pure logic exhaustively;
    // these confirm it is actually wired into the module's own HTTP helpers.

    public function testHttpGetRefusesUrlOutsideConfiguredFhirServer(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = 'should never be reached';

        $result = $this->module->httpGet('https://evil.example.test/steal', ['User-Agent: Redcap']);

        $this->assertFalse($result);
        $this->assertCount(0, FakeHttpTransport::$calls, 'a disallowed URL must never reach the transport');
    }

    public function testHttpPostRefusesUrlOutsideConfiguredFhirServerWhenNoBaseOverrideGiven(): void
    {
        // Without an explicit $baseOverride, httpPost() has a second way through -
        // an exact match against the configured cc_token_endpoint (so
        // getClientCredentialsToken() can call it without one) - so this must be
        // checked separately from testHttpGetRefusesUrlOutsideConfiguredFhirServer:
        // a regression here could reopen the containment gap for every caller that
        // omits $baseOverride, not just the token endpoint's own call site.
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://auth.example.test/token';
        FakeHttpTransport::$response = 'should never be reached';

        $result = $this->module->httpPost('https://evil.example.test/steal', [], 'application/x-www-form-urlencoded', ['User-Agent: Redcap']);

        $this->assertFalse($result);
        $this->assertCount(0, FakeHttpTransport::$calls, 'a disallowed URL must never reach the transport');
    }

    // --- getOnlineDesignerSection() ---
    // Regression coverage for the module.ajax() migration: the Online Designer's
    // ajax calls used to hand-roll $.ajax() + a manually embedded CSRF token
    // against a standalone FindValueSetService.php page - both replaced by
    // REDCap's own JavaScript Module Object, which handles CSRF/verification
    // internally. PHPUnit can't render or execute this JS, but it can lock in
    // that the JSMO is actually initialized and referenced correctly.

    public function testOnlineDesignerSectionInitializesTheJavascriptModuleObject(): void
    {
        $html = $this->module->getOnlineDesignerSection();

        $this->assertStringContainsString('<!-- FAKE_JSMO_INIT -->', $html);
        // Not an assertion this method can make about the .ajax() call sites
        // themselves anymore (those moved to js/online-designer.js, a real
        // file PHPUnit can't execute) - just that the wrapper carries the
        // module object path for that file to pick up at init time.
        $this->assertStringContainsString('data-module-object="FAKE.Js.ModuleObject"', $html);
        // The old page-based approach, and the old inline-script approach it
        // was replaced with, are both fully gone, not just unused.
        $this->assertStringNotContainsString('FindValueSetService', $html);
        $this->assertStringNotContainsString('redcap_csrf_token', $html);
        $this->assertStringNotContainsString('$.ajax', $html);
        $this->assertStringNotContainsString('function show_selected_valueset', $html);
        $this->assertStringNotContainsString('.ajax(', $html);
    }

    public function testOnlineDesignerSectionLoadsExtractedJsFileNotInlineScript(): void
    {
        $html = $this->module->getOnlineDesignerSection();

        $this->assertStringContainsString('<script src="FAKE_MODULE_URL/js/online-designer.js"></script>', $html);
        $this->assertStringNotContainsString('<script type="text/javascript">', $html);
    }

    public function testOnlineDesignerSectionEscapesTheModuleObjectNameInTheDataAttribute(): void
    {
        // getJavascriptModuleObjectName() is a REDCap-core-computed value, not
        // attacker input - but the data-module-object attribute must still be
        // safe against a value containing HTML metacharacters, since the
        // escapeHtml() call is what actually guarantees that, not the value's
        // real-world shape.
        $this->module->jsModuleObjectName = 'FAKE"><script>alert(1)</script>';

        $html = $this->module->getOnlineDesignerSection();

        $this->assertStringContainsString(
            'data-module-object="FAKE&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"',
            $html
        );
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    public function testTooltipScriptsLoadExtractedJsFileNotInlineScript(): void
    {
        $this->module->systemSettings['add_value_tooltip'] = true;

        ob_start();
        $this->module->redcap_data_entry_form(1, 1, 'instrument', 1, null, 1);
        $dataEntryHtml = ob_get_clean();

        ob_start();
        $this->module->redcap_survey_page(1, 1, 'instrument', 1, null, 'hash', 1, 1);
        $surveyHtml = ob_get_clean();

        foreach ([$dataEntryHtml, $surveyHtml] as $html) {
            $this->assertStringContainsString('<script src="FAKE_MODULE_URL/js/value-tooltip.js"></script>', $html);
            $this->assertStringNotContainsString('autosug-ont-field', $html);
        }
    }

    public function testTooltipScriptsAreOmittedWhenSettingDisabled(): void
    {
        $this->module->systemSettings['add_value_tooltip'] = false;

        ob_start();
        $this->module->redcap_data_entry_form(1, 1, 'instrument', 1, null, 1);
        $dataEntryHtml = ob_get_clean();

        ob_start();
        $this->module->redcap_survey_page(1, 1, 'instrument', 1, null, 'hash', 1, 1);
        $surveyHtml = ob_get_clean();

        $this->assertSame('', $dataEntryHtml);
        $this->assertSame('', $surveyHtml);
    }

    // --- findValueSet() result cap ---
    // Confirmed live against the real configured Ontoserver: an 'isa' search
    // for a common term (e.g. "neopl", a full-text search across all of
    // SNOMED CT) returned 8,300+ matches despite requesting _count=20 - the
    // server does not always honor that for this query shape. Handing an
    // uncapped list that large to the Online Designer's jQuery UI autocomplete
    // widget locked up the browser tab for tens of seconds trying to render
    // it (confirmed via a live CPU profile: main-thread time dominated by
    // jQuery/Sizzle selector-engine internals processing the giant list).
    // This cap must hold regardless of what the server actually returns, for
    // every search type - not rely on _count being honored.

    public function testFindValueSetCapsIsaResultsEvenWhenServerIgnoresCount(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['snomed_support'] = true;
        $contains = [];
        for ($i = 0; $i < 50; $i++) {
            $contains[] = ['code' => "C$i", 'system' => 'sys', 'display' => "Match $i"];
        }
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => $contains]]);

        $result = $this->module->findValueSet('isa', 'term');

        $this->assertCount(20, $result);
    }

    public function testFindValueSetCapAppliesToNameSearchToo(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $entries = [];
        for ($i = 0; $i < 50; $i++) {
            $entries[] = ['resource' => ['name' => "Name $i", 'url' => "http://example.test/vs$i"]];
        }
        FakeHttpTransport::$response = json_encode(['entry' => $entries]);

        $result = $this->module->findValueSet('name', 'term');

        $this->assertCount(20, $result);
    }

    // --- findValueSet() $expand count parameter ---
    // Regression coverage: ValueSet/$expand is a FHIR *operation*, whose count
    // parameter is 'count' - not '_count', the REST search-result modifier
    // used by plain resource searches (the 'name'/'codesystem' branches,
    // which correctly use '_count' against /ValueSet and /CodeSystem
    // respectively). Confirmed live against the real configured Ontoserver:
    // '_count=20' against $expand is silently ignored (the server returns
    // its full, unbounded result instead), while 'count=20' is honored
    // exactly. This was the actual root cause of the "isa" lockup bug -
    // array_slice() above only trims the response after an unbounded
    // expansion has already been computed and transmitted; sending the
    // right parameter avoids that expansion (and its cost to the FHIR
    // server) in the first place.

    public function testFindValueSetRefsetSendsCountNotUnderscoreCount(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['snomed_support'] = true;
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->findValueSet('refset', 'term');

        // parse_str(), not assertStringContainsString('count=20', ...) - '_count=20'
        // itself contains the substring 'count=20', so a substring check alone
        // passes whether the bug is present or fixed; only actually parsing the
        // query string can tell 'count' and '_count' apart as distinct parameters.
        parse_str(parse_url(FakeHttpTransport::$calls[0]['url'], PHP_URL_QUERY), $sentParams);
        $this->assertArrayHasKey('count', $sentParams);
        $this->assertSame('20', $sentParams['count']);
        $this->assertArrayNotHasKey('_count', $sentParams);
    }

    public function testFindValueSetIsaSendsCountNotUnderscoreCount(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['snomed_support'] = true;
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->findValueSet('isa', 'term');

        parse_str(parse_url(FakeHttpTransport::$calls[0]['url'], PHP_URL_QUERY), $sentParams);
        $this->assertArrayHasKey('count', $sentParams);
        $this->assertSame('20', $sentParams['count']);
        $this->assertArrayNotHasKey('_count', $sentParams);
    }

    public function testFindValueSetLoincAnswerOntoserverSendsCountNotUnderscoreCount(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['loinc_support'] = 'ontoserver';
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->findValueSet('loinc_answer', 'term');

        $sentParams = json_decode(FakeHttpTransport::$calls[0]['params'], true);
        $names = array_column($sentParams['parameter'], 'name');
        $this->assertContains('count', $names);
        $this->assertNotContains('_count', $names);
    }

    public function testFindValueSetLoincAnswerFilterSendsCountNotUnderscoreCount(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['loinc_support'] = 'filter';
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => []]]);

        $this->module->findValueSet('loinc_answer', 'term');

        parse_str(parse_url(FakeHttpTransport::$calls[0]['url'], PHP_URL_QUERY), $sentParams);
        $this->assertArrayHasKey('count', $sentParams);
        $this->assertSame('100', $sentParams['count']);
        $this->assertArrayNotHasKey('_count', $sentParams);
    }

    // --- redcap_module_ajax() ---
    // Backs getOnlineDesignerSection()'s two ajax calls - see config.json's
    // auth-ajax-actions. Replaces the old FindValueSetService.php page's logic
    // one-for-one (same delegation to findValueSet()/getValueSetInfo(), same
    // validation), just reached via a different transport.

    public function testRedcapModuleAjaxFindValuesetDelegatesToFindValueSet(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['snomed_support'] = true;
        FakeHttpTransport::$response = json_encode(['expansion' => ['contains' => [
            ['code' => 'C1', 'system' => 'sys', 'display' => 'Match'],
        ]]]);

        $result = $this->module->redcap_module_ajax('find-valueset', ['type' => 'isa', 'query' => 'term'], null);

        $this->assertSame([['label' => 'Match', 'value' => 'http://snomed.info/sct?fhir_vs=isa/C1']], $result);
    }

    public function testRedcapModuleAjaxFindValuesetRejectsMissingParams(): void
    {
        $result = $this->module->redcap_module_ajax('find-valueset', ['type' => 'isa'], null);

        $this->assertArrayHasKey('error', $result);
    }

    public function testRedcapModuleAjaxFindValuesetRejectsUnknownType(): void
    {
        $result = $this->module->redcap_module_ajax('find-valueset', ['type' => 'bogus', 'query' => 'x'], null);

        $this->assertArrayHasKey('error', $result);
    }

    public function testRedcapModuleAjaxGetValuesetInfoDelegatesToGetValueSetInfo(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = '{"resourceType":"ValueSet","status":"active"}';

        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);

        $this->assertSame(['resourceType' => 'ValueSet', 'status' => 'active'], $result);
    }

    public function testRedcapModuleAjaxGetValuesetInfoReportsTransportFailure(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = false;

        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);

        $this->assertArrayHasKey('error', $result);
        $this->assertCount(1, FakeHttpTransport::$calls, 'must exercise the fake transport, not be rejected before reaching it');
    }

    public function testRedcapModuleAjaxGetValuesetInfoReportsUnparseableResponse(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = 'not json';

        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);

        $this->assertArrayHasKey('error', $result);
        $this->assertCount(1, FakeHttpTransport::$calls, 'must exercise the fake transport, not be rejected before reaching it');
    }

    public function testRedcapModuleAjaxGetValuesetInfoRejectsMissingValueSet(): void
    {
        $result = $this->module->redcap_module_ajax('get-valueset-info', [], null);

        $this->assertArrayHasKey('error', $result);
    }

    public function testRedcapModuleAjaxRejectsUnknownAction(): void
    {
        $result = $this->module->redcap_module_ajax('not-a-real-action', [], null);

        $this->assertArrayHasKey('error', $result);
    }

    public function testHttpGetAllowsUrlWithinConfiguredFhirServer(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = 'ok';

        $result = $this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']);

        $this->assertSame('ok', $result);
        $this->assertCount(1, FakeHttpTransport::$calls);
    }

    public function testTheSettingsCheckSuggestsTheTargetWithoutItsQueryString(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata?_format=json';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("redirected the request to 'https://ts.example.test/fhir',", $errors);
    }

    public function testARelativeLocationIsReportedAsAFullUrl(): void
    {
        $module = new class extends FhirOntologyAutocompleteExternalModule {
            #[\Override]
            public function httpGet($fullUrl, $headers, $baseOverride = null, $followRedirectsOverride = null)
            {
                $refuse = new \ReflectionMethod(FhirOntologyAutocompleteExternalModule::class, 'refuseRedirect');
                $refuse->invoke($this, $fullUrl, '/r4/metadata', 'test', true);
                return false;
            }
        };

        $errors = (string) $module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("redirected the request to 'http://ts.example.test/r4'", $errors);
    }

    public function testARedirectChainCurlCannotFinishIsReportedWhenFollowing(): void
    {
        // (following, but curl ends on a redirect: too many, a non-http(s) Location, or an unreachable target)
        FakeHttpTransport::$response = false;
        FakeHttpTransport::$httpCode = 302;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['fhir_follow_redirects' => true]));

        $this->assertStringContainsString('redirects could not be followed to the end', $errors);
        $this->assertStringNotContainsString('tick', $errors);
    }

    // --- TLS certificate checks, refusals, timeouts, tokens -----------------

    /** A module whose fallback requests are recorded, not made. */
    private function moduleWithFakeFallback(): FhirOntologyAutocompleteExternalModule
    {
        return new class extends FhirOntologyAutocompleteExternalModule {
            /** @var list<array{url: string, context: array<string, array<string, mixed>>}> */
            public array $streamRequests = [];

            /** @var array{0: string|false, 1: list<string>, 2: list<string>} */
            public array $streamResponse = [false, [], []];

            #[\Override]
            protected function streamRequest(string $fullUrl, array $context): array
            {
                $this->streamRequests[] = ['url' => $fullUrl, 'context' => $context];
                return $this->streamResponse;
            }

            /** @return array{0: string|false, 1: list<string>, 2: list<string>} */
            public function realStreamRequest(string $fullUrl): array
            {
                return parent::streamRequest($fullUrl, ['http' => ['timeout' => 1]]);
            }
        };
    }

    public function testByDefaultCurlChecksTheCertificateAndHostName(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = 'ok';

        $this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']);
        $this->module->httpPost('https://ts.example.test/fhir/ValueSet/$expand', '{}', 'application/json', ['User-Agent: Redcap']);

        foreach (FakeHttpTransport::$calls as $call) {
            $this->assertTrue($call['verify_peer'], $call['method']);
            $this->assertSame(2, $call['verify_host'], $call['method']);
        }
        $this->assertCount(2, FakeHttpTransport::$calls);
    }

    public function testWhenSkipIsTickedCurlDoesNotCheckTheCertificate(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['fhir_skip_tls_verify'] = true;
        FakeHttpTransport::$response = 'ok';

        $this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']);

        $this->assertFalse(FakeHttpTransport::$calls[0]['verify_peer']);
        $this->assertSame(0, FakeHttpTransport::$calls[0]['verify_host']);
    }

    public function testAStoredStringFalseDoesNotSkipTheCertificateCheck(): void
    {
        $this->module->systemSettings['fhir_skip_tls_verify'] = 'false';
        $this->assertFalse($this->module->getSkipTlsVerify());
    }

    public function testTheFallbackChecksTheCertificateUnlessSkipped(): void
    {
        $module = $this->moduleWithFakeFallback();
        $module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponse = ['ok', ['HTTP/1.1 200 OK'], []];

        $this->assertSame('ok', $module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']));
        $this->assertSame(['verify_peer' => true, 'verify_peer_name' => true], $module->streamRequests[0]['context']['ssl']);
        $this->assertSame(0, $module->streamRequests[0]['context']['http']['follow_location']);

        $module->systemSettings['fhir_skip_tls_verify'] = true;
        $module->httpPost('https://ts.example.test/fhir/ValueSet/$expand', '{}', 'application/json', ['User-Agent: Redcap']);
        $this->assertSame(['verify_peer' => false, 'verify_peer_name' => false], $module->streamRequests[1]['context']['ssl']);
    }

    public function testACertificateFailureIsNotRetriedOnTheFallbackAndTheSettingsCheckExplainsIt(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_api_url' => 'https://ts.example.test/fhir']));

        $this->assertSame([], $module->streamRequests, 'not sent again on the fallback');
        $this->assertStringContainsString("Failed to get metadata for fhir server at 'https://ts.example.test/fhir' - the server's TLS"
            . ' certificate could not be verified', $errors);
        $this->assertStringContainsString("PHP's CA bundle", $errors);
        $this->assertStringContainsString('Skip TLS certificate checks for the terminology server and token endpoint', $errors);
    }

    public function testTheSettingsCheckUsesTheSubmittedSkipSetting(): void
    {
        FakeHttpTransport::$response = '{}';

        $this->module->validateSettings($this->settingsForCheck(['fhir_skip_tls_verify' => true]));
        $this->assertFalse(FakeHttpTransport::$calls[0]['verify_peer'], 'the value being saved');
        $this->assertFalse($this->module->getSkipTlsVerify(), 'and only for the check');
    }

    public function testAFallbackCertificateFailureIsRecognised(): void
    {
        $module = $this->moduleWithFakeFallback();
        $module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$httpCode = 0;
        // (the warnings PHP 8.3 gives for a self-signed certificate: the last one doesn't name it)
        $module->streamResponse = [false, [], [
            "file_get_contents(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000086:SSL routines::certificate verify failed",
            'file_get_contents(): Failed to enable crypto',
            'file_get_contents(https://ts.example.test/fhir/ValueSet/$expand): Failed to open stream: operation failed',
        ]];

        $result = $module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);

        $this->assertSame("The terminology server's TLS certificate could not be verified. An administrator needs to check the module settings.",
            $result['error']);
    }

    public function testARefusalIsAFailureNamedByTheSettingsCheck(): void
    {
        FakeHttpTransport::$response = '{"resourceType":"OperationOutcome"}';
        FakeHttpTransport::$httpCode = 401;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("Failed to get metadata for fhir server at 'http://ts.example.test/fhir' - the server answered"
            . ' HTTP 401 (check the authentication settings)', $errors);
    }

    public function testEveryStatusFrom400IsAFailure(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = '{"resourceType":"OperationOutcome"}';
        foreach ([400, 401, 403, 404, 407, 410, 422, 500, 503] as $status) {
            FakeHttpTransport::$httpCode = $status;
            $this->assertFalse($this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']), (string) $status);
        }
        FakeHttpTransport::$httpCode = 399;
        $this->assertFalse($this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']), 'a redirect');
        FakeHttpTransport::$httpCode = 299;
        $this->assertSame('{"resourceType":"OperationOutcome"}', $this->module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']));
    }

    public function testAnOnlineDesignerLookupThatWasRefusedSaysSo(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = '{"resourceType":"OperationOutcome"}';
        FakeHttpTransport::$httpCode = 403;

        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);

        $this->assertSame('The terminology server refused the request (HTTP 403). An administrator needs to check the module settings.',
            $result['error']);
    }

    public function testAFallbackRefusalIsRecordedAndNotReadFromItsHeaders(): void
    {
        $module = $this->moduleWithFakeFallback();
        $module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponse = [false, ['HTTP/1.1 401 Unauthorized', 'WWW-Authenticate: Bearer'], []];

        $this->assertFalse($module->httpPost('https://ts.example.test/fhir/token', 'grant_type=client_credentials',
            'application/x-www-form-urlencoded', ['User-Agent: Redcap']));
        $result = $module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);
        $this->assertStringContainsString('(HTTP 401)', $result['error']);
    }

    public function testARequestThatRunsOutOfTimeIsNotSentAgainOnTheFallback(): void
    {
        $module = $this->moduleWithFakeFallback();
        $module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;

        $this->assertFalse($module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']));
        $this->assertFalse($module->httpPost('https://ts.example.test/fhir/token', 'grant_type=client_credentials',
            'application/x-www-form-urlencoded', ['User-Agent: Redcap']));
        $this->assertSame([], $module->streamRequests);
    }

    public function testWhenCurlCannotConnectTheFallbackIsStillTried(): void
    {
        $module = $this->moduleWithFakeFallback();
        $module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 7;
        $module->streamResponse = ['ok', ['HTTP/1.1 200 OK'], []];

        $this->assertSame('ok', $module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']));
        $this->assertCount(1, $module->streamRequests);
    }

    public function testARedirectChainThatStopsPartWayIsUnfinishedNotAFallbackRefusal(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 7;
        FakeHttpTransport::$redirectCount = 1;
        $module->streamResponse = ['', ['HTTP/1.1 302 Found', 'Location: https://down.test/fhir/metadata'], []];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_follow_redirects' => true]));

        $this->assertSame([], $module->streamRequests);
        $this->assertStringContainsString('could not be followed to the end', $errors);
    }

    public function testATokenRequestIsAPostThatA303TurnsIntoAGet(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = 'ok';

        $this->module->httpPost('https://ts.example.test/fhir/token', 'grant_type=client_credentials', 'application/x-www-form-urlencoded', []);

        $this->assertTrue(FakeHttpTransport::$calls[0]['post']);
        $this->assertNull(FakeHttpTransport::$calls[0]['custom_request'], 'a custom POST method would stay POST after a 303');
    }

    public function testNoLookupIsSentWithoutTheTokenItNeeds(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://ts.example.test/fhir/token';
        FakeHttpTransport::$response = false;

        $search = $this->module->searchOntology('http://example.test/vs', 'asth', 20);
        $info = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);
        $find = $this->module->findValueSet('name', 'asth');

        $this->assertSame([], $search);
        $this->assertSame('No access token could be obtained for the terminology server. An administrator needs to check the'
            . ' authentication settings of the module.', $info['error']);
        $this->assertSame($info['error'], $find['error']);
        foreach (FakeHttpTransport::$calls as $call) {
            $this->assertSame('https://ts.example.test/fhir/token', $call['url'], 'only token requests');
        }
        $this->assertSame(0, (int) ($this->module->systemSettings['fhir_breaker_failures'] ?? 0), 'not the FHIR server\'s failure');
    }

    public function testWithNoAuthenticationTheLookupIsSentWithoutAHeader(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = '{"expansion":{"contains":[]}}';

        $this->assertNull($this->module->getAuthHeader());
        $this->module->getValueSetInfo('http://example.test/vs');
        $this->assertSame(['User-Agent: Redcap'], FakeHttpTransport::$calls[0]['headers']);
    }

    public function testSettingsCheckErrorsShowAUrlsAmpersandsAsTheyAre(): void
    {
        FakeHttpTransport::$response = false;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'authentication_type' => 'cc', 'cc_token_endpoint' => "https://auth.example.test/token?realm=a&x=o'b",
            'cc_client_id' => 'id', 'cc_client_secret' => 'secret',
        ]));

        $this->assertStringContainsString("https://auth.example.test/token?realm=a&x=o'b", $errors, 'a plain-text alert');
    }

    public function testTheFallbackCollectsEveryWarningAndLeavesTheErrorHandlerAsItWas(): void
    {
        $module = $this->moduleWithFakeFallback();
        $before = set_error_handler(null);
        restore_error_handler();

        [$content, , $warnings] = $module->realStreamRequest('file:///nonexistent/fhir-provider-test');

        $this->assertFalse($content);
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('Failed to open stream', end($warnings));
        $after = set_error_handler(null);
        restore_error_handler();
        $this->assertSame($before, $after);
    }

    public function testEachRequestStartsWithoutTheLastOnesFailure(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 401;
        $this->module->validateSettings($this->settingsForCheck());

        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata';
        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('redirected the request', $errors);
        $this->assertStringNotContainsString('HTTP 401', $errors);
    }

    public function testAnOnlineDesignerLookupTheServerCouldNotAnswerDoesNotSendTheUserToAnAdmin(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = '{"resourceType":"OperationOutcome"}';
        foreach ([404, 422] as $status) {
            FakeHttpTransport::$httpCode = $status;
            $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);
            $this->assertSame("The terminology server could not answer the request (HTTP $status).", $result['error']);
        }
        FakeHttpTransport::$httpCode = 407;
        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);
        $this->assertStringContainsString('An administrator needs to check', $result['error']);
    }

    // --- review fixes ---

    public function testWithClientCredentialsTheMetadataProbeGoesWithTheToken(): void
    {
        FakeHttpTransport::$response = json_encode(['access_token' => 'tok-1', 'expires_in' => 3600, 'resourceType' => 'CapabilityStatement']);

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'authentication_type' => 'cc', 'cc_token_endpoint' => 'https://auth.example.test/token',
            'cc_client_id' => 'id', 'cc_client_secret' => 'secret',
        ]));

        $this->assertSame('', $errors);
        $this->assertSame('https://auth.example.test/token', FakeHttpTransport::$calls[0]['url'], 'the token first');
        $this->assertSame('http://ts.example.test/fhir/metadata', FakeHttpTransport::$calls[1]['url']);
        $this->assertContains('Authorization: Bearer tok-1', FakeHttpTransport::$calls[1]['headers']);
        $this->assertNotContains('Authorization: Basic ' . base64_encode('id:secret'), FakeHttpTransport::$calls[1]['headers'],
            'the client secret only goes to the token endpoint');
    }

    public function testTheMetadataErrorStillComesFirst(): void
    {
        FakeHttpTransport::$response = false;
        FakeHttpTransport::$httpCode = 503;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck([
            'authentication_type' => 'cc', 'cc_token_endpoint' => 'https://auth.example.test/token',
            'cc_client_id' => 'id', 'cc_client_secret' => 'secret',
        ]));

        $this->assertStringStartsWith('Failed to get metadata', $errors);
        $this->assertStringContainsString('Failed to get Authentication Token', $errors);
    }

    public function testTheLogLeavesOutTheQueryAUserTyped(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'fhirlog');
        $previous = (string) ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
            FakeHttpTransport::$response = '{}';
            FakeHttpTransport::$httpCode = 404;
            $this->module->httpGet('https://ts.example.test/fhir/ValueSet/$expand?url=x&filter=asthma', []);
            FakeHttpTransport::$httpCode = 0;
            FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;
            $this->module->httpGet('https://ts.example.test/fhir/ValueSet/$expand?url=x&filter=asthma', []);
            FakeHttpTransport::$errno = 60;
            $this->module->httpGet('https://ts.example.test/fhir/ValueSet/$expand?url=x&filter=asthma', []);
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', $previous);
            @unlink($log);
        }
        $this->assertSame(3, substr_count($logged, 'https://ts.example.test/fhir/ValueSet/$expand'));
        $this->assertStringNotContainsString('asthma', $logged);
    }

    public function testAMissingCaBundleIsNotBlamedOnTheServer(): void
    {
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 77;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString("PHP's CA bundle on the REDCap server could not be loaded", $errors);
        $this->assertStringNotContainsString('Skip TLS', $errors, 'turning checks off is not the fix');
    }

    public function testAnUnfinishedRedirectChainIsNotCalledARefusal(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['fhir_follow_redirects'] = true;
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;

        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);

        $this->assertStringContainsString('could not be followed to the end', $result['error']);
        $this->assertStringNotContainsString('does not follow redirects', $result['error']);
    }

    public function testATokenFailureSaysWhyTheTokenRequestFailed(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://ts.example.test/fhir/token';
        FakeHttpTransport::$response = '{"error":"invalid_client"}';
        FakeHttpTransport::$httpCode = 401;

        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);
        $this->assertStringEndsWith('The token endpoint refused the request (HTTP 401).', $result['error']);

        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;
        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);
        $this->assertStringEndsWith("The token endpoint's TLS certificate could not be verified.", $result['error']);
    }

    private function captureLog(callable $run): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'fhirlog');
        $previous = (string) ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $run();
            return (string) file_get_contents($log);
        } finally {
            ini_set('error_log', $previous);
            @unlink($log);
        }
    }

    private function ccSettings(): array
    {
        return $this->settingsForCheck(['authentication_type' => 'cc', 'cc_token_endpoint' => 'https://auth.example.test/token',
            'cc_client_id' => 'id', 'cc_client_secret' => 'secret']);
    }

    public function testATokenEndpointsOauthErrorIsShownAndLogged(): void
    {
        FakeHttpTransport::$response = '{"error":"invalid_client","error_description":"Client <b>authentication</b> failed"}';
        FakeHttpTransport::$httpCode = 401;

        $errors = (string) $this->module->validateSettings($this->ccSettings());
        $this->assertStringContainsString("Failed to get Authentication Token for fhir server at 'https://auth.example.test/token' - the server"
            . ' answered HTTP 401 (check the authentication settings): invalid_client - Client &lt;b&gt;authentication&lt;/b&gt; failed', $errors);

        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://ts.example.test/fhir/token';
        $logged = $this->captureLog(fn () => $this->module->getAuthHeader());
        $this->assertStringContainsString('Failed to negotiate auth token : https://ts.example.test/fhir/token answered HTTP 401: "invalid_client - Client <b>authentication</b> failed"', $logged);
    }

    public function testWhenTheTokenFailsTheProbesRefusalIsNotASecondError(): void
    {
        FakeHttpTransport::$response = '{"error":"invalid_client"}';
        FakeHttpTransport::$httpCode = 401;

        $errors = (string) $this->module->validateSettings($this->ccSettings());

        $this->assertStringContainsString('Failed to get Authentication Token', $errors);
        $this->assertStringNotContainsString('Failed to get metadata', $errors);
    }

    public function testARedirectTargetsQueryIsNotLogged(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 301;
        FakeHttpTransport::$redirectUrl = 'https://other.example.test/fhir/ValueSet/$expand?url=x&filter=asthma';

        $logged = $this->captureLog(fn () => $this->module->httpGet('https://ts.example.test/fhir/ValueSet/$expand?url=x&filter=asthma', []));

        $this->assertStringContainsString('"https://other.example.test/fhir/ValueSet/$expand"', $logged);
        $this->assertStringNotContainsString('asthma', $logged);
    }

    public function testATimeoutIsNamedByTheSettingsCheckAndDoesNotOutliveItsRequest(): void
    {
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;
        $errors = (string) $this->module->validateSettings($this->settingsForCheck());
        $this->assertStringContainsString("Failed to get metadata for fhir server at 'http://ts.example.test/fhir' - no answer within 10 seconds", $errors);

        FakeHttpTransport::$errno = 0;
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 302;
        FakeHttpTransport::$redirectUrl = 'https://ts.example.test/fhir/metadata';
        $errors = (string) $this->module->validateSettings($this->settingsForCheck());
        $this->assertStringContainsString('redirected the request', $errors);
        $this->assertStringNotContainsString('no answer within', $errors);
    }

    public function testACertificateFailureAfterARedirectNamesTheRedirect(): void
    {
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;
        FakeHttpTransport::$redirectCount = 1;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['fhir_follow_redirects' => true]));

        $this->assertStringContainsString('the TLS certificate of the server it led to could not be verified', $errors);
        $this->assertStringNotContainsString('Skip TLS', $errors);
    }

    public function testAProxyRefusalNamesTheProxy(): void
    {
        FakeHttpTransport::$response = '';
        FakeHttpTransport::$httpCode = 407;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('the proxy refused the request (HTTP 407)', $errors);
    }

    public function testATokenEndpointCannotForgeALogLine(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://ts.example.test/fhir/token';
        FakeHttpTransport::$response = '{"error":"x\\nForged: line"}';
        FakeHttpTransport::$httpCode = 400;

        $logged = $this->captureLog(fn () => $this->module->getAuthHeader());

        $this->assertStringContainsString('answered HTTP 400: "x\\nForged: line"', $logged);
        $this->assertStringNotContainsString("\nForged", $logged);
    }

    public function testAnOauthErrorOn400StillPointsAtTheAuthenticationSettings(): void
    {
        FakeHttpTransport::$response = '{"error":"unauthorized_client"}';
        FakeHttpTransport::$httpCode = 400;

        $errors = (string) $this->module->validateSettings($this->ccSettings());

        $this->assertStringContainsString('answered HTTP 400 (check the authentication settings): unauthorized_client', $errors);
    }

    public function testAProxyRefusingAnHttpsConnectIsNamedAndNotRetriedOnTheFallback(): void
    {
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 56;
        FakeHttpTransport::$connectCode = 407;

        $errors = (string) $this->module->validateSettings($this->settingsForCheck());

        $this->assertStringContainsString('the proxy refused the request (HTTP 407)', $errors);
    }

    public function testATokenEndpointThatTimesOutIsWorthARetry(): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://ts.example.test/fhir/token';
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;

        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);

        $this->assertSame('The token endpoint did not answer in time. Please try again shortly.', $result['error']);
    }

    // --- a refused cached token, a hanging token endpoint, the fallback's refusals ---

    private const VS_BODY = '{"resourceType":"ValueSet","expansion":{"contains":[{"code":"1","system":"http://s","display":"One"}]}}';

    /**
     * Client credentials configured, and $cached (if any) in the session as a token still within
     * its expiry - one the server has accepted before, unless $accepted is false.
     */
    private function withClientCredentials(?string $cached, bool $accepted = true): void
    {
        $this->module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        $this->module->systemSettings['authentication_type'] = 'cc';
        $this->module->systemSettings['cc_token_endpoint'] = 'https://ts.example.test/fhir/token';
        $this->module->systemSettings['cc_client_id'] = 'id';
        $this->module->systemSettings['cc_client_secret'] = 'secret';
        if ($cached !== null) {
            $_SESSION['FHIR_ONTOLOGY_TOKEN'] = $cached;
            $_SESSION['FHIR_ONTOLOGY_TOKEN_EXPIRES'] = time() + 600;
            if ($accepted) {
                $_SESSION['FHIR_ONTOLOGY_TOKEN_ACCEPTED'] = $cached;
            }
        }
    }

    /** @return list<string> each request as "METHOD bearer-token-or-dash" */
    private function requestsSent(): array
    {
        return array_map(static function (array $call): string {
            $bearer = '-';
            foreach ($call['headers'] as $header) {
                if (str_starts_with($header, 'Authorization: Bearer ')) {
                    $bearer = substr($header, 22);
                }
            }
            return $call['method'] . ' ' . $bearer;
        }, FakeHttpTransport::$calls);
    }

    public function testARefusedCachedTokenIsReplacedAndTheLookupSentOnceMore(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new","expires_in":3600}', 200], [self::VS_BODY, 200]];

        $this->assertSame(self::VS_BODY, $this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(['GET old', 'POST -', 'GET new'], $this->requestsSent());
        $this->assertSame('new', $_SESSION['FHIR_ONTOLOGY_TOKEN']);
    }

    public function testASearchAndAValueSetLookupRetryToo(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], [self::VS_BODY, 200]];
        $this->assertSame(['1|http://s' => 'One'], $this->module->searchOntology('http://example.test/vs', 'term', 20));

        FakeHttpTransport::reset();
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], ['{"resourceType":"Bundle","entry":[]}', 200]];
        $result = $this->module->findValueSet('name', 'asthma');
        $this->assertSame([['label' => 'No matches found', 'value' => '__NMF__']], $result);
        $this->assertSame(['GET old', 'POST -', 'GET new'], $this->requestsSent());
    }

    public function testAFreshTokenThatIsRefusedIsNotRetried(): void
    {
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 401]];

        $this->assertFalse($this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(['POST -', 'GET new'], $this->requestsSent());
    }

    public function testA403IsNotRetriedAndKeepsTheCachedToken(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 403]];

        $this->assertFalse($this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(['GET old'], $this->requestsSent());
        $this->assertSame('old', $_SESSION['FHIR_ONTOLOGY_TOKEN']);
    }

    public function testNoSecondLookupWhenTheNewTokenCannotBeFetched(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 401], ['{"error":"invalid_client"}', 401]];

        $result = $this->module->redcap_module_ajax('get-valueset-info', ['valueSet' => 'http://example.test/vs'], null);

        $this->assertSame(['GET old', 'POST -'], $this->requestsSent());
        $this->assertStringContainsString('access token', $result['error']);
        $this->assertArrayNotHasKey('FHIR_ONTOLOGY_TOKEN', $_SESSION);
    }

    public function testALookupSendsAtMostTwoRequests(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], ['{}', 401], ['{"access_token":"newer"}', 200]];

        $this->assertFalse($this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(['GET old', 'POST -', 'GET new'], $this->requestsSent());
    }

    public function testATokenEndpointThatHangsCountsForTheBreaker(): void
    {
        $this->withClientCredentials(null);
        $this->module->systemSettings['fhir_timeout'] = 1;
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = CURLE_OPERATION_TIMEDOUT;
        FakeHttpTransport::$delay = 0.85;

        $this->assertFalse($this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(1, (int) $this->module->systemSettings['fhir_breaker_failures']);
        $this->assertSame(['POST -'], $this->requestsSent());
    }

    public function testATokenRefusedAtOnceIsNotCountedForTheBreaker(): void
    {
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"error":"invalid_client"}', 401]];

        $this->assertFalse($this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(0, (int) ($this->module->systemSettings['fhir_breaker_failures'] ?? 0));
    }

    public function testTheFallbackKeepsARefusalsBodyForTheSettingsCheck(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponse = ['{"error":"invalid_client","error_description":"Bad secret"}', ['HTTP/1.1 401 Unauthorized'], []];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['authentication_type' => 'cc',
            'cc_token_endpoint' => 'https://auth.example.test/token', 'cc_client_id' => 'id', 'cc_client_secret' => 'secret']));

        $this->assertTrue($module->streamRequests[0]['context']['http']['ignore_errors']);
        $this->assertStringContainsString('answered HTTP 401 (check the authentication settings): invalid_client - Bad secret', $errors);
    }

    public function testTheFallbackNeverReturnsARefusalsBodyAsAResult(): void
    {
        $module = $this->moduleWithFakeFallback();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponse = ['<html>Service Unavailable</html>', ['HTTP/1.1 503 Service Unavailable'], []];

        $this->assertFalse($module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap'], 'https://ts.example.test/fhir'));
        $this->assertFalse($module->httpPost('https://ts.example.test/fhir/ValueSet/$expand', '{}', 'application/json', ['User-Agent: Redcap'], 'https://ts.example.test/fhir'));
    }

    public function testAnEmptyTokenEndpointIsNamedAndNothingIsSentToIt(): void
    {
        FakeHttpTransport::$response = '{}';

        $errors = (string) $this->module->validateSettings($this->settingsForCheck(['authentication_type' => 'cc', 'cc_token_endpoint' => ' ']));

        $this->assertStringContainsString('The OAuth2 token endpoint is empty', $errors);
        $this->assertNotContains('POST -', $this->requestsSent());
    }

    public function testAnEarlierCachedTokenDoesNotMakeALaterFreshOneRetry(): void
    {
        $this->withClientCredentials('old');
        FakeHttpTransport::$queue = [[self::VS_BODY, 200]];
        $this->module->getValueSetInfo('http://example.test/vs');

        $_SESSION['FHIR_ONTOLOGY_TOKEN_EXPIRES'] = time() - 1;
        FakeHttpTransport::$calls = [];
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 401]];
        $this->assertFalse($this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(['POST -', 'GET new'], $this->requestsSent());
    }

    public function testASuccessfulRetryClearsTheBreakersCount(): void
    {
        $this->withClientCredentials('old');
        $this->module->systemSettings['fhir_breaker_failures'] = 2;
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], [self::VS_BODY, 200]];

        $this->module->getValueSetInfo('http://example.test/vs');

        $this->assertSame(0, (int) $this->module->systemSettings['fhir_breaker_failures']);
    }

    public function testATokenTheServerHasNeverAcceptedIsNotRetried(): void
    {
        $this->withClientCredentials('old', false);
        FakeHttpTransport::$queue = [['{}', 401]];

        $this->assertFalse($this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(['GET old'], $this->requestsSent());
    }

    public function testAServerThatRefusesEveryTokenCostsOneRequestPerLookup(): void
    {
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 401]];
        $this->module->getValueSetInfo('http://example.test/vs');

        FakeHttpTransport::$calls = [];
        FakeHttpTransport::$queue = [['{}', 401]];
        $this->module->getValueSetInfo('http://example.test/vs');

        $this->assertSame(['GET new'], $this->requestsSent(), 'the cached token, refused before, is not replaced');
    }

    public function testATokenThatWorkedIsReplacedWhenItIsLaterRefused(): void
    {
        $this->withClientCredentials('old', false);
        FakeHttpTransport::$queue = [[self::VS_BODY, 200]];
        $this->module->getValueSetInfo('http://example.test/vs');

        FakeHttpTransport::$calls = [];
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], [self::VS_BODY, 200]];
        $this->assertSame(self::VS_BODY, $this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(['GET old', 'POST -', 'GET new'], $this->requestsSent());
    }

    public function testBothLookupRequestsOfARetryCountForTheBreaker(): void
    {
        $this->withClientCredentials('old');
        $this->module->systemSettings['fhir_timeout'] = 1;
        FakeHttpTransport::$delay = 0.45;
        FakeHttpTransport::$queue = [['{}', 401], ['{"access_token":"new"}', 200], ['{}', 500]];

        $this->assertFalse($this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(1, (int) $this->module->systemSettings['fhir_breaker_failures'], 'two 0.45s lookup requests: 0.9s of a 1s timeout');
    }

    public function testASlowTokenRequestIsNotChargedToAFastRefusal(): void
    {
        $this->withClientCredentials(null);
        $this->module->systemSettings['fhir_timeout'] = 1;
        FakeHttpTransport::$delay = 0.5;
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 400]];

        $this->assertFalse($this->module->getValueSetInfo('http://example.test/vs'));

        $this->assertSame(0, (int) ($this->module->systemSettings['fhir_breaker_failures'] ?? 0), 'the lookup took 0.5s of a 1s timeout');
    }

    public function testATokenWhoseLookupFailedForAnotherReasonIsNotMarkedAccepted(): void
    {
        foreach ([[false, 0, 28], ['{}', 503, 0]] as [$body, $code, $errno]) {
            $this->clearSession();
            FakeHttpTransport::reset();
            $this->withClientCredentials(null);
            FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], [$body, $code]];
            FakeHttpTransport::$errno = $errno;
            $this->module->getValueSetInfo('http://example.test/vs');

            $this->assertArrayNotHasKey('FHIR_ONTOLOGY_TOKEN_ACCEPTED', $_SESSION, "HTTP $code / errno $errno");
        }

        $this->clearSession();
        FakeHttpTransport::reset();
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 404]];
        $this->module->getValueSetInfo('http://example.test/vs');
        $this->assertSame('new', $_SESSION['FHIR_ONTOLOGY_TOKEN_ACCEPTED'] ?? null, 'a 404 came after the token was checked');
    }

    public function testATokenEndpointWithSpacesAroundItIsUsedTrimmed(): void
    {
        FakeHttpTransport::$response = '{"access_token":"t"}';
        $this->module->validateSettings($this->settingsForCheck(['authentication_type' => 'cc',
            'cc_token_endpoint' => ' https://auth.example.test/token ', 'cc_client_id' => 'id', 'cc_client_secret' => 'secret']));
        $this->assertSame('https://auth.example.test/token', FakeHttpTransport::$calls[0]['url']);

        FakeHttpTransport::reset();
        $this->withClientCredentials(null);
        $this->module->systemSettings['cc_token_endpoint'] = ' https://ts.example.test/fhir/token ';
        FakeHttpTransport::$response = '{"access_token":"t"}';
        $this->module->getAuthHeader();
        $this->assertSame('https://ts.example.test/fhir/token', FakeHttpTransport::$calls[0]['url']);
    }

    public function testAnOpenBreakerWithClientCredentialsNamesTheTokenEndpointToo(): void
    {
        $this->withClientCredentials(null);
        $this->module->systemSettings['fhir_breaker_open_until'] = time() + 60;

        $result = $this->module->findValueSet('name', 'asthma');

        $this->assertSame(['error' => 'The terminology server or its token endpoint is not responding. Please try again shortly.'], $result);
    }

    public function testALookupWithoutATokenMarksNoTokenAccepted(): void
    {
        $this->withClientCredentials(null);
        FakeHttpTransport::$queue = [['{"access_token":"new"}', 200], ['{}', 401]];
        $this->module->getValueSetInfo('http://example.test/vs');

        $this->module->systemSettings['authentication_type'] = 'none';
        FakeHttpTransport::$queue = [[self::VS_BODY, 200]];
        $this->module->getValueSetInfo('http://example.test/vs');

        $this->assertArrayNotHasKey('FHIR_ONTOLOGY_TOKEN_ACCEPTED', $_SESSION, 'the refused token was not sent this time');
    }

    /** (a method, so Psalm doesn't take $_SESSION as empty after the module has written to it) */
    private function clearSession(): void
    {
        $_SESSION = [];
    }

    // --- REDCap's CA bundle and core's proxy rule ----------------------------

    private const BUNDLE = '/var/www/redcap/redcap_v17.6.10/Resources/misc/cacert.pem';

    /**
     * A module whose REDCap-side inputs are set by the test: REDCap's CA bundle (null: the Control
     * Center setting is off), core's shouldUseProxy() (null: this REDCap hasn't got one), the proxy
     * host; fallback requests are recorded and answered from $streamResponses, in order.
     */
    private function moduleWithSeams(?string $bundle = self::BUNDLE, ?\Closure $coreProxyRule = null, string $proxyHost = ''): FhirOntologyAutocompleteExternalModule
    {
        $module = new class extends FhirOntologyAutocompleteExternalModule {
            public ?string $bundle = null;
            public ?\Closure $coreRule = null;
            public string $proxyHost = '';
            /** @var list<array{url: string, context: array<string, array<string, mixed>>}> */
            public array $streamRequests = [];
            /** @var list<array{0: string|false, 1: list<string>, 2: list<string>}> */
            public array $streamResponses = [];

            #[\Override]
            protected function redcapCaBundle(): ?string
            {
                return $this->bundle;
            }

            #[\Override]
            protected function coreProxyRule(): ?callable
            {
                return $this->coreRule;
            }

            #[\Override]
            protected function proxyHostname(): string
            {
                return $this->proxyHost;
            }

            #[\Override]
            protected function streamRequest(string $fullUrl, array $context): array
            {
                $this->streamRequests[] = ['url' => $fullUrl, 'context' => $context];
                return array_shift($this->streamResponses) ?? [false, [], []];
            }
        };
        $module->bundle = $bundle;
        $module->coreRule = $coreProxyRule;
        $module->proxyHost = $proxyHost;
        $module->systemSettings['fhir_api_url'] = 'https://ts.example.test/fhir';
        return $module;
    }

    /** The warnings PHP 8.3's stream wrapper gives for a certificate it can't verify. */
    private const CERTIFICATE_WARNINGS = [
        "file_get_contents(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000086:SSL routines::certificate verify failed",
        'file_get_contents(): Failed to enable crypto',
    ];

    public function testACertificateTheServersStoreCantVerifyIsRetriedWithRedcapsBundle(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$queue = [[false, 0, 60], ['{"ok":true}', 200, 0]];

        $this->assertSame('{"ok":true}', $module->httpGet('https://ts.example.test/fhir/metadata', ['User-Agent: Redcap']));

        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertNull(FakeHttpTransport::$calls[0]['cainfo'], 'the server\'s own store first');
        $this->assertSame(self::BUNDLE, FakeHttpTransport::$calls[1]['cainfo']);
        $this->assertTrue(FakeHttpTransport::$calls[1]['verify_peer']);
        $this->assertSame(2, FakeHttpTransport::$calls[1]['verify_host']);
    }

    public function testAStoreThatCantBeLoadedIsRetriedWithRedcapsBundle(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$queue = [[false, 0, 77], ['{}', 200, 0]];

        $this->assertSame('{}', $module->httpPost('https://ts.example.test/fhir/ValueSet/$expand', '{}', 'application/json', []));
        $this->assertSame(self::BUNDLE, FakeHttpTransport::$calls[1]['cainfo']);
    }

    public function testAnInternalCaInTheServersStoreIsNotRetried(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$response = '{}';

        $module->httpGet('https://ts.example.test/fhir/metadata', []);

        $this->assertCount(1, FakeHttpTransport::$calls);
        $this->assertNull(FakeHttpTransport::$calls[0]['cainfo']);
    }

    public function testNoRetryWhenRedcapsBundleSettingIsOffOrTheFileIsMissing(): void
    {
        // (redcapCaBundle() is null for both)
        $module = $this->moduleWithSeams(null);
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;

        $this->assertFalse($module->httpGet('https://ts.example.test/fhir/metadata', []));
        $this->assertCount(1, FakeHttpTransport::$calls);
    }

    public function testNoRetryWhenTheCheckIsSkipped(): void
    {
        $module = $this->moduleWithSeams();
        $module->systemSettings['fhir_skip_tls_verify'] = true;
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;

        $module->httpGet('https://ts.example.test/fhir/metadata', []);
        $this->assertCount(1, FakeHttpTransport::$calls);
    }

    public function testNoRetryAfterAFollowedRedirect(): void
    {
        $module = $this->moduleWithSeams();
        $module->systemSettings['fhir_follow_redirects'] = true;
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;
        FakeHttpTransport::$redirectCount = 1;

        $module->httpPost('https://ts.example.test/fhir/ValueSet/$expand', '{}', 'application/json', []);
        $this->assertCount(1, FakeHttpTransport::$calls, 'the first server already had the POST');
    }

    public function testATokenRequestIsSentOnceOnTheRetry(): void
    {
        $module = $this->moduleWithSeams();
        $module->systemSettings['cc_token_endpoint'] = 'https://auth.example.test/token';
        FakeHttpTransport::$queue = [[false, 0, 60], ['{"access_token":"t","expires_in":3600}', 200, 0]];

        $this->assertSame('t', $module->getClientCredentialsToken('https://auth.example.test/token', 'id', 'secret'));

        // (curl got the POST once: the first attempt failed in the TLS handshake, before anything was sent)
        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertSame([null, self::BUNDLE], array_column(FakeHttpTransport::$calls, 'cainfo'));
    }

    public function testTheRetryGetsOnlyTheTimeLeft(): void
    {
        $module = $this->moduleWithSeams();
        $module->systemSettings['fhir_timeout'] = '10';
        FakeHttpTransport::$queue = [[false, 0, 60], ['{}', 200, 0]];
        FakeHttpTransport::$totalTime = 2.5;

        $module->httpGet('https://ts.example.test/fhir/metadata', []);

        $this->assertSame(10, FakeHttpTransport::$calls[0]['total_timeout']);
        $this->assertNull(FakeHttpTransport::$calls[0]['timeout_ms']);
        $this->assertSame(7500, FakeHttpTransport::$calls[1]['timeout_ms']);
        $this->assertSame(7500, FakeHttpTransport::$calls[1]['connect_timeout_ms']);
    }

    public function testNoRetryWhenTheTimeIsUsedUp(): void
    {
        $module = $this->moduleWithSeams();
        $module->systemSettings['fhir_timeout'] = '5';
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;
        FakeHttpTransport::$totalTime = 4.95;

        $module->httpGet('https://ts.example.test/fhir/metadata', []);
        $this->assertCount(1, FakeHttpTransport::$calls);
    }

    public function testBundleRetryTimeLeft(): void
    {
        $this->assertNull(FhirRequestPolicy::bundleRetryTimeLeft(false, 0, 10, 0.0), 'no bundle');
        $this->assertNull(FhirRequestPolicy::bundleRetryTimeLeft(true, 1, 10, 0.0), 'after a redirect');
        $this->assertSame(INF, FhirRequestPolicy::bundleRetryTimeLeft(true, 0, null, 3.0), 'no timeout');
        $this->assertSame(6.0, FhirRequestPolicy::bundleRetryTimeLeft(true, 0, '10', 4.0));
        $this->assertEqualsWithDelta(0.15, FhirRequestPolicy::bundleRetryTimeLeft(true, 0, 1, 0.85), 1e-9, 'just enough');
        $this->assertNull(FhirRequestPolicy::bundleRetryTimeLeft(true, 0, 1, 0.95), 'not enough');
    }

    public function testWhenBothStoresFailTheSettingsCheckSaysRedcapsBundleWasTried(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_api_url' => 'https://ts.example.test/fhir']));

        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertSame([], $module->streamRequests, 'still not sent on the fallback');
        $this->assertStringContainsString("the server's TLS certificate could not be verified", $errors);
        $this->assertStringContainsString('Skip TLS certificate checks for the terminology server and token endpoint', $errors);
        $this->assertStringContainsString("REDCap's CA bundle (Control Center, CA certificates) was tried as well", $errors);
    }

    public function testWithRedcapsBundleOffTheSettingsCheckMessageIsUnchanged(): void
    {
        $module = $this->moduleWithSeams(null);
        FakeHttpTransport::$httpCode = 0;
        FakeHttpTransport::$errno = 60;

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_api_url' => 'https://ts.example.test/fhir']));

        $this->assertStringContainsString("the server's TLS certificate could not be verified", $errors);
        $this->assertStringNotContainsString("REDCap's CA bundle", $errors);
    }

    public function testTheFallbackRetriesWithRedcapsBundle(): void
    {
        $module = $this->moduleWithSeams();
        $module->systemSettings['fhir_timeout'] = '10';
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CERTIFICATE_WARNINGS], ['{}', ['HTTP/1.1 200 OK'], []]];

        $this->assertSame('{}', $module->httpGet('https://ts.example.test/fhir/metadata', []));

        $this->assertCount(2, $module->streamRequests);
        $this->assertArrayNotHasKey('cafile', $module->streamRequests[0]['context']['ssl']);
        $this->assertSame(self::BUNDLE, $module->streamRequests[1]['context']['ssl']['cafile']);
        $this->assertTrue($module->streamRequests[1]['context']['ssl']['verify_peer']);
        $this->assertLessThanOrEqual(10.0, $module->streamRequests[1]['context']['http']['timeout']);
        $this->assertGreaterThan(9.0, $module->streamRequests[1]['context']['http']['timeout']);
    }

    public function testTheFallbackDoesNotRetryWithoutRedcapsBundle(): void
    {
        $module = $this->moduleWithSeams(null);
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CERTIFICATE_WARNINGS]];

        $this->assertFalse($module->httpGet('https://ts.example.test/fhir/metadata', []));
        $this->assertCount(1, $module->streamRequests);
    }

    public function testASuccessWithRedcapsBundleIsLoggedOncePerSessionPerHost(): void
    {
        $module = $this->moduleWithSeams();
        $log = tempnam(sys_get_temp_dir(), 'log');
        $previous = ini_set('error_log', $log);
        try {
            for ($i = 0; $i < 3; $i++) {
                FakeHttpTransport::$queue = [[false, 0, 60], ['{}', 200, 0]];
                $module->httpGet('https://ts.example.test/fhir/metadata', []);
            }
            $module->systemSettings['fhir_api_url'] = 'https://other.example.test/fhir';
            FakeHttpTransport::$queue = [[false, 0, 60], ['{}', 200, 0]];
            $module->httpGet('https://other.example.test/fhir/metadata', []);
        } finally {
            ini_set('error_log', (string) $previous);
        }
        $lines = (string) file_get_contents($log);
        unlink($log);

        $this->assertSame(1, substr_count($lines, 'https://ts.example.test/fhir/metadata was verified with REDCap\'s CA bundle'));
        $this->assertSame(1, substr_count($lines, 'https://other.example.test/fhir/metadata was verified with REDCap\'s CA bundle'));
    }

    public function testCoresProxyRuleDecidesWhereItExists(): void
    {
        $asked = [];
        $module = $this->moduleWithSeams(null, static function (string $url) use (&$asked): bool {
            $asked[] = $url;
            return true;
        }, 'http://proxy.example.test:3128');
        // (sameHostUrl() says REDCap's own host: core's rule, "proxy same host" on, still sends it via the proxy)
        FakeHttpTransport::$response = '{}';

        $module->httpGet('https://ts.example.test/fhir/metadata', []);
        $module->httpPost('https://ts.example.test/fhir/ValueSet/$expand', '{}', 'application/json', []);

        $this->assertSame(['http://proxy.example.test:3128', 'http://proxy.example.test:3128'], array_column(FakeHttpTransport::$calls, 'proxy'));
        $this->assertSame(['https://ts.example.test/fhir/metadata', 'https://ts.example.test/fhir/ValueSet/$expand'], $asked);
    }

    public function testCoresProxyRuleCanSendARequestDirect(): void
    {
        $module = $this->moduleWithSeams(null, static fn (string $url): bool => false, 'http://proxy.example.test:3128');
        FakeHttpTransport::$sameHost = false;
        FakeHttpTransport::$response = '{}';

        $module->httpGet('https://ts.example.test/fhir/metadata', []);
        $this->assertSame('', FakeHttpTransport::$calls[0]['proxy'], 'direct, not via a proxy from the environment');
    }

    public function testWithoutCoresRuleAProxyIsUsedForOtherHostsOnly(): void
    {
        $module = $this->moduleWithSeams(null, null, 'http://proxy.example.test:3128');
        FakeHttpTransport::$response = '{}';

        FakeHttpTransport::$sameHost = false;
        $module->httpGet('https://ts.example.test/fhir/metadata', []);
        FakeHttpTransport::$sameHost = true;
        $module->httpGet('https://ts.example.test/fhir/metadata', []);

        $this->assertSame(['http://proxy.example.test:3128', ''], array_column(FakeHttpTransport::$calls, 'proxy'));
    }

    public function testNoProxyIsSetWhenNoneIsConfigured(): void
    {
        $module = $this->moduleWithSeams(null, null, '');
        FakeHttpTransport::$sameHost = false;
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [['{}', ['HTTP/1.1 200 OK'], []]];

        $module->httpGet('https://ts.example.test/fhir/metadata', []);

        $this->assertSame('', FakeHttpTransport::$calls[0]['proxy'], 'curl: none, not one from the environment');
        $this->assertArrayNotHasKey('proxy', $module->streamRequests[0]['context']['http'], 'the fallback');
    }

    public function testTheFallbackFollowsCoresProxyRule(): void
    {
        $module = $this->moduleWithSeams(null, static fn (string $url): bool => true, 'http://proxy.example.test:3128');
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [['{}', ['HTTP/1.1 200 OK'], []], ['{}', ['HTTP/1.1 200 OK'], []]];

        $module->httpGet('https://ts.example.test/fhir/metadata', []);
        $module->httpPost('https://ts.example.test/fhir/ValueSet/$expand', '{}', 'application/json', []);

        foreach ($module->streamRequests as $request) {
            $this->assertSame('tcp://proxy.example.test:3128', $request['context']['http']['proxy']);
            $this->assertTrue($request['context']['http']['request_fulluri']);
            $this->assertStringContainsString('Proxy-Authorization: Basic ' . base64_encode('proxyuser:proxypass'),
                $request['context']['http']['header']);
        }
        $this->assertCount(2, $module->streamRequests);
    }

    public function testAFailedRetryReportsTheFirstFailureAndIsNotSentOnTheFallback(): void
    {
        $module = $this->moduleWithSeams();
        // (the server's store couldn't be loaded; the retry then ran out of the time left)
        FakeHttpTransport::$queue = [[false, 0, 77], [false, 0, CURLE_OPERATION_TIMEDOUT]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_api_url' => 'https://ts.example.test/fhir']));

        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertSame([], $module->streamRequests, 'not sent on the fallback');
        $this->assertStringContainsString("PHP's CA bundle on the REDCap server could not be loaded", $errors);
        $this->assertStringContainsString("REDCap's CA bundle (Control Center, CA certificates) was tried as well", $errors);
        $this->assertStringNotContainsString('no answer within', $errors);
    }

    public function testAFallbackRetryThatFailsAgainStillReportsTheCertificate(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CERTIFICATE_WARNINGS], [false, [], ['file_get_contents(): read timed out']]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_api_url' => 'https://ts.example.test/fhir']));

        $this->assertCount(2, $module->streamRequests);
        $this->assertStringContainsString("the server's TLS certificate could not be verified", $errors);
        $this->assertStringContainsString("REDCap's CA bundle (Control Center, CA certificates) was tried as well", $errors);
    }

    public function testTheBundleLogLineLeavesOutTheSearchAUserTyped(): void
    {
        $module = $this->moduleWithSeams();
        $log = tempnam(sys_get_temp_dir(), 'log');
        $previous = ini_set('error_log', $log);
        try {
            FakeHttpTransport::$queue = [[false, 0, 60], ['{}', 200, 0]];
            $module->httpGet('https://ts.example.test/fhir/ValueSet/$expand?filter=private-search-text', []);
        } finally {
            ini_set('error_log', (string) $previous);
        }
        $lines = (string) file_get_contents($log);
        unlink($log);

        $this->assertStringContainsString("was verified with REDCap's CA bundle", $lines);
        $this->assertStringNotContainsString('private-search-text', $lines);
    }

    public function testCoresProxyRuleNeedsAProxyToBeSet(): void
    {
        $module = $this->moduleWithSeams(null, static fn (string $url): bool => true, '');
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [['{}', ['HTTP/1.1 200 OK'], []]];

        $module->httpGet('https://ts.example.test/fhir/metadata', []);
        $this->assertSame('', FakeHttpTransport::$calls[0]['proxy']);
        $this->assertArrayNotHasKey('proxy', $module->streamRequests[0]['context']['http'], 'the fallback');
        $this->assertArrayNotHasKey('request_fulluri', $module->streamRequests[0]['context']['http']);
    }

    /** The warnings PHP 8.3's stream wrapper gives when openssl.cafile names a missing file. */
    private const CA_FILE_WARNINGS = [
        "failed loading cafile stream: `/etc/ssl/missing.pem'",
        'file_get_contents(): Failed to enable crypto',
    ];

    public function testTheFallbackRetriesWithRedcapsBundleWhenPhpsCaFileCantBeLoaded(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CA_FILE_WARNINGS], ['{}', ['HTTP/1.1 200 OK'], []]];

        $this->assertSame('{}', $module->httpGet('https://ts.example.test/fhir/metadata', []));
        $this->assertSame(self::BUNDLE, $module->streamRequests[1]['context']['ssl']['cafile']);
    }

    public function testAFallbackCaFileFailureIsReportedAsThisServersSetup(): void
    {
        $module = $this->moduleWithSeams(null);
        FakeHttpTransport::$httpCode = 0;
        $module->streamResponses = [[false, [], self::CA_FILE_WARNINGS]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_api_url' => 'https://ts.example.test/fhir']));

        $this->assertCount(1, $module->streamRequests);
        $this->assertStringContainsString("PHP's CA bundle on the REDCap server could not be loaded", $errors);
    }

    public function testIsCaFileWarning(): void
    {
        $this->assertTrue(FhirRequestPolicy::isCaFileWarning(self::CA_FILE_WARNINGS));
        $this->assertTrue(FhirRequestPolicy::isCaFileWarning(["no valid certs found cafile stream: `/etc/ssl/empty.pem'"]));
        $this->assertFalse(FhirRequestPolicy::isCaFileWarning(self::CERTIFICATE_WARNINGS));
    }

    public function testARetryThatFindsTheCertificateUntrustedIsReportedWhenPhpsStoreCouldntBeLoaded(): void
    {
        $module = $this->moduleWithSeams();
        FakeHttpTransport::$queue = [[false, 0, 77], [false, 0, 60]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_api_url' => 'https://ts.example.test/fhir']));

        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertStringContainsString("the server's TLS certificate could not be verified", $errors);
        $this->assertStringContainsString('was tried as well', $errors);
    }

    public function testARetryThatGotPastTheCertificateIsWhatIsReported(): void
    {
        $module = $this->moduleWithSeams();
        // (verified with REDCap's bundle, then redirected to a server whose certificate fails)
        FakeHttpTransport::$queue = [[false, 0, 60], [false, 0, 60, 1]];

        $errors = (string) $module->validateSettings($this->settingsForCheck(['fhir_api_url' => 'https://ts.example.test/fhir', 'fhir_follow_redirects' => true]));

        $this->assertCount(2, FakeHttpTransport::$calls);
        $this->assertSame([], $module->streamRequests, 'not sent on the fallback');
        $this->assertStringContainsString('the TLS certificate of the server it led to could not be verified', $errors);
    }
}
