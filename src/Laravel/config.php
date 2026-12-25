<?php
/*
 * Ecom Manager — Laravel settings. Put the key in .env, never in code:
 *
 *   ECOM_MANAGER_API_KEY=your-server-api-key
 */
return array(
	// Ecom Manager → Install → Server API key. Secret: server only.
	'api_key'             => env( 'ECOM_MANAGER_API_KEY', '' ),
	'url'                 => env( 'ECOM_MANAGER_URL', 'https://cloud.ecomanager.pro' ),

	// Add the visitor middleware to the "web" group by itself.
	'auto_middleware'     => env( 'ECOM_MANAGER_AUTO_MIDDLEWARE', true ),

	// Send a page view for each HTML page (after the response; never slows the page).
	'track_page_views'    => env( 'ECOM_MANAGER_PAGE_VIEWS', true ),

	// e.g. ".myshop.com" to share the ids between www and shop sub-domains.
	'cookie_domain'       => env( 'ECOM_MANAGER_COOKIE_DOMAIN', '' ),

	// Visitor IP from Cloudflare / load balancer headers.
	'trust_proxy_headers' => env( 'ECOM_MANAGER_TRUST_PROXY', true ),

	// While testing: orders / events show in Ecom Manager → Integration → Test log,
	// never as real orders (no call, SMS, courier or ad event). Remove to go live.
	'test_mode'           => env( 'ECOM_MANAGER_TEST_MODE', false ),

	'currency'            => 'BDT',
	'timeout'             => 8,
	'event_timeout'       => 3,
);
