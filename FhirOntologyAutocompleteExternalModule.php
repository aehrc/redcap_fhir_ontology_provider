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

use ExternalModules\AbstractExternalModule;
use ExternalModules\ExternalModules;

require_once __DIR__ . '/FhirRequestPolicy.php';


class FhirOntologyAutocompleteExternalModule extends AbstractExternalModule implements \OntologyProvider
{
    /**
     * Where the latest httpGet()/httpPost() was redirected to when it refused to follow
     * (credentials stripped; '' if the response named nowhere), else null - so validateSettings()
     * can tell the admin. Reset at the start of every call.
     */
    private ?string $lastRefusedRedirect = null;

    /** Whether $lastRefusedRedirect was refused by the file_get_contents fallback, which never follows. */
    private bool $lastRefusalByFallback = false;

    /** Whether the latest request, following redirects, ended on one curl couldn't follow to the end. */
    private bool $lastRedirectIncomplete = false;

    /** Whether the latest request failed because the server's TLS certificate couldn't be verified. */
    private bool $lastTlsFailure = false;

    /** Whether the latest request failed because PHP's CA bundle on this server couldn't be loaded. */
    private bool $lastCaBundleFailure = false;

    /** Whether the latest certificate failure was on a server a redirect led to, not the configured one. */
    private bool $lastTlsAfterRedirect = false;

    /** Whether the latest request was sent again with REDCap's CA bundle after the server's own store failed it. */
    private bool $lastRedcapBundleTried = false;

    /** Whether the latest request ran out of time. */
    private bool $lastTimedOut = false;

    /** The start of the latest refused response's body (an OAuth2 error, an OperationOutcome), else null. */
    private ?string $lastErrorBody = null;

    /** The latest request's status, if the server refused it (400 or above), else null. */
    private ?int $lastHttpStatus = null;

    /** Whether the latest getAuthHeader() needed a client-credentials token and couldn't get one. */
    private bool $lastTokenFailed = false;

    /** Whether the latest getAuthHeader()'s client-credentials token came from the session cache. */
    private bool $lastTokenFromCache = false;

    /** Whether the terminology server has accepted that cached token before. */
    private bool $lastTokenAccepted = false;

    /** The latest getAuthHeader()'s client-credentials token, if it got one. */
    private ?string $lastToken = null;

    /** validateSettings() checks with the "Skip TLS certificate checks" value being saved: see getSkipTlsVerify(). */
    private ?bool $skipTlsVerifyOverride = null;

    /** For the Online Designer when a lookup fails: a redirect, a certificate, a refusal or a token need an admin, not a retry. */
    private const REFUSED_REDIRECT_MESSAGE = 'The terminology server redirected the request, and the module does not follow redirects. An administrator needs to check the FHIR API URL in the module settings.';
    private const INCOMPLETE_REDIRECT_MESSAGE = "The terminology server's redirects could not be followed to the end. An administrator needs to check the FHIR API URL in the module settings.";
    /** Session key: hosts whose certificate REDCap's CA bundle verified, already logged this session. */
    private const REDCAP_BUNDLE_SESSION_KEY = 'FHIR_ONTOLOGY_REDCAP_CA_BUNDLE_USED';

    private const TLS_FAILURE_MESSAGE = "The terminology server's TLS certificate could not be verified. An administrator needs to check the module settings.";
    private const TOKEN_FAILED_MESSAGE = 'No access token could be obtained for the terminology server. An administrator needs to check the authentication settings of the module.';
    private const NOT_RESPONDING_MESSAGE = 'The terminology server is not responding. Please try again shortly.';
    private const SKIP_TLS_SETTING_NAME = 'Skip TLS certificate checks for the terminology server and token endpoint';

    /**
     * Makes this module's ontologies available to REDCap. Done here rather than in a constructor,
     * which REDCap's module security scan rejects: REDCap calls this hook on every page of a project
     * the module is enabled in, including the three that use ontology providers (the Online
     * Designer, its field editor, and the auto-suggest lookup behind data entry and surveys, which
     * is AJAX and fires no other hook). OntologyManager keys providers by service prefix, so a
     * second call changes nothing.
     */
    public function redcap_every_page_before_render($project_id)
    {
        \OntologyManager::getOntologyManager()->addProvider($this);
    }


    public function redcap_data_entry_form($project_id, $record,
                                           $instrument, $event_id, $group_id, $repeat_instance)
    {

        if ($this->getSystemSetting('add_value_tooltip')) {
            print('<script src="' . $this->getUrl('js/value-tooltip.js') . '"></script>');
        }
    }


    public function redcap_survey_page($project_id, $record,
                                       $instrument, $event_id, $group_id, $survey_hash, $response_id,
                                       $repeat_instance)
    {

        if ($this->getSystemSetting('add_value_tooltip')) {
            print('<script src="' . $this->getUrl('js/value-tooltip.js') . '"></script>');
        }
    }

    /**
     * Backs the Online Designer's ontology-picker JS (getOnlineDesignerSection()),
     * called via the JavaScript Module Object's ajax() method - see config.json's
     * auth-ajax-actions. This is the only caller for both actions; there is no
     * public REDCap-facing API contract here to keep stable beyond that.
     *
     * A returned array becomes a normal resolved payload on the JS side, not a
     * rejection - including the {error: "..."} shape, which is how a domain-level
     * failure (breaker open, transport failure, malformed FHIR response) is
     * signalled to the two .then() handlers in getOnlineDesignerSection(). A
     * thrown exception (none here) would instead reject the JS promise.
     */
    public function redcap_module_ajax($action, $payload, $project_id)
    {
        $payload = is_array($payload) ? $payload : [];

        if ($action === 'find-valueset') {
            $type = isset($payload['type']) ? $payload['type'] : null;
            $query = isset($payload['query']) ? $payload['query'] : null;
            if ($type === null || $query === null) {
                return ['error' => 'Missing required parameter "type" or "query".'];
            }
            if (!$this->isValidValuesetQueryType($type)) {
                return ['error' => "Unknown find type '{$type}'."];
            }
            return $this->findValueSet($type, $query);
        }

        if ($action === 'get-valueset-info') {
            $valueSet = isset($payload['valueSet']) ? $payload['valueSet'] : null;
            if ($valueSet === null) {
                return ['error' => 'Missing required parameter "valueSet".'];
            }
            $info = $this->getValueSetInfo($valueSet);
            if ($info === false) {
                // Breaker open, or the server did not answer (or redirected).
                return ['error' => $this->lookupFailureMessage()];
            }
            $decoded = json_decode($info, true);
            if (!is_array($decoded)) {
                return ['error' => 'The terminology server returned an unparseable response.'];
            }
            return $decoded;
        }

        return ['error' => 'Unknown action.'];
    }


    public function validateSettings($settings)
    {
        // Every setting this module declares is system-level (config.json has no
        // "project-settings" key at all), so a project-scope Configure dialog save
        // calls this with none of them present in $settings. Previously this fell
        // through to an unconditional httpGet($settings['fhir_api_url'] . '/metadata', ...)
        // with an undefined/empty fhir_api_url, which always failed and surfaced
        // "Failed to get metadata for fhir server at ''" on every project-level
        // save - there is nothing to validate at that scope, so return early.
        if (!array_key_exists('fhir_api_url', $settings)) {
            return '';
        }

        $errors = '';

        $rnr = $settings['return_no_result'];
        $label = trim($settings['no_result_label']);
        $code = trim($settings['no_result_code']);

        if ($rnr) {
            // check we have a code and label
            if ($label === '') {
                $errors .= "No Result Label is required\n";
            } else if ($label != strip_tags($label)) {
                $errors .= "No Results Label has illegal characters - " . $label . "\n";
            }

            if ($code === '') {
                $errors .= "No Result Code is required\n";
            } else if ($code != strip_tags($code)
                || strpos($code, "'") !== false
                || strpos($code, '"') !== false
            ) {
                $errors .= "No Results Code has illegal characters - " . $code . "\n";
            }
        }

        $fhirUrl = $settings['fhir_api_url'];
        if ($fhirUrl) {
            $strlen = strlen($fhirUrl);
            if ('/' === $fhirUrl[$strlen - 1]) {
                // remove trailing /
                $fhirUrl = substr($fhirUrl, 0, $strlen - 1);
            }
        }
        $headers = ['User-Agent: Redcap'];
        $authType = $settings['authentication_type'];
        if ($authType === 'basic') {
            $authUser = $settings['basic_user_id'];
            $authPassword = $settings['basic_user_password'];
            $headers[] = 'Authorization: Basic ' . base64_encode($authUser . ':' . $authPassword);
        }
        // (checked with the "Follow HTTP redirects" and "Skip TLS certificate checks" values being
        // saved, not the stored ones)
        $followRedirects = FhirRequestPolicy::isTicked($settings['fhir_follow_redirects'] ?? null);
        $this->skipTlsVerifyOverride = FhirRequestPolicy::isTicked($settings['fhir_skip_tls_verify'] ?? null);
        try {
            $errors .= $this->checkServerSettings($settings, $fhirUrl, $headers, $authType, $followRedirects);
        } finally {
            $this->skipTlsVerifyOverride = null;
        }
        return $errors;
    }

    /**
     * validateSettings()' requests to the FHIR server and token endpoint.
     *
     * @param list<string> $headers
     */
    private function checkServerSettings(array $settings, $fhirUrl, array $headers, $authType, bool $followRedirects): string
    {
        $errors = '';
        $metadataHeaders = $headers;
        if ($authType === 'cc' && trim((string) ($settings['cc_token_endpoint'] ?? '')) === '') {
            $errors .= "The OAuth2 token endpoint is empty: enter the URL client credentials are exchanged at for a token\n";
        } elseif ($authType === 'cc') {
            $authEndpoint = trim((string) $settings['cc_token_endpoint']);
            $clientId = $settings['cc_client_id'];
            $clientSecret = $settings['cc_client_secret'];

            // get the access token
            $params = array(
                'grant_type' => 'client_credentials'
            );
            $tokenHeaders = $headers;
            $tokenHeaders[] = 'Authorization: Basic ' . base64_encode($clientId . ':' . $clientSecret);

            try {
                // $authEndpoint is passed as both the URL and its own base, so
                // isWithinBase($authEndpoint, $authEndpoint) is trivially true here.
                // That is intentional: it still validates well-formedness (scheme
                // and host present, no dot-segment traversal, no stray credentials)
                // on a value an admin just typed, but it is not a containment
                // boundary check the way the other call sites use $baseOverride.
                $response = $this->httpPost($authEndpoint, $params, 'application/x-www-form-urlencoded', $tokenHeaders, $authEndpoint, $followRedirects);
                if ($response === false) {
                    // $http_response_header is populated inside httpPost()'s own scope, not
                    // here, so it is never available at this call site - do not promise a
                    // response body this diagnostic can never show.
                    $advice = $this->requestFailureAdvice();
                    $errors .= "Failed to get Authentication Token for fhir server at '" . $this->forDialog($authEndpoint) . "' - "
                        . ($advice !== '' ? ltrim($advice, ' -') : 'request failed or was refused') . "\n";
                } else {
                    // a false or unparseable response decodes to null, and array_key_exists(null)
                    // is a fatal TypeError on PHP 8
                    $responseJson = is_string($response) ? json_decode($response, true) : null;
                    if (!is_array($responseJson)) {
                        $errors .= "Failed to get Authentication Token for fhir server at '" . $this->forDialog($authEndpoint) . "' - no parseable response\n";
                    } else if (!array_key_exists('access_token', $responseJson)) {
                        $errors .= "Failed to get Authentication Token for fhir server at '" . $this->forDialog($authEndpoint) . "' - no access_token in the response: " . substr((string) json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), 0, 500) . "\n";
                    } else if (FhirRequestPolicy::bearerToken($responseJson['access_token']) === null) {
                        $errors .= "The Authentication Token from '" . $this->forDialog($authEndpoint) . "' can't be sent in a header (it must be printable ASCII text with no spaces)\n";
                    } else {
                        // (the metadata probe goes with the token, as lookups do: a server may refuse it without)
                        $metadataHeaders[] = 'Authorization: Bearer ' . FhirRequestPolicy::bearerToken($responseJson['access_token']);
                    }
                }
            } catch (\Exception $e) {
                $errors .= "Failed to get Authentication Token for fhir server at '" . $this->forDialog($authEndpoint) . "' got exception: " . $this->forDialog($e->getMessage()) . "\n";
            }
        }
        $metadata = $this->httpGet($fhirUrl . '/metadata', $metadataHeaders, $fhirUrl, $followRedirects);
        // (a 401/403 without the token that failed is the token error, already reported)
        $refusedForNoToken = $errors !== '' && $authType === 'cc' && in_array($this->lastHttpStatus, [401, 403], true);
        if ($metadata === FALSE && !$refusedForNoToken) {
            $errors = "Failed to get metadata for fhir server at '" . $this->forDialog($fhirUrl) . "'" . $this->requestFailureAdvice('/metadata') . "\n" . $errors;
        }
        return $errors;
    }


    /**
     * The OAuth2 error in the latest refused response's body (RFC 6749 5.2), as ": error - description",
     * or '' if there isn't one. From the remote server: the caller escapes it.
     */
    private function oauthError(): string
    {
        $body = $this->lastErrorBody !== null ? json_decode($this->lastErrorBody, true) : null;
        if (!is_array($body) || !isset($body['error']) || !is_string($body['error'])) {
            return '';
        }
        $description = isset($body['error_description']) && is_string($body['error_description']) ? ' - ' . $body['error_description'] : '';
        return ': ' . substr($body['error'] . $description, 0, 300);
    }

    /**
     * For a settings-check error: why the latest request failed and how to fix it (starting " - "),
     * if it was a redirect, a certificate or a refusal, else ''. $probeSuffix is the path the check
     * added to the configured URL (e.g. '/metadata'): it is taken off a redirect target, so the URL
     * shown is the one to enter. The target comes from the remote server, so it is escaped.
     */
    private function requestFailureAdvice(string $probeSuffix = ''): string
    {
        if ($this->lastCaBundleFailure) {
            return " - PHP's CA bundle on the REDCap server could not be loaded, so no certificate can be checked. Point"
                . ' curl.cainfo and openssl.cafile in php.ini at a CA bundle that exists' . $this->redcapBundleAdvice();
        }
        if ($this->lastTlsAfterRedirect) {
            return " - the server redirected the request, and the TLS certificate of the server it led to could not be"
                . ' verified. Check where the redirects lead: if that server is the right one, enter its URL here and fix its'
                . " certificate (a public certificate authority, or its certificate authority in PHP's CA bundle)";
        }
        if ($this->lastTlsFailure) {
            return " - the server's TLS certificate could not be verified (it may be self-signed, from an internal"
                . " certificate authority, expired, or for another host name). Give the server a certificate from a public"
                . " certificate authority, add its certificate authority to PHP's CA bundle (curl.cainfo / openssl.cafile),"
                . " or tick \"" . self::SKIP_TLS_SETTING_NAME . "\"" . $this->redcapBundleAdvice();
        }
        if ($this->lastHttpStatus === 407) {
            return " - the proxy refused the request (HTTP 407): check the proxy settings in REDCap's Control Center";
        }
        if ($this->lastHttpStatus !== null) {
            return ' - the server answered HTTP ' . $this->lastHttpStatus
                . ($this->lastHttpStatus === 401 || $this->lastHttpStatus === 403 || $this->oauthError() !== ''
                    ? ' (check the authentication settings)' : '')
                . $this->forDialog($this->oauthError());
        }
        if ($this->lastTimedOut) {
            return ' - no answer within ' . $this->getFhirTimeout() . ' seconds (the "FHIR request timeout")';
        }
        if ($this->lastRedirectIncomplete) {
            return " - the server's redirects could not be followed to the end (more than 10, to a URL that is not http"
                . " or https, or to a server that did not answer). Enter the URL they end at";
        }
        if ($this->lastRefusedRedirect === null) {
            return '';
        }
        $target = FhirRequestPolicy::withoutQuery($this->lastRefusedRedirect);
        $suffixAt = strlen($target) - strlen($probeSuffix);
        if ($probeSuffix !== '' && $suffixAt > 0 && substr($target, $suffixAt) === $probeSuffix) {
            $target = substr($target, 0, $suffixAt);
        }
        $advice = " - the server redirected the request" . ($target !== '' ? " to '" . $this->forDialog($target) . "'" : '');
        if ($this->lastRefusalByFallback) {
            return $advice . ", and redirects are never followed when PHP's curl extension is unavailable or can't"
                . " complete the request. Enter the URL it redirects to";
        }
        return $advice . ", and redirects are not followed. Enter the URL it redirects to (the better fix), or tick"
            . " \"Follow HTTP redirects from the terminology server\"";
    }

    /**
     * Text from a setting or a remote server, for a settings-check error. REDCap shows the error in
     * a plain-text alert, but sends it as text/html, so < and > are escaped (no markup can form
     * without them) and nothing else: a URL's & and ' still read as they are.
     */
    private function forDialog($text): string
    {
        return str_replace(['<', '>'], ['&lt;', '&gt;'], (string) $text);
    }

    /** The Online Designer's error when a lookup failed: only a server that didn't answer is worth a retry. */
    private function lookupFailureMessage(): string
    {
        if ($this->lastTokenFailed) {
            // (the token request's own failure, if it recorded one)
            if ($this->lastTimedOut) {
                return 'The token endpoint did not answer in time. Please try again shortly.';
            }
            if ($this->lastTlsFailure || $this->lastCaBundleFailure) {
                return self::TOKEN_FAILED_MESSAGE . " The token endpoint's TLS certificate could not be verified.";
            }
            if ($this->lastHttpStatus !== null) {
                return self::TOKEN_FAILED_MESSAGE . ' The token endpoint refused the request (HTTP ' . $this->lastHttpStatus . ').';
            }
            return self::TOKEN_FAILED_MESSAGE;
        }
        if ($this->lastTlsFailure || $this->lastCaBundleFailure) {
            return self::TLS_FAILURE_MESSAGE;
        }
        if (in_array($this->lastHttpStatus, [401, 403, 407], true)) {
            // (credentials or a proxy: only an administrator can fix those)
            return 'The terminology server refused the request (HTTP ' . $this->lastHttpStatus . '). An administrator needs to'
                . ' check the module settings.';
        }
        if ($this->lastHttpStatus !== null) {
            // (the server's answer about this request, e.g. 404 for a value set it doesn't have)
            return 'The terminology server could not answer the request (HTTP ' . $this->lastHttpStatus . ').';
        }
        if ($this->lastRedirectIncomplete) {
            return self::INCOMPLETE_REDIRECT_MESSAGE;
        }
        if ($this->lastRefusedRedirect !== null) {
            return self::REFUSED_REDIRECT_MESSAGE;
        }
        return self::NOT_RESPONDING_MESSAGE;
    }

    /**
     * return the name of the ontology service as it will be display on the service selection
     * drop down.
     */
    public function getProviderName()
    {
        return 'FHIR Ontologies';
    }


    /**
     * return the prefex used to denote ontologies provided by this provider.
     */
    public function getServicePrefix()
    {
        return 'FHIR';
    }

    public function getFhirServerUri()
    {
        $ontologyServer = $this->getSystemSetting('fhir_api_url');
        if ($ontologyServer) {
            $strlen = strlen($ontologyServer);
            if ('/' === $ontologyServer[$strlen - 1]) {
                // remove trailing /
                $ontologyServer = substr($ontologyServer, 0, $strlen - 1);
            }
        }
        return $ontologyServer;
    }

    public function hasSnomedSupport()
    {
        return $this->getSystemSetting('snomed_support');
    }

    public function hasLoincSupport()
    {
        return $this->getSystemSetting('loinc_support');
    }


    /**
     * Search API with a search term for a given ontology
     * Returns array of results with Notation as key and PrefLabel as value.
     */
    public function searchOntology($valueset_id, $search_term, $result_limit)
    {
        $fhir_server_uri = $this->getFhirServerUri();
        // Set 20 as default limit
        $result_limit = (is_numeric($result_limit) ? $result_limit : 20);

        // Fetched once and passed to both getSearchOptions() and getHideChoice()
        // below, rather than each independently calling getFieldAnnotation() -
        // in the (uncommon) slow path where $Proj doesn't match the requested
        // project, getFieldAnnotation() does a full getDataDictionary() reload,
        // and this field is searched on every autocomplete keystroke.
        $annotations = $this->getFieldAnnotation();
        $searchOptions = $this->getSearchOptions($annotations);
        $priorityCodes = $searchOptions['priority-codes'];

        $fetchLimit = $result_limit;
        if (!empty($priorityCodes)) {
            // Extra headroom so every listed priority code has a chance to appear
            // in the response before final truncation - mirrors
            // advanced_fhir_ontology_provider's priority-max-fetch, but sized
            // automatically from the priority list's own length rather than as
            // a second, separately-tunable option.
            $fetchLimit += count($priorityCodes);
        }

        // Build URL to call
        //  Base URL + “/ValueSet/$expand?identifier=VS_ID&filter=SEARCH_TERM”
        // need to escape the $expand in the url!
        $expandParams = array(
            'url' => $valueset_id,
            'count' => $fetchLimit
        );
        if (!$searchOptions['return-all']) {
            $expandParams['filter'] = $search_term;
        }
        $url = $fhir_server_uri . "/ValueSet/\$expand?" . http_build_query($expandParams);
        // Call the URL

        $fhirFailed = false;
        if ($this->isCircuitOpen()) {
            // Server has failed repeatedly - fail fast rather than tying up a web
            // server process on a request we already expect to time out.
            $json = false;
            $fhirFailed = true;
        }
        else {
            $json = $this->sendWithAuth(fn (array $headers) => $this->httpGet($url, $headers));
            if (!is_string($json)) {
                $json = false;
                $fhirFailed = true;
            }
        }
        // Parse the JSON into an array
        $list = is_string($json) ? json_decode($json, true) : null;
        $entries = array();
        if (is_array($list) && isset($list['expansion']['contains'])) {
            $expansion = $list['expansion'];
            // Loop through results
            $hideChoice = $this->getHideChoice($annotations);
            foreach ($expansion['contains'] as $this_item) {

                // code and system are not guaranteed present by FHIR
                $code = isset($this_item['code']) ? $this_item['code'] : '';
                $system = isset($this_item['system']) ? $this_item['system'] : '';
                if ('' === $code) {
                    // nothing storable without a code - skip rather than emitting "|system"
                    continue;
                }
                if (in_array($code, $hideChoice)){
                    // in hide choice list
                    continue;
                }
                $display = isset($this_item['display']) ? $this_item['display'] : $code;
                $entries[] = array('code' => $code, 'system' => $system, 'display' => $display);
            }
        }

        if (!empty($entries) && ($searchOptions['return-all'] || !empty($priorityCodes))) {
            $entries = $this->rankSearchEntries($entries, $search_term, $searchOptions);
        }

        // need to add the system as codes are not unique in SCT - ${CODE}|${SYSTEM}
        // is the default when no @FHIR-ONTOLOGY-OPTIONS code-template is set, exactly
        // matching this method's previous unconditional $code . "|" . $system.
        $codeTemplate = $searchOptions['code-template'] !== null ? $searchOptions['code-template'] : '${CODE}|${SYSTEM}';
        $results = array();
        foreach ($entries as $entry) {
            $this_value = str_replace(['${CODE}', '${SYSTEM}'], [$entry['code'], $entry['system']], $codeTemplate);
            $results[$this_value] = $entry['display'];
        }

        if (!$results && !$fhirFailed) {
            // no results found
            $return_no_result = $this->getSystemSetting('return_no_result');
            if ($return_no_result) {
                $no_result_label = $this->getSystemSetting('no_result_label');
                $no_result_code = $this->getSystemSetting('no_result_code');
                $results[$no_result_code] = $no_result_label;
            }
        }
        // Return array of results
        return array_slice($results, 0, $result_limit, true);
    }

    /**
     * Reorders $entries (each ['code'=>..., 'system'=>..., 'display'=>...])
     * per the field's @FHIR-ONTOLOGY-OPTIONS: priority-codes sorts first (in the
     * order listed, code only - not system, matching
     * advanced_fhir_ontology_provider's exact precedent), then, among the
     * rest, return-all's match-ranking (code/display case-insensitively
     * containing $search_term sorts before non-matches). Both keys use a
     * stable sort (array_multisort, guaranteed stable since PHP 8.0), so ties
     * keep their original relative (server-returned) order.
     *
     * Match-ranking is skipped when $search_term is empty (nothing to rank
     * by) - this only affects the match key, not priority ranking, so
     * priority-codes still works even if this method is ever called with an
     * empty term.
     */
    private function rankSearchEntries($entries, $search_term, $searchOptions)
    {
        $priorityCodes = $searchOptions['priority-codes'];
        $priorityCount = count($priorityCodes);
        $applyMatchRanking = $searchOptions['return-all'] && '' !== trim((string)$search_term);

        $priorityKeys = array();
        $matchKeys = array();
        foreach ($entries as $entry) {
            $priorityRank = array_search($entry['code'], $priorityCodes, true);
            $priorityKeys[] = ($priorityRank === false) ? $priorityCount : $priorityRank;

            if ($applyMatchRanking) {
                $isMatch = (false !== stripos($entry['code'], $search_term))
                    || (false !== stripos($entry['display'], $search_term));
                $matchKeys[] = $isMatch ? 0 : 1;
            } else {
                $matchKeys[] = 0;
            }
        }

        array_multisort($priorityKeys, SORT_ASC, $matchKeys, SORT_ASC, $entries);
        return $entries;
    }

    /**
     * Returns the field currently being searched's raw field_annotation string,
     * or null if there isn't one (or no field is being searched at all). Shared
     * by getHideChoice() and getSearchOptions() - both need "what does this
     * field's annotation say", just looking for different tags within it.
     */
    private function getFieldAnnotation()
    {
        // $Proj must be pulled in explicitly. Without this it is always null inside
        // the method, so the in-memory fast path below never runs and every single
        // keystroke falls through to a full getDataDictionary() call.
        global $Proj;

        if (!isset($_GET['field'])) {
            return null;
        }
        $field = $_GET['field'];
        $project_id = isset($_GET['pid']) ? $_GET['pid'] : null;

        if (($project_id === null || (isset($Proj->project_id) && (string)$Proj->project_id === (string)$project_id))
                && isset($Proj->metadata[$field])) {
            // field_annotation is NULL for un-annotated fields, which is the common
            // case - take the in-memory path on field presence, not on the annotation
            // existing, or every un-annotated field falls back to a full dictionary load.
            // $Proj->metadata stores this under 'misc' (the raw DB column name), unlike
            // getDataDictionary()'s array below, which normalises it to 'field_annotation'.
            return isset($Proj->metadata[$field]['misc'])
                ? $Proj->metadata[$field]['misc']
                : null;
        }
        if ($project_id !== null){
            $dd_array = \REDCap::getDataDictionary($project_id, 'array', false, array($field));
            return isset($dd_array[$field]['field_annotation'])
                ? $dd_array[$field]['field_annotation']
                : null;
        }
        return null;
    }

    /**
     * @param string|null|false $annotations Pass the field's already-fetched
     *   annotation (getFieldAnnotation()'s return value, including null for
     *   "no annotation") to skip re-fetching it - used by searchOntology(),
     *   which also needs it for getSearchOptions(). Omit (or pass false,
     *   which getFieldAnnotation() itself never returns) to have this method
     *   fetch it itself, as every direct caller other than searchOntology() does.
     */
    function getHideChoice($annotations = false)
    {
        $codesToHide = [];
        if ($annotations === false) {
            $annotations = $this->getFieldAnnotation();
        }
        if ($annotations) {
            // @HIDECHOICE is REDCap core's own built-in action tag (for hiding
            // options on real choice fields); this module repurposes the same
            // name for a text-type FHIR autocomplete field, which core's own
            // implementation never touches. Because it reuses a core tag name,
            // it can never be registered in the "@ Action Tags" popup (see
            // Design/action_tag_explain.php - a module tag colliding with a
            // built-in one is silently dropped, not shown). @FHIR-ONTOLOGY-HIDECHOICE
            // is a second, equivalent, non-colliding tag name that can be
            // registered there; both are recognized and merged so existing
            // fields using @HIDECHOICE keep working unchanged.
            foreach (['@HIDECHOICE', '@FHIR-ONTOLOGY-HIDECHOICE'] as $tagName) {
                $offset = 0;
                while (preg_match("/" . preg_quote($tagName, '/') . "='([^']*)'/", $annotations, $matches, PREG_OFFSET_CAPTURE, $offset) === 1) {
                    $listedCodesStr = $matches[1][0];
                    $listedCodes = explode(',', $listedCodesStr);
                    foreach ($listedCodes as $code) {
                        array_push($codesToHide, trim($code));
                    }
                    $offset = $matches[0][1] + strlen($matches[0][0]);
                }
            }
        }

        return $codesToHide;
    }

    /**
     * Parses @FHIR-ONTOLOGY-OPTIONS='...' from the current field's annotation into
     * ['return-all' => bool, 'code-template' => string|null, 'priority-codes' => string[]].
     *
     * Options are semicolon-separated, not comma-separated like @HIDECHOICE -
     * priority-codes needs its own comma-separated list of codes, and a plain
     * comma-separated option list would make "priority-codes=123,456" and
     * "return-all,priority-codes=123,456" ambiguous to split. Unrecognized
     * tokens (and unrecognized keys) are ignored, so a malformed tag degrades
     * to "no options applied" rather than an error, and a future option name
     * added here is forward-compatible with older deployments that don't
     * understand it yet.
     *
     * @param string|null|false $annotations Same optional pre-fetched-annotation
     *   parameter as getHideChoice() - see its docblock.
     */
    function getSearchOptions($annotations = false)
    {
        $options = ['return-all' => false, 'code-template' => null, 'priority-codes' => []];
        if ($annotations === false) {
            $annotations = $this->getFieldAnnotation();
        }
        if (!$annotations) {
            return $options;
        }
        $offset = 0;
        while (preg_match("/@FHIR-ONTOLOGY-OPTIONS='([^']*)'/", $annotations, $matches, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $this->applySearchOptionTokens($matches[1][0], $options);
            $offset = $matches[0][1] + strlen($matches[0][0]);
        }
        return $options;
    }

    private function applySearchOptionTokens($tokenString, array &$options)
    {
        foreach (explode(';', $tokenString) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if ($token === 'return-all') {
                $options['return-all'] = true;
                continue;
            }
            $eqPos = strpos($token, '=');
            if ($eqPos === false) {
                continue; // unrecognized bare token - ignored
            }
            $key = trim(substr($token, 0, $eqPos));
            $value = substr($token, $eqPos + 1);
            if ($key === 'code-template') {
                $options['code-template'] = $value;
            } else if ($key === 'priority-codes') {
                foreach (explode(',', $value) as $code) {
                    $trimmed = trim($code);
                    if ($trimmed !== '') {
                        $options['priority-codes'][] = $trimmed;
                    }
                }
            }
            // unrecognized key - ignored
        }
    }


    /**
     * Return a string which will be placed in the online designer for
     * selecting an ontology for the service.
     * When an ontology is selected it should make a javascript call to
     * update_ontology_selection($service, $category)
     *
     * The provider may include a javascript function
     * <service>_ontology_changed(service, category)
     * which will be called when the ontology selection is changed. This function
     * would update any UI elements is the service matches or clear the UI elemements
     * if they do not.
     */
    public function getOnlineDesignerSection()
    {

        // initializeJavascriptModuleObject() prints (does not return) a script
        // block that sets up window.<jsObjectName>.ajax(), which POSTs to the
        // framework's own module-ajax endpoint with CSRF/verification handled
        // internally - this replaces both the hand-rolled $.ajax() calls this
        // method used to make directly to FindValueSetService.php (a plain
        // module page, which is why framework 16's CSRF requirement had to be
        // solved by hand here previously) and that file entirely; the same
        // logic now lives in redcap_module_ajax() below, reached via the
        // 'find-valueset'/'get-valueset-info' actions declared in config.json's
        // auth-ajax-actions. Captured via output buffering so it can be
        // returned as part of this method's own HTML fragment rather than
        // printed immediately (out of order relative to the rest of the page).
        ob_start();
        $this->initializeJavascriptModuleObject();
        $moduleObjectScript = ob_get_clean();
        // Crosses into js/online-designer.js via the wrapper div's data-module-object
        // attribute below, not string-interpolated into a script body - see that
        // file's own docblock for why (it's a real file now, not a PHP template).
        $jsObjectNameAttr = \REDCap::escapeHtml($this->getJavascriptModuleObjectName());

        $loincSupport = $this->hasLoincSupport();
        $implicitSearchOptions = '';
        if ($this->hasSnomedSupport()){
            $implicitSearchOptions = $implicitSearchOptions .
                '<option value="refset">SnomedCT Refset</option>\n' .
                '<option value="isa">SnomedCT isa implicit valueset</option>\n';
        }
        if ($loincSupport === "ontoserver" || $loincSupport === "filter"){
            $implicitSearchOptions = $implicitSearchOptions .
                '<option value="loinc_answer">LOINC implicit answer set</option>';
        }

        $onlineDesignerHtml = <<<EOD
<script src="{$this->getUrl('js/online-designer.js')}"></script>
<div id="fhir_ontology_designer_app" data-module-object="{$jsObjectNameAttr}" style='margin:0 0 2px;'>
  <input type="hidden" id="fhir_selected_valueset" value="">
  <span id="fhir_selected_valueset_label" style="color:#888;">No ValueSet selected</span>
  <a id="fhir_valueset_change" class="ui-button ui-widget ui-corner-all" href="#">Change...</a>

  <div id="fhir_valueset_dialog" title="Select FHIR ValueSet">
    <div>
      <label for="fhir_valueset_search_type">Search for ValueSet using:</label><br>
      <select id='fhir_valueset_search_type' name='fhir_valueset_search_type' class='x-form-text x-form-field'>
        <option value=""> -- choose search criteria -- </option>
        <option value="name">ValueSet Name</option>
        <option value="codesystem">By CodeSystem(Title)</option>
        {$implicitSearchOptions}
      </select>
      <div class="ui-front">
        <input id="fhir_valueset_search" class="x-form-text x-form-field" size="40">
      </div>
    </div>

    <hr style="border:none;border-top:1px solid #bbb;margin:14px 0;">

    <div>
      <label for="fhir_value_set_url">Or enter a ValueSet URL directly:</label><br>
      <input id="fhir_value_set_url" class="x-form-text x-form-field" size="40" type="text">
    </div>

    <hr style="border:none;border-top:1px solid #bbb;margin:14px 0;">

    <div>
      <div>
	    <label for="fhirValueSet_url">URL:</label>
	    <span id="fhirValueSet_url"></span>
	   </div>
      <div>
	    <label for="fhirValueSet_name">Name:</label>
	    <span id="fhirValueSet_name"></span>
	   </div>
      <div>
	    <label for="fhirValueSet_version">Version:</label>
	    <span id="fhirValueSet_version"></span>
	   </div>
      <div>
	    <label for="fhirValueSet_status">Status:</label>
	    <span id="fhirValueSet_status"></span>
	   </div>
      <div>
	    <label for="fhirValueSet_expansion_count">Expansion Count:</label>
	    <span id="fhirValueSet_expansion_count"></span>
	   </div>
      <div id="fhir_ontology_recommendation" style="display:none;margin:10px 0;padding:8px;background:#f5f5f5;border-radius:4px;">
        <div id="fhir_ontology_recommendation_text" style="margin-bottom:6px;"></div>
        <code id="fhir_ontology_recommendation_tag" style="background:#fff;padding:2px 6px;border-radius:3px;"></code>
        <button type="button" id="fhir_ontology_recommendation_copy" class="ui-button ui-widget ui-corner-all">Copy</button>
        <span id="fhir_ontology_recommendation_copy_feedback" style="color:#888;margin-left:4px;"></span>
      </div>
      <div style="max-height:220px;overflow-y:auto;">
        <table class="table table-stripped">
			<thead>
			  <tr>
					<th class="col-sm-8">Display</th>
					<th class="col-sm-2">Code</th>
					<th class="col-sm-2">System</th>
			  </tr>
			</thead>
			<tbody id="fhirValueSet_contains">
			</tbody>
		 </table>
      </div>
    </div>

    <hr style="border:none;border-top:1px solid #bbb;margin:14px 0;">

    <div style="text-align:right;">
      <button type="button" id="fhir_valueset_apply" class="ui-button ui-widget ui-corner-all">Use this ValueSet</button>
      <button type="button" id="fhir_valueset_cancel" class="ui-button ui-widget ui-corner-all">Cancel</button>
    </div>
  </div>
</div>
EOD;
        return $moduleObjectScript . $onlineDesignerHtml;
    }


    public function getLabelForValue($category, $value)
    {
        return $value;
    }

    public function isValidValuesetQueryType($type)
    {
        $loincSupport = $this->hasLoincSupport();
        if ('name' === $type ||
            'codesystem' === $type ||
            (('refset' === $type || 'isa' === $type) && $this->hasSnomedSupport()) ||
            (('loinc_answer' === $type) && ('ontoserver' === $loincSupport || 'filter' == $loincSupport))) {
            return true;
        }
        return false;
    }

    public function findValueSet($type, $query)
    {
        $contentType = 'application/x-www-form-urlencoded';
        $snomedSupport = $this->hasSnomedSupport();
        $loincSupport = $this->hasLoincSupport();
        if ($type === 'name') {
            $method = "GET";
            $params = ['name' => $query, '_summary' => true, '_count' => 20];
            $url = "/ValueSet";
            $processFunction = function ($data) {
                $result = [];
                if (isset($data['entry'])) {
                    foreach ($data['entry'] as $this_entry) {
                        $result[] = ['label' => $this_entry['resource']['name'], 'value' => $this_entry['resource']['url']];
                    }
                }
                if (empty($result)) {
                    $result[] = ['label' => 'No matches found', 'value' => '__NMF__'];
                }

                return $result;
            };
        } elseif ($type === 'codesystem') {
            $method = "GET";
            $params = ['title' => $query, '_elements' => 'title,valueSet', '_count' => 20];
            $url = "/CodeSystem";
            $processFunction = function ($data) {
                $result = [];
                if (isset($data['entry'])) {
                    foreach ($data['entry'] as $this_entry) {
                        if (isset($this_entry['resource']['valueSet'])) {
                            $result[] = ['label' => $this_entry['resource']['title'], 'value' => $this_entry['resource']['valueSet']];
                        }
                    }
                }
                if (empty($result)) {
                    $result[] = ['label' => 'No matches found', 'value' => '__NMF__'];
                }

                return $result;
            };
        } elseif ($type === 'refset') {
            if (!$snomedSupport){
                return []; // snomed implicit valuesets not supported
            }
            $method = "GET";
            // $expand is a FHIR *operation*, not a plain resource search - its count
            // parameter is 'count', not the REST search modifier '_count'. Ontoserver
            // silently ignores an unrecognized parameter rather than rejecting the
            // request, so '_count' here had no effect at all (confirmed live: same
            // request with 'count' instead correctly limits the response).
            $params = ['filter' => $query, 'url' => 'http://snomed.info/sct?fhir_vs=refset', 'count' => 20];
            $url = '/ValueSet/$expand';
            $processFunction = function ($data) {
                $result = [];
                if (isset($data['expansion']) && isset($data['expansion']['contains'])) {
                    foreach ($data['expansion']['contains'] as $this_entry) {
                        $result[] = ['label' => $this_entry['display'], 'value' => 'http://snomed.info/sct?fhir_vs=refset/' . $this_entry['code']];
                    }
                }
                if (empty($result)) {
                    $result[] = ['label' => 'No matches found', 'value' => '__NMF__'];
                }

                return $result;
            };
        } elseif ($type === 'isa') {
            if (!$snomedSupport){
                return []; // snomed implicit valuesets not supported
            }
            $method = "GET";
            // 'count', not '_count' - see the 'refset' branch above for why.
            $params = ['filter' => $query, 'url' => 'http://snomed.info/sct?fhir_vs', 'count' => 20];
            $url = '/ValueSet/$expand';
            $processFunction = function ($data) {
                $result = [];
                if (isset($data['expansion']) && isset($data['expansion']['contains'])) {
                    foreach ($data['expansion']['contains'] as $this_entry) {
                        $result[] = ['label' => $this_entry['display'], 'value' => 'http://snomed.info/sct?fhir_vs=isa/' . $this_entry['code']];
                    }
                }
                if (empty($result)) {
                    $result[] = ['label' => 'No matches found', 'value' => '__NMF__'];
                }

                return $result;
            };
        } elseif ($type === 'loinc_answer') {
            if ('ontoserver' === $loincSupport){
                $method = "POST";
                $contentType = "application/json";
                $postData = [
                    "resourceType" => "Parameters",
                    "parameter" => [
                        ["name" => "filter", "valueString" => $query],
                        // 'count', not '_count' - see the 'refset' branch above for why.
                        ["name" => "count", "valueInteger" => 20],
                        ["name" => "valueSet",
                            "resource" => [
                                "resourceType" => "ValueSet",
                                "compose" => [
                                    "include" => [[
                                        "system" => "http://loinc.org",
                                        "filter" => [
                                            ["property" => "parent",
                                                "op" => "=",
                                                "value" => "LL"]
                                        ]
                                    ]]
                                ]
                            ]
                        ]
                    ]
                ];
                $postData = json_encode($postData, JSON_UNESCAPED_SLASHES);

                $url = '/ValueSet/$expand';
                $processFunction = function ($data) {
                    $result = [];
                    if (isset($data['expansion']) && isset($data['expansion']['contains'])) {
                        foreach ($data['expansion']['contains'] as $this_entry) {
                            $result[] = ['label' => $this_entry['display'], 'value' => 'http://loinc.org/vs/' . $this_entry['code']];
                        }
                    }
                    if (empty($result)) {
                        $result[] = ['label' => 'No matches found', 'value' => '__NMF__'];
                    }

                    return $result;
                };
            }
            elseif ('filter' === $loincSupport){
                $method = "GET";
                // 'count', not '_count' - see the 'refset' branch above for why. 100
                // rather than 20 because this sub-case still filters client-side for
                // LL-prefixed (answer-list) codes afterwards - see the loop below.
                $params = ['filter' => $query, 'url' => 'http://loinc.org/vs', 'count' => 100];
                $url = '/ValueSet/$expand';
                $processFunction = function ($data) {
                    $result = [];
                    if (isset($data['expansion']) && isset($data['expansion']['contains'])) {
                        foreach ($data['expansion']['contains'] as $this_entry) {
                            if (substr($this_entry['code'], 0, 2 ) === 'LL'){
                                $result[] = ['label' => $this_entry['display'], 'value' => 'http://loinc.org/vs/' . $this_entry['code']];
                            }
                            if (count($result) >= 20){
                                break;
                            }
                        }
                    }
                    if (empty($result)) {
                        $result[] = ['label' => 'No matches found', 'value' => '__NMF__'];
                    }
                    return $result;
                };
            }
            else {
                return []; // loinc not supported
            }
        } else {
            return ['error' => "Unknown search type $type"];
        }
        if ($this->isCircuitOpen()) {
            // Server has failed repeatedly - fail fast. Use the same ['error' => ...]
            // shape as the "unknown search type" case above, rather than an empty
            // array, so FindValueSetService.php can tell a genuine failure apart
            // from "no matches" instead of returning a misleadingly successful
            // empty result (see getValueSetInfo(), which does the equivalent with
            // a false return).
            return ['error' => $this->getSystemSetting('authentication_type') === 'cc'
                ? 'The terminology server or its token endpoint is not responding. Please try again shortly.'
                : self::NOT_RESPONDING_MESSAGE];
        }
        if ('GET' === $method) {
            $fullUrl = $this->getFhirServerUri() . $url . '?' . http_build_query($params);
            $result_json = $this->sendWithAuth(fn (array $headers) => $this->httpGet($fullUrl, $headers));
        } else {
            $fullUrl = $this->getFhirServerUri() . $url;
            $result_json = $this->sendWithAuth(fn (array $headers) => $this->httpPost($fullUrl, $postData, $contentType, $headers));
        }
        if (!is_string($result_json)) {
            return ['error' => $this->lookupFailureMessage()];
        }
        $result = $processFunction(json_decode($result_json, true));
        // Defensive cap, kept even now that every $expand call above sends the
        // correctly-named 'count' parameter (an earlier version of this method
        // sent '_count', the REST search-result modifier, which a $expand
        // *operation* silently ignores - confirmed live: a SNOMED CT "isa"
        // search for a common term, e.g. "neopl", returned 8,300+ matches with
        // '_count=20' but exactly 20 with 'count=20'). A server is still free
        // to ignore 'count' too, or a future edit could reintroduce the same
        // parameter-name mistake, so this stays as a second line of defense.
        // Every branch above already only ever intends ~20 (loinc_answer's
        // 'filter' sub-case already self-limits this way, inline) - the
        // Online Designer's autocomplete widget locks up the browser tab for
        // tens of seconds trying to render a dropdown that large, so this must
        // hold regardless of server behavior, not just be a request hint.
        return array_slice($result, 0, 20);
    }

    public function getValueSetInfo($valueSet)
    {
        $params = ["url" => $valueSet, "count" => 10];
        $fullUrl = $this->getFhirServerUri() . '/ValueSet/$expand?' . http_build_query($params);
        $this->resetRequestState(); // (so a breaker-open false isn't read as an earlier call's failure)
        if ($this->isCircuitOpen()) {
            // Server has failed repeatedly - fail fast. false tells the service
            // layer to emit a 502 rather than a misleading empty success.
            return false;
        }
        $response = $this->sendWithAuth(fn (array $headers) => $this->httpGet($fullUrl, $headers));
        return is_string($response) ? $response : false;
    }

    /**
     * Sends a lookup with the configured authentication, and counts its outcome for the circuit
     * breaker (a success, or a failure after close to the timeout - the lookup requests' time, a
     * retry's included; a failed token request counts on its own, in getAuthHeader(), and a slow
     * one that succeeded isn't charged to a fast refusal). When the terminology server answers 401 to a
     * client-credentials token from the session cache that it has accepted before - revoked, or
     * signed with a key it has rotated out - the token is dropped and the request sent once more
     * with a new one. A token it has never accepted isn't retried (a server that refuses every
     * token would otherwise cost a token request on every lookup), nor is a 403.
     *
     * @param callable(list<string>): (string|false) $send sends the request with these headers
     * @return string|false|null the body, false if the request failed, or null if no token
     *     could be obtained (nothing was sent: lastTokenFailed says why)
     */
    private function sendWithAuth(callable $send)
    {
        $authHeader = $this->getAuthHeader();
        if ($authHeader === false) {
            return null;
        }
        $startedAt = microtime(true);
        $result = $send($authHeader !== null ? ['User-Agent: Redcap', $authHeader] : ['User-Agent: Redcap']);
        $elapsed = microtime(true) - $startedAt;
        if ($result === false && $this->lastHttpStatus === 401 && $this->lastTokenFromCache && $this->lastTokenAccepted) {
            error_log('FhirOntologyAutocompleteExternalModule: the terminology server refused the cached access token - fetching a new one');
            $this->forgetClientCredentialsToken();
            $authHeader = $this->getAuthHeader();
            if ($authHeader === false) {
                return null;
            }
            $startedAt = microtime(true);
            $result = $send(['User-Agent: Redcap', (string) $authHeader]);
            $elapsed += microtime(true) - $startedAt;
        }
        if ($this->lastToken !== null && FhirRequestPolicy::tokenWasAccepted($result, $this->lastHttpStatus)) {
            // (the server took this token: a later 401 to it means it was revoked)
            $_SESSION['FHIR_ONTOLOGY_TOKEN_ACCEPTED'] = $this->lastToken;
        }
        if ($result === false) {
            $this->recordFhirFailureIfSlow($elapsed);
        } else {
            $this->recordFhirSuccess();
        }
        return $result;
    }


    /**
     * Maximum number of seconds allowed to connect to *and* fully complete a
     * request to the FHIR server. Applied as both curl's connect timeout and its
     * total-time timeout (see curlGetWithTotalTimeout()/curlPostWithTotalTimeout()),
     * so a server that accepts the connection and then stalls can no longer hold a
     * web server process open indefinitely - REDCap core's own http_get()/
     * http_post() helpers only ever set the connect timeout, confirmed by reading
     * Config/init_functions.php, which is why this module makes its own curl calls
     * instead of delegating to them. The circuit breaker (see isCircuitOpen()/
     * recordFhirFailureIfSlow()) remains useful on top of this for the stampede
     * case - repeated slow failures from an unhealthy server - rather than for
     * bounding any single call, which this timeout now does directly.
     */
    public function getFhirTimeout()
    {
        return FhirRequestPolicy::resolveTimeout($this->getSystemSetting('fhir_timeout'));
    }

    /**
     * Whether requests follow HTTP redirects: only if the admin ticked "Follow HTTP redirects
     * from the terminology server" (never saved = no), and never on the file_get_contents fallback.
     */
    public function getFollowRedirects(): bool
    {
        return FhirRequestPolicy::isTicked($this->getSystemSetting('fhir_follow_redirects'));
    }

    /**
     * Whether to skip TLS certificate checks: only if the admin ticked "Skip TLS certificate
     * checks for the terminology server and token endpoint" (never saved = check), or
     * validateSettings() is checking with that box ticked.
     */
    public function getSkipTlsVerify(): bool
    {
        return $this->skipTlsVerifyOverride ?? FhirRequestPolicy::isTicked($this->getSystemSetting('fhir_skip_tls_verify'));
    }

    /** Clears what the latest request recorded about why it failed. */
    private function resetRequestState(): void
    {
        $this->lastRefusedRedirect = null;
        $this->lastRefusalByFallback = false;
        $this->lastRedirectIncomplete = false;
        $this->lastTlsFailure = false;
        $this->lastCaBundleFailure = false;
        $this->lastTlsAfterRedirect = false;
        $this->lastRedcapBundleTried = false;
        $this->lastTimedOut = false;
        $this->lastHttpStatus = null;
        $this->lastErrorBody = null;
        $this->lastTokenFailed = false;
    }

    /**
     * Where the latest httpGet()/httpPost() was redirected to, if it refused to follow
     * ('' when the response named nowhere), else null.
     */
    public function getLastRefusedRedirect(): ?string
    {
        return $this->lastRefusedRedirect;
    }

    /**
     * Record and log a redirect that wasn't followed, as a failed request.
     *
     * @param mixed $target where the response pointed (curl's redirect_url, or the Location header)
     */
    private function refuseRedirect(string $fromUrl, $target, string $why, bool $byFallback = false): void
    {
        $this->lastRefusalByFallback = $byFallback;
        $target = is_string($target) ? FhirRequestPolicy::resolveLocation($target, $fromUrl) : null;
        $this->lastRefusedRedirect = ($target !== null && $target !== '') ? $this->urlForLogging($target) : '';
        error_log('FhirOntologyAutocompleteExternalModule: not following a redirect from ' . $this->requestForLogging($fromUrl)
            . ' to ' . ($this->lastRefusedRedirect !== '' ? json_encode(FhirRequestPolicy::withoutQuery($this->lastRefusedRedirect), JSON_UNESCAPED_SLASHES) : '(no Location)')
            . ' - ' . $why);
    }

    /**
     * True while the breaker is open, i.e. the FHIR server has failed repeatedly and
     * we should fail fast instead of dialing out again.
     *
     * Once the open window elapses a caller that observes it re-arms the window before
     * returning false, so that callers arriving behind it keep failing fast while it
     * probes the server.
     *
     * This is best-effort, not a guarantee. The read and the write are separate
     * round trips to the settings table with no lock between them, so two requests
     * arriving together at the window boundary can both observe the window as expired
     * and both probe. In practice that means normally one probe per window and
     * occasionally a few - which is sufficient, because the breaker exists to prevent
     * a stampede of every worker dialing a dead server, not to serialise probes.
     */
    public function isCircuitOpen()
    {
        $openUntil = $this->getSystemSetting('fhir_breaker_open_until');
        $now = time();
        if (FhirRequestPolicy::isOpen($openUntil, $now)) {
            return true;
        }
        if (FhirRequestPolicy::needsRearm($openUntil, $now)) {
            // Window elapsed. Re-arm before returning so callers behind this one keep
            // failing fast while it probes. recordFhirSuccess() clears both keys when
            // the probe succeeds, so the re-arm costs nothing on recovery.
            $this->setSystemSetting('fhir_breaker_open_until', $now + FhirRequestPolicy::BREAKER_OPEN_SECONDS);
        }
        return false;
    }

    /**
     * Counts a failure and opens the breaker once enough have accumulated.
     *
     * The increment is a read followed by a write with no lock between them, so
     * simultaneous failures can overwrite one another and the count can lag the
     * true number of failures. The effect is that the breaker may open after
     * slightly more than BREAKER_FAILURE_THRESHOLD failures rather than exactly
     * that many. It self-corrects as further failures arrive.
     */
    public function recordFhirFailure()
    {
        $failures = FhirRequestPolicy::nextFailureCount($this->getSystemSetting('fhir_breaker_failures'));
        $this->setSystemSetting('fhir_breaker_failures', $failures);
        if (FhirRequestPolicy::opensBreaker($failures)) {
            $this->setSystemSetting('fhir_breaker_open_until', time() + FhirRequestPolicy::BREAKER_OPEN_SECONDS);
        }
    }

    /**
     * A failure only indicates server health if the call actually hung. A fast
     * rejection (e.g. a malformed valueset url returning 4xx) must not trip the
     * breaker for every other project on the system.
     */
    public function recordFhirFailureIfSlow($elapsedSeconds)
    {
        if (FhirRequestPolicy::countsAsFailure($elapsedSeconds, $this->getFhirTimeout())) {
            $this->recordFhirFailure();
        }
    }

    public function recordFhirSuccess()
    {
        // only write when there is state to clear, so a healthy server costs no writes
        if ($this->getSystemSetting('fhir_breaker_failures')) {
            $this->setSystemSetting('fhir_breaker_failures', 0);
            $this->setSystemSetting('fhir_breaker_open_until', 0);
        }
    }


    /** A request URL for the log: no credentials, and no query, which can hold the search a user typed. */
    private function requestForLogging($url): string
    {
        return FhirRequestPolicy::withoutQuery($this->urlForLogging($url));
    }

    /**
     * Returns $url with any embedded userinfo (user:pass@) stripped, for safe
     * inclusion in log messages. Falls back to the original value if it cannot
     * be parsed as a URL.
     */
    private function urlForLogging($url)
    {
        if (!is_string($url) || '' === $url) {
            return (string)$url;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || (!isset($parts['user']) && !isset($parts['pass']))) {
            return $url;
        }
        $result = '';
        if (isset($parts['scheme'])) {
            $result .= $parts['scheme'] . '://';
        }
        if (isset($parts['host'])) {
            $result .= $parts['host'];
        }
        if (isset($parts['port'])) {
            $result .= ':' . $parts['port'];
        }
        if (isset($parts['path'])) {
            $result .= $parts['path'];
        }
        if (isset($parts['query'])) {
            $result .= '?' . $parts['query'];
        }
        return $result;
    }

    public function httpGet($fullUrl, $headers, $baseOverride = null, $followRedirectsOverride = null)
    {
        // $followRedirectsOverride: validateSettings() checks with the "Follow HTTP redirects"
        // value being submitted rather than the stored one, as $baseOverride does for the URL.
        $this->resetRequestState();
        $followRedirects = (null === $followRedirectsOverride) ? $this->getFollowRedirects() : (bool) $followRedirectsOverride;
        // getFhirServerUri() strips any trailing slash from the configured setting.
        // Callers validating a candidate URL that has not been saved yet (e.g.
        // validateSettings()) pass $baseOverride so the check runs against that
        // candidate rather than the already-persisted setting. Passing the same
        // value as both $fullUrl and $baseOverride validates well-formedness only
        // (scheme/host present, no dot-segment traversal, no stray credentials) -
        // it is not a containment boundary check, since isWithinBase(x, x) is
        // trivially true.
        $base = (null === $baseOverride) ? $this->getFhirServerUri() : $baseOverride;
        if (!FhirRequestPolicy::isWithinBase($fullUrl, $base)) {
            error_log('FhirOntologyAutocompleteExternalModule: httpGet refused URL outside configured FHIR server - url='
                . $this->requestForLogging($fullUrl) . ' base=' . $this->urlForLogging($base));
            return false;
        }
        $timeout = $this->getFhirTimeout();
        $skipTls = $this->getSkipTlsVerify();
        $curlResult = $this->curlGetWithTotalTimeout($fullUrl, $headers, $timeout, $followRedirects, $skipTls);
        if ($curlResult !== null) {
            return $curlResult;
        }
        // curl unavailable, or curl's own http_code was inconclusive (0) - REDCap
        // core's own http_get() falls through to file_get_contents in exactly the
        // same case, and its stream-context 'timeout' option is already a true
        // end-to-end limit (unlike curl's CONNECTTIMEOUT-only default), so no
        // further change is needed on this path.
        if (ini_get('allow_url_fopen')) {
            // Set http array for file_get_contents
            $headerText = '';
            foreach ($headers as $hvalue) {
                $headerText .= $hvalue . "\r\n";
            }
            // (never follows redirects, whatever fhir_follow_redirects says: the stream wrapper would
            // send the Authorization header on to wherever one points)
            $http_array = array('method' => 'GET', 'header' => $headerText, 'timeout' => $timeout, 'follow_location' => 0);
            // If using a proxy
            if ($this->usesProxy($fullUrl)) {
                $http_array['proxy'] = str_replace(array('http://', 'https://'), array('tcp://', 'tcp://'), $this->proxyHostname());
                $http_array['request_fulluri'] = true;
                if (PROXY_USERNAME_PASSWORD != '') {
                    $proxy_auth = "Proxy-Authorization: Basic " . base64_encode(PROXY_USERNAME_PASSWORD);
                    if (isset($http_array['header'])) {
                        $http_array['header'] .= $proxy_auth . "\r\n";
                    } else {
                        $http_array['header'] = $proxy_auth . "\r\n";
                    }
                }
            }
            [$content, $responseHeaders] = $this->fallbackRequest($fullUrl, $http_array, $skipTls);
            // (a redirect isn't followed - see above - so it's a failure, as curl's own 404/5xx are,
            // rather than an empty answer)
            if ($content !== false && FhirRequestPolicy::isRedirectResponse($responseHeaders)) {
                $this->refuseRedirect($fullUrl, FhirRequestPolicy::redirectLocation($responseHeaders),
                    'configure the URL it points to (the file_get_contents fallback, used when curl is unavailable or'
                    . ' cannot complete the request, never follows redirects)', true);
                $content = false;
            }
        } else {
            $content = false;
        }
        // Return the response
        return $content;
    }

    /**
     * Core's own http_get()/http_post() follow up to 10 redirects; this module does that only
     * when the admin ticks "Follow HTTP redirects from the terminology server". Otherwise a
     * redirect is refused (see curlResult()), so FhirRequestPolicy::isWithinBase() - checked
     * before the request - decides where every request goes.
     *
     * @param mixed $curl
     */
    private function setCurlRedirectOptions($curl, $followRedirects, bool $isPost = false): void
    {
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, (bool) $followRedirects);
        if ($followRedirects) {
            curl_setopt($curl, CURLOPT_AUTOREFERER, true);
            curl_setopt($curl, CURLOPT_MAXREDIRS, 10);
            // (http and https only - not ftp, which libcurl would otherwise follow too)
            curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            if ($isPost) {
                // (a POST stays a POST, body and all, on a 301 or 302, as browsers don't but a token request
                // needs; on a 303 libcurl makes it a GET, as HTTP says; 307 and 308 keep it anyway)
                curl_setopt($curl, CURLOPT_POSTREDIR, CURL_REDIR_POST_301 | CURL_REDIR_POST_302);
            }
        }
    }

    /**
     * TLS certificate checks: the peer and its host name, unless the admin ticked "Skip TLS
     * certificate checks for the terminology server and token endpoint". (REDCap core never checks.)
     *
     * @param mixed $curl
     */
    private function setCurlTlsOptions($curl, bool $skipTls): void
    {
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, !$skipTls);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, $skipTls ? 0 : 2);
    }

    /**
     * The file_get_contents fallback: never follows a redirect (follow_location 0, set by the
     * caller), checks the certificate unless skipped, and records a refusal (400 or above) with the
     * start of its body, as curl's does, or a certificate failure.
     *
     * @param array<string, mixed> $httpOptions
     * @return array{0: string|false, 1: list<string>} the body (false on failure) and the response's header lines
     */
    private function fallbackRequest(string $fullUrl, array $httpOptions, bool $skipTls): array
    {
        // (ignore_errors: a refusal's body comes back too, for its OAuth2 error)
        $context = [
            'http' => $httpOptions + ['ignore_errors' => true],
            'ssl' => ['verify_peer' => !$skipTls, 'verify_peer_name' => !$skipTls],
        ];
        $started = microtime(true);
        [$content, $responseHeaders, $warnings] = $this->streamRequest($fullUrl, $context);
        if ($content === false && !$skipTls && (FhirRequestPolicy::isCertificateWarning($warnings) || FhirRequestPolicy::isCaFileWarning($warnings))) {
            // (as curl's: once more with REDCap's CA bundle - see withRedcapCaBundleRetry(); the
            // fallback never follows a redirect, so the failure was on the first connection)
            $bundle = $this->redcapCaBundle();
            $timeLeft = FhirRequestPolicy::bundleRetryTimeLeft($bundle !== null, 0, $httpOptions['timeout'] ?? null,
                microtime(true) - $started);
            if ($bundle !== null && $timeLeft !== null) {
                $this->lastRedcapBundleTried = true;
                $context['ssl']['cafile'] = $bundle;
                if (is_finite($timeLeft)) {
                    $context['http']['timeout'] = $timeLeft;
                }
                $retry = $this->streamRequest($fullUrl, $context);
                // (failed again without an answer: the first attempt's certificate failure is the one
                // to report)
                if ($retry[0] !== false || $retry[1] !== []) {
                    [$content, $responseHeaders, $warnings] = $retry;
                    $this->noteRedcapBundleUsed($fullUrl);
                }
            }
        }
        $status = FhirRequestPolicy::responseStatus($responseHeaders);
        if ($status !== null && $status >= 400) {
            $this->lastHttpStatus = $status;
            $this->lastErrorBody = is_string($content) ? substr($content, 0, 2000) : null;
            error_log('FhirOntologyAutocompleteExternalModule: ' . $this->requestForLogging($fullUrl) . ' answered HTTP ' . $status);
            return [false, $responseHeaders];
        }
        if ($content === false) {
            if (FhirRequestPolicy::isCaFileWarning($warnings)) {
                // (this server's setup, not the remote certificate - as curl's errno 77)
                $this->lastCaBundleFailure = true;
                error_log('FhirOntologyAutocompleteExternalModule: PHP\'s CA bundle could not be loaded for ' . $this->requestForLogging($fullUrl)
                    . ' - check curl.cainfo / openssl.cafile in php.ini' . $this->redcapBundleAdvice());
            } elseif (FhirRequestPolicy::isCertificateWarning($warnings)) {
                $this->lastTlsFailure = true;
                error_log('FhirOntologyAutocompleteExternalModule: the TLS certificate of ' . $this->requestForLogging($fullUrl)
                    . ' could not be verified - see "' . self::SKIP_TLS_SETTING_NAME . '"' . $this->redcapBundleAdvice());
            }
        }
        return [$content, $responseHeaders];
    }

    /**
     * file_get_contents() with this stream context, and every warning it raised: a certificate
     * failure is an early one, before "Failed to open stream", so error_get_last() can't see it.
     * (A seam for tests.)
     *
     * @param array<string, array<string, mixed>> $context
     * @return array{0: string|false, 1: list<string>, 2: list<string>} the body, the response's header lines, the warnings
     */
    protected function streamRequest(string $fullUrl, array $context): array
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $content = file_get_contents($fullUrl, false, stream_context_create($context));
        } finally {
            restore_error_handler();
        }
        return [$content, $http_response_header ?? [], $warnings];
    }

    /**
     * What a curl helper returns for a finished request - see curlGetWithTotalTimeout()'s
     * docblock. A redirect that wasn't followed, a refusal (400 or above), a timeout and a
     * certificate that couldn't be verified are definite failures (false), recorded for
     * validateSettings() and the Online Designer, and logged.
     *
     * @param mixed $response
     * @param mixed $info curl_getinfo()'s array
     * @return string|false|null
     */
    private function curlResult($fullUrl, $response, $info, $followRedirects, int $errno = 0)
    {
        $status = is_array($info) && isset($info['http_code']) ? (int) $info['http_code'] : 0;
        if (FhirRequestPolicy::isRedirectStatus($status)) {
            if (!$followRedirects) {
                $this->refuseRedirect($fullUrl, $info['redirect_url'] ?? null,
                    'configure the URL it points to, or tick "Follow HTTP redirects from the terminology server"');
                return false;
            }
            // (still a redirect after following: more than 10, to a scheme other than http/https, or
            // somewhere curl couldn't reach)
            $this->lastRedirectIncomplete = true;
            error_log('FhirOntologyAutocompleteExternalModule: could not follow the redirects from ' . $this->requestForLogging($fullUrl)
                . ' to the end (more than 10, to a URL that is not http or https, or to a server that did not answer)');
            return false;
        }
        if ($status >= 400) {
            $this->lastHttpStatus = $status;
            $this->lastErrorBody = is_string($response) ? substr($response, 0, 2000) : null;
            error_log('FhirOntologyAutocompleteExternalModule: ' . $this->requestForLogging($fullUrl) . ' answered HTTP ' . $status);
            return false;
        }
        if ($status != 0) {
            return $response;
        }
        if (is_array($info) && (int) ($info['http_connectcode'] ?? 0) === 407) {
            // (the proxy wants credentials: the fallback would go through the same proxy)
            $this->lastHttpStatus = 407;
            error_log('FhirOntologyAutocompleteExternalModule: the proxy refused the request to ' . $this->requestForLogging($fullUrl) . ' (HTTP 407)');
            return false;
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            // (the timeout is the whole request's: not spent again on the fallback)
            $this->lastTimedOut = true;
            error_log('FhirOntologyAutocompleteExternalModule: no answer from ' . $this->requestForLogging($fullUrl) . ' within the timeout');
            return false;
        }
        if (FhirRequestPolicy::isCaBundleError($errno)) {
            // (this server's own setup, not the remote certificate: the fallback would use the same bundle)
            $this->lastCaBundleFailure = true;
            error_log('FhirOntologyAutocompleteExternalModule: PHP\'s CA bundle could not be loaded for ' . $this->requestForLogging($fullUrl)
                . ' - check curl.cainfo / openssl.cafile in php.ini' . $this->redcapBundleAdvice());
            return false;
        }
        if (FhirRequestPolicy::isCertificateError($errno)) {
            // (the fallback checks the certificate too, so it would only fail again)
            $this->lastTlsFailure = true;
            $this->lastTlsAfterRedirect = $followRedirects && is_array($info) && (int) ($info['redirect_count'] ?? 0) > 0;
            error_log('FhirOntologyAutocompleteExternalModule: the TLS certificate of ' . $this->requestForLogging($fullUrl)
                . ' could not be verified - see "' . self::SKIP_TLS_SETTING_NAME . '"' . $this->redcapBundleAdvice());
            return false;
        }
        if ($followRedirects && is_array($info) && (int) ($info['redirect_count'] ?? 0) > 0) {
            // (redirected, then the next server didn't answer: the fallback would only refuse the first redirect)
            $this->lastRedirectIncomplete = true;
            error_log('FhirOntologyAutocompleteExternalModule: could not follow the redirects from ' . $this->requestForLogging($fullUrl)
                . ' to the end (more than 10, to a URL that is not http or https, or to a server that did not answer)');
            return false;
        }
        return null;
    }

    /**
     * This module's own copy of REDCap core's http_get()'s curl path (see
     * Config/init_functions.php), kept intentionally close to its option set,
     * with two differences: CURLOPT_TIMEOUT, bounding the entire request rather
     * than just the connect phase; and redirects, which core always follows but
     * this follows only when the admin has ticked "Follow HTTP redirects from the
     * terminology server" (see setCurlRedirectOptions()). If REDCap core's own
     * curl handling changes, this module's copy does not follow it automatically
     * and would need updating to match.
     *
     * @return string|false|null Response body on success; false on a definite
     *   failure (a status of 400 or above, a redirect it was told not to follow,
     *   a timeout, or a certificate that couldn't be verified); null if curl is
     *   unavailable, or could not connect (http_code 0) - callers
     *   should fall back to something else in that case, matching core's own
     *   http_get()'s fallback to file_get_contents in exactly the same situation.
     */
    private function curlGetWithTotalTimeout($fullUrl, $headers, $timeout, $followRedirects = false, bool $skipTls = false)
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $attempt = function (?string $caFile, float $timeLeft) use ($fullUrl, $headers, $timeout, $followRedirects, $skipTls): array {
            return $this->curlGetAttempt($fullUrl, $headers, $timeout, $followRedirects, $skipTls, $caFile, $timeLeft);
        };
        [$response, $info, $errno] = $this->withRedcapCaBundleRetry($fullUrl, $attempt, $timeout, $skipTls);
        return $this->curlResult($fullUrl, $response, $info, $followRedirects, $errno);
    }

    /**
     * One curl GET for curlGetWithTotalTimeout(): with $caFile (REDCap's CA bundle) on a retry,
     * limited to $timeLeft seconds.
     *
     * @return array{0: mixed, 1: mixed, 2: int} curl_exec()'s answer, curl_getinfo(), curl_errno()
     */
    private function curlGetAttempt($fullUrl, $headers, $timeout, $followRedirects, bool $skipTls, ?string $caFile, float $timeLeft): array
    {
        $curl = curl_init();
        $this->setCurlRedirectOptions($curl, $followRedirects);
        $this->setCurlTlsOptions($curl, $skipTls);
        curl_setopt($curl, CURLOPT_VERBOSE, 0);
        curl_setopt($curl, CURLOPT_URL, $fullUrl);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_HTTPGET, true);
        if ($this->usesProxy($fullUrl)) {
            curl_setopt($curl, CURLOPT_PROXY, $this->proxyHostname());
            curl_setopt($curl, CURLOPT_PROXYUSERPWD, PROXY_USERNAME_PASSWORD);
        } else {
            // (REDCap's rule says direct: an empty proxy, so libcurl doesn't take one from the
            // http_proxy/https_proxy environment variables instead)
            curl_setopt($curl, CURLOPT_PROXY, '');
        }
        curl_setopt($curl, CURLOPT_FRESH_CONNECT, 1);
        if (is_numeric($timeout)) {
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $timeout);
            // The one addition over core's own http_get(): bounds the whole
            // request, not just the connect phase.
            curl_setopt($curl, CURLOPT_TIMEOUT, $timeout);
        }
        $this->setCurlRetryOptions($curl, $caFile, $timeLeft);
        if (!empty($headers) && is_array($headers)) {
            curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        }
        return $this->runCurl($curl);
    }

    public function httpPost($fullUrl, $postData, $contentType, $headers, $baseOverride = null, $followRedirectsOverride = null)
    {
        // $followRedirectsOverride: as httpGet()'s.
        $this->resetRequestState();
        $followRedirects = (null === $followRedirectsOverride) ? $this->getFollowRedirects() : (bool) $followRedirectsOverride;
        // The OAuth2 token endpoint is a different origin from the FHIR server by
        // design, so it is allowed on an exact match against its own setting.
        // Callers validating a candidate URL that has not been saved yet (e.g.
        // validateSettings()) pass $baseOverride so the check runs against that
        // candidate rather than the already-persisted settings. Passing the same
        // value as both $fullUrl and $baseOverride validates well-formedness only
        // (scheme/host present, no dot-segment traversal, no stray credentials) -
        // it is not a containment boundary check, since isWithinBase(x, x) is
        // trivially true.
        if (null !== $baseOverride) {
            $allowed = FhirRequestPolicy::isWithinBase($fullUrl, $baseOverride);
            $baseForLog = $baseOverride;
        } else {
            $tokenEndpoint = $this->getSystemSetting('cc_token_endpoint');
            $baseForLog = $this->getFhirServerUri();
            $allowed = ($tokenEndpoint && $fullUrl === $tokenEndpoint)
                || FhirRequestPolicy::isWithinBase($fullUrl, $baseForLog);
        }
        if (!$allowed) {
            error_log('FhirOntologyAutocompleteExternalModule: httpPost refused URL outside configured FHIR server - url='
                . $this->requestForLogging($fullUrl) . ' base=' . $this->urlForLogging($baseForLog));
            return false;
        }
        $timeout = $this->getFhirTimeout();
        $skipTls = $this->getSkipTlsVerify();
        $curlResult = $this->curlPostWithTotalTimeout($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects, $skipTls);
        if ($curlResult !== null) {
            return $curlResult;
        }
        // If params are given as an array, then convert to query string format, else leave as is
        if ($contentType == 'application/json') {
            // Send as JSON data
            $param_string = (is_array($postData)) ? json_encode($postData) : $postData;
        } elseif ($contentType == 'application/x-www-form-urlencoded') {
            // Send as Form encoded data
            $param_string = (is_array($postData)) ? http_build_query($postData, '', '&') : $postData;
        } else {
            // Send params as is (e.g., Soap XML string)
            $param_string = $postData;
        }
        if (ini_get('allow_url_fopen')) {
            // Set http array for file_get_contents
            // Set http array for file_get_contents
            $headerText = '';
            foreach ($headers as $hvalue) {
                $headerText .= $hvalue . "\r\n";
            }

            $http_array = array('method' => 'POST',
                'header' => "Content-type: $contentType" . "\r\n" . $headerText . "Content-Length: " . strlen($param_string) . "\r\n",
                'content' => $param_string,
                'timeout' => $timeout,
                // (never follows redirects, whatever fhir_follow_redirects says: the stream wrapper would
                // send the Authorization header on to wherever one points)
                'follow_location' => 0
            );
            // If using a proxy
            if ($this->usesProxy($fullUrl)) {
                $http_array['proxy'] = str_replace(array('http://', 'https://'), array('tcp://', 'tcp://'), $this->proxyHostname());
                $http_array['request_fulluri'] = true;
                if (PROXY_USERNAME_PASSWORD != '') {
                    $http_array['header'] .= "Proxy-Authorization: Basic " . base64_encode(PROXY_USERNAME_PASSWORD) . "\r\n";
                }
            }

            [$content, $responseHeaders] = $this->fallbackRequest($fullUrl, $http_array, $skipTls);
            // (a redirect isn't followed - see above - so it's a failure, as curl's own 404/5xx are,
            // rather than an empty answer)
            if ($content !== false && FhirRequestPolicy::isRedirectResponse($responseHeaders)) {
                $this->refuseRedirect($fullUrl, FhirRequestPolicy::redirectLocation($responseHeaders),
                    'configure the URL it points to (the file_get_contents fallback, used when curl is unavailable or'
                    . ' cannot complete the request, never follows redirects)', true);
                $content = false;
            }

            // Return the content
            if ($content !== false) {
                return $content;
            } // If no content, check the headers to see if it's hiding there (why? not sure, but it happens)
            else {
                if (empty($responseHeaders)) {
                    // (the connection failed: no response at all)
                    return false;
                }
                $content = implode("", $responseHeaders);
                //  If header is a true header, then return false, else return the content found in the header
                return (substr($content, 0, 5) == 'HTTP/') ? false : $content;
            }
        }
        return false;
    }

    /**
     * This module's own copy of REDCap core's http_post()'s curl path (see
     * Config/init_functions.php), kept intentionally close to its option set,
     * with three differences: CURLOPT_TIMEOUT and redirects (see
     * curlGetWithTotalTimeout()'s docblock - the same reasoning applies here), and building the final header
     * list once rather than in two passes. Core's own http_post() first sets
     * CURLOPT_HTTPHEADER for the content-type header (when not form-urlencoded),
     * then - if custom headers are also present - overwrites it entirely with
     * just those headers (curl_setopt() replaces, it does not merge), silently
     * dropping the content-type header in that case; this module's own httpPost()
     * used to work around exactly that by appending its own 'Content-type'
     * header onto $headers before calling core's http_post(). Building the list
     * once here removes the need for that workaround.
     *
     * @return string|false|null Same meaning as curlGetWithTotalTimeout()'s
     *   return value - see its docblock.
     */
    private function curlPostWithTotalTimeout($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects = false, bool $skipTls = false)
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $attempt = function (?string $caFile, float $timeLeft) use ($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects, $skipTls): array {
            return $this->curlPostAttempt($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects, $skipTls, $caFile, $timeLeft);
        };
        [$response, $info, $errno] = $this->withRedcapCaBundleRetry($fullUrl, $attempt, $timeout, $skipTls);
        return $this->curlResult($fullUrl, $response, $info, $followRedirects, $errno);
    }

    /**
     * One curl POST for curlPostWithTotalTimeout(): see curlGetAttempt().
     *
     * @return array{0: mixed, 1: mixed, 2: int} curl_exec()'s answer, curl_getinfo(), curl_errno()
     */
    private function curlPostAttempt($fullUrl, $postData, $contentType, $headers, $timeout, $followRedirects, bool $skipTls, ?string $caFile, float $timeLeft): array
    {
        if ($contentType == 'application/json') {
            $paramString = (is_array($postData)) ? json_encode($postData) : $postData;
        } elseif ($contentType == 'application/x-www-form-urlencoded') {
            $paramString = (is_array($postData)) ? http_build_query($postData, '', '&') : $postData;
        } else {
            $paramString = $postData;
        }
        $curl = curl_init();
        $this->setCurlTlsOptions($curl, $skipTls);
        curl_setopt($curl, CURLOPT_VERBOSE, 0);
        $this->setCurlRedirectOptions($curl, $followRedirects, true);
        curl_setopt($curl, CURLOPT_URL, $fullUrl);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        // (CURLOPT_POST, not a custom POST method, so libcurl can make a 303 a GET)
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $paramString);
        if ($this->usesProxy($fullUrl)) {
            curl_setopt($curl, CURLOPT_PROXY, $this->proxyHostname());
            curl_setopt($curl, CURLOPT_PROXYUSERPWD, PROXY_USERNAME_PASSWORD);
        } else {
            // (REDCap's rule says direct: an empty proxy, so libcurl doesn't take one from the
            // http_proxy/https_proxy environment variables instead)
            curl_setopt($curl, CURLOPT_PROXY, '');
        }
        curl_setopt($curl, CURLOPT_FRESH_CONNECT, 1);
        if (is_numeric($timeout)) {
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $timeout);
            curl_setopt($curl, CURLOPT_TIMEOUT, $timeout);
        }
        $this->setCurlRetryOptions($curl, $caFile, $timeLeft);
        $finalHeaders = ($contentType && $contentType !== 'application/x-www-form-urlencoded')
            ? ["Content-Type: $contentType", "Content-Length: " . strlen($paramString)]
            : [];
        if (!empty($headers) && is_array($headers)) {
            $finalHeaders = array_merge($finalHeaders, $headers);
        }
        if (!empty($finalHeaders)) {
            curl_setopt($curl, CURLOPT_HTTPHEADER, $finalHeaders);
        }
        return $this->runCurl($curl);
    }

    /**
     * curl_exec() and what curlResult() needs from it.
     *
     * @param mixed $curl
     * @return array{0: mixed, 1: mixed, 2: int} curl_exec()'s answer, curl_getinfo(), curl_errno()
     */
    private function runCurl($curl): array
    {
        $response = curl_exec($curl);
        $info = curl_getinfo($curl);
        if (is_array($info)) {
            // (a proxy's answer to an https CONNECT isn't the http_code, which stays 0)
            $info['http_connectcode'] = (int) curl_getinfo($curl, CURLINFO_HTTP_CONNECTCODE);
        }
        return [$response, $info, (int) curl_errno($curl)];
    }

    /**
     * A retry's options: REDCap's CA bundle, and the time the first attempt left (the _MS options
     * replace CONNECTTIMEOUT/TIMEOUT, set before this). Nothing on a first attempt.
     *
     * @param mixed $curl
     */
    private function setCurlRetryOptions($curl, ?string $caFile, float $timeLeft): void
    {
        if ($caFile === null) {
            return;
        }
        curl_setopt($curl, CURLOPT_CAINFO, $caFile);
        if (is_finite($timeLeft)) {
            $ms = max(1, (int) ceil($timeLeft * 1000));
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT_MS, $ms);
            curl_setopt($curl, CURLOPT_TIMEOUT_MS, $ms);
        }
    }

    /**
     * Runs $attempt (one curl request) and, when the web server's CA store couldn't verify the
     * certificate or couldn't be loaded, once more with REDCap's CA bundle - see
     * FhirRequestPolicy::bundleRetryTimeLeft() for when. The store is tried first so a terminology
     * server whose internal CA was added to it keeps working; REDCap's bundle is what core's own FHIR
     * client trusts when the Control Center "CA certificates" setting says so.
     *
     * @param callable(?string, float): array{0: mixed, 1: mixed, 2: int} $attempt
     * @return array{0: mixed, 1: mixed, 2: int}
     */
    private function withRedcapCaBundleRetry(string $fullUrl, callable $attempt, $timeout, bool $skipTls): array
    {
        $first = $attempt(null, INF);
        [, $info, $errno] = $first;
        $errnoFirst = $errno;
        if ($skipTls || (!FhirRequestPolicy::isCertificateError($errno) && !FhirRequestPolicy::isCaBundleError($errno))) {
            return $first;
        }
        $bundle = $this->redcapCaBundle();
        $timeLeft = FhirRequestPolicy::bundleRetryTimeLeft($bundle !== null,
            is_array($info) ? (int) ($info['redirect_count'] ?? 0) : 0, $timeout,
            is_array($info) ? (float) ($info['total_time'] ?? 0) : 0.0);
        if ($bundle === null || $timeLeft === null) {
            return $first;
        }
        $this->lastRedcapBundleTried = true;
        $second = $attempt($bundle, $timeLeft);
        $secondInfo = is_array($second[1]) ? $second[1] : [];
        // (the retry got past the certificate check REDCap's bundle was tried for: an answer, even an
        // error status, or a redirect followed)
        $verified = $second[2] === 0 || (int) ($secondInfo['http_code'] ?? 0) !== 0
            || (int) ($secondInfo['redirect_count'] ?? 0) > 0;
        if ($verified) {
            $this->noteRedcapBundleUsed($fullUrl);
            return $second;
        }
        if (FhirRequestPolicy::isCaBundleError($errnoFirst) && FhirRequestPolicy::isCertificateError($second[2])) {
            // (PHP's store couldn't be loaded, and with REDCap's bundle the certificate itself was
            // found untrusted: that is the failure to fix)
            return $second;
        }
        // (failed again, no further: the first attempt's failure is the one to report - the retry's may
        // be a timeout in what little time was left - and it isn't sent on to the fallback)
        return $first;
    }

    /**
     * REDCap's own CA bundle, if REDCap's Control Center "CA certificates" setting
     * (override_system_bundle_ca) says to use it and the file is there; else null. (A seam for tests.)
     */
    protected function redcapCaBundle(): ?string
    {
        if (!class_exists('\System') || !method_exists('\System', 'getConfigVals') || !defined('APP_PATH_DOCROOT')) {
            return null;
        }
        $config = \System::getConfigVals();
        if (!is_array($config) || (string) ($config['override_system_bundle_ca'] ?? '0') !== '1') {
            return null;
        }
        $path = APP_PATH_DOCROOT . 'Resources/misc/cacert.pem';
        return is_readable($path) ? $path : null;
    }

    /**
     * Logs, once a session for each host, that a certificate was verified only with REDCap's CA
     * bundle: autocomplete sends many lookups, and each would say the same.
     */
    private function noteRedcapBundleUsed(string $fullUrl): void
    {
        $host = strtolower((string) parse_url($fullUrl, PHP_URL_HOST));
        if (isset($_SESSION) && is_array($_SESSION)) {
            if (!empty($_SESSION[self::REDCAP_BUNDLE_SESSION_KEY][$host])) {
                return;
            }
            $_SESSION[self::REDCAP_BUNDLE_SESSION_KEY][$host] = true;
        }
        error_log('FhirOntologyAutocompleteExternalModule: the TLS certificate of ' . $this->requestForLogging($fullUrl)
            . " was verified with REDCap's CA bundle (Control Center, CA certificates): the web server's own CA store"
            . ' could not verify it');
    }

    /** The settings check's note, when REDCap's CA bundle was tried as well and failed too. */
    private function redcapBundleAdvice(): string
    {
        return $this->lastRedcapBundleTried
            ? ". REDCap's CA bundle (Control Center, CA certificates) was tried as well"
            : '';
    }

    /**
     * Whether a request goes through REDCap's proxy: core's own rule (shouldUseProxy(), REDCap
     * 17.6+, which honours "Use the configured proxy for same-host requests?") where there is one,
     * else the rule core's http_get() used before it: a proxy is set and the host isn't REDCap's.
     */
    private function usesProxy(string $fullUrl): bool
    {
        $coreRule = $this->coreProxyRule();
        if ($coreRule !== null) {
            return $this->proxyHostname() !== '' && (bool) $coreRule($fullUrl);
        }
        return !sameHostUrl($fullUrl) && $this->proxyHostname() !== '';
    }

    /** Core's shouldUseProxy(), if this REDCap has it. (A seam for tests.) */
    protected function coreProxyRule(): ?callable
    {
        return function_exists('shouldUseProxy') ? 'shouldUseProxy' : null;
    }

    /** REDCap's proxy (PROXY_HOSTNAME), '' when none. (A seam for tests.) */
    protected function proxyHostname(): string
    {
        return defined('PROXY_HOSTNAME') ? (string) PROXY_HOSTNAME : '';
    }


    /**
     * The Authorization header for a lookup: null when no authentication is configured, false when
     * a client-credentials token was needed and couldn't be had (then no lookup is sent: it would
     * only be refused, and lastTokenFailed says why).
     *
     * @return string|false|null
     */
    public function getAuthHeader()
    {
        $this->lastTokenFailed = false;
        $this->lastTokenFromCache = false;
        $this->lastTokenAccepted = false;
        $this->lastToken = null;
        $authType = $this->getSystemSetting('authentication_type');
        if ($authType === 'cc') {
            $authEndpoint = trim((string) $this->getSystemSetting('cc_token_endpoint'));
            $clientId = $this->getSystemSetting('cc_client_id');
            $clientSecret = $this->getSystemSetting('cc_client_secret');

            $startedAt = microtime(true);
            $authToken = $this->getClientCredentialsToken($authEndpoint, $clientId, $clientSecret);
            if ($authToken === false) {
                $this->lastTokenFailed = true;
                // (a token endpoint that hangs holds up every lookup as a hanging server does)
                $this->recordFhirFailureIfSlow(microtime(true) - $startedAt);
                return false;
            }
            $this->lastToken = (string) $authToken;
            return 'Authorization: Bearer ' . $authToken;
        }
        elseif ($authType === 'basic') {
            $userId = $this->getSystemSetting('basic_user_id');
            $userPassword = $this->getSystemSetting('basic_user_password');
            return 'Authorization: Basic ' . base64_encode($userId . ':' . $userPassword);
        }
        return null;
    }

    public function getClientCredentialsToken($tokenEndpoint, $clientId, $clientSecret)
    {
        $now = time();
        if (array_key_exists('FHIR_ONTOLOGY_TOKEN_EXPIRES', $_SESSION) &&
            array_key_exists('FHIR_ONTOLOGY_TOKEN', $_SESSION)) {
            $expire = $_SESSION['FHIR_ONTOLOGY_TOKEN_EXPIRES'];
            if ($now < $expire) {
                // not expired - and still a token that can go in a header (one cached before that
                // check came in is fetched again)
                $cached = FhirRequestPolicy::bearerToken($_SESSION['FHIR_ONTOLOGY_TOKEN']);
                if ($cached !== null) {
                    $this->lastTokenFromCache = true;
                    $this->lastTokenAccepted = ($_SESSION['FHIR_ONTOLOGY_TOKEN_ACCEPTED'] ?? null) === $cached;
                    return $cached;
                }
            }
        }

        // get the access token
        $params = array(
            'grant_type' => 'client_credentials'
        );
        $headers = ['User-Agent: Redcap',
            'Authorization: Basic ' . base64_encode($clientId . ':' . $clientSecret)];

        $clear = true;
        try {
            $response = $this->httpPost($tokenEndpoint, $params, 'application/x-www-form-urlencoded', $headers);
            // a false or unparseable response decodes to null, and array_key_exists(null)
            // is a fatal TypeError on PHP 8
            $responseJson = is_string($response) ? json_decode($response, true) : null;
            if ($response === false && $this->lastHttpStatus !== null) {
                error_log("Failed to negotiate auth token : " . $this->requestForLogging($tokenEndpoint) . " answered HTTP " . $this->lastHttpStatus
                    . ($this->oauthError() !== '' ? ': ' . json_encode(substr($this->oauthError(), 2), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) : ''));
            } elseif (!is_array($responseJson)) {
                error_log("Failed to negotiate auth token : no parseable response from " . $this->urlForLogging($tokenEndpoint));
            } elseif (array_key_exists('access_token', $responseJson)) {
                // (it goes into an Authorization header: never one that could inject headers)
                $token = FhirRequestPolicy::bearerToken($responseJson['access_token']);
                if ($token === null) {
                    error_log("Failed to negotiate auth token : the access_token from " . $this->urlForLogging($tokenEndpoint) . " can't be sent in a header");
                } else {
                    $clear = false;
                    $_SESSION['FHIR_ONTOLOGY_TOKEN'] = $token;
                    // expires_in is SECONDS (RFC 6749) and $now is seconds - the previous
                    // * 1000 cached a 3600s token for roughly 41 days. Renew early by
                    // margin = min(60, floor(lifetime / 2)): a minute early for normal
                    // lifetimes, halfway through for very short ones, and never an expiry
                    // beyond the real one.
                    $lifetime = array_key_exists('expires_in', $responseJson)
                        ? (int)$responseJson['expires_in']
                        : 3600;
                    if ($lifetime < 1) {
                        $lifetime = 1;
                    }
                    $margin = (int)min(60, floor($lifetime / 2));
                    $_SESSION['FHIR_ONTOLOGY_TOKEN_EXPIRES'] = $now + $lifetime - $margin;
                }
            } elseif (array_key_exists('error', $responseJson)) {
                error_log("Failed to negotiate auth token : " . json_encode($responseJson['error'], JSON_INVALID_UTF8_SUBSTITUTE) . " - " . json_encode($responseJson['error_description'] ?? '', JSON_INVALID_UTF8_SUBSTITUTE));
            } else {
                error_log("Failed to negotiate auth token : no access_token in " . substr((string) json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE), 0, 500));
            }
        } catch (\Exception $e) {
            $error_code = $e->getCode();
            $error_message = $e->getMessage();
            error_log("Failed to negotiate auth token : {$error_code} - {$error_message}");
        }
        if ($clear) {
            $this->forgetClientCredentialsToken();
            return false;
        }
        return $_SESSION['FHIR_ONTOLOGY_TOKEN'];
    }

    /** Drops the cached client-credentials token, so the next lookup fetches a new one. */
    private function forgetClientCredentialsToken(): void
    {
        unset($_SESSION['FHIR_ONTOLOGY_TOKEN_EXPIRES'], $_SESSION['FHIR_ONTOLOGY_TOKEN'], $_SESSION['FHIR_ONTOLOGY_TOKEN_ACCEPTED']);
    }
}

