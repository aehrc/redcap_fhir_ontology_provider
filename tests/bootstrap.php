<?php

// $_SESSION isn't initialized under the CLI SAPI PHPUnit runs under - the module's
// OAuth2 token caching reads/writes it directly.
$_SESSION = $_SESSION ?? [];

require_once __DIR__ . '/support/RedcapClassFakes.php';
require_once __DIR__ . '/support/FakeHttpTransport.php';
require_once __DIR__ . '/../FhirRequestPolicy.php';
require_once __DIR__ . '/../FhirOntologyAutocompleteExternalModule.php';

// REDCap defines these; the module reads PROXY_USERNAME_PASSWORD when a request goes through the proxy.
if (!defined('PROXY_USERNAME_PASSWORD')) {
    define('PROXY_USERNAME_PASSWORD', 'proxyuser:proxypass');
}
