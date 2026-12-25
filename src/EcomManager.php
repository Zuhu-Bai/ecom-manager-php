<?php
/**
 * Ecom Manager — PHP SDK (one file, no dependencies).
 *
 * Works on any PHP site: plain PHP, CodeIgniter, CakePHP, Yii, Symfony, Laravel
 * (see the Laravel integration in this package), custom frameworks.
 *
 *   require 'EcomManager.php';
 *   $ecom = \EcomManager\Sdk\Client::fromEnv()->start();   // top of every page
 *   ...
 *   $res = $ecom->order([...]);                            // when an order is placed
 *
 * What it does for you:
 *   - keeps the ad click ids first-party on YOUR domain: _fbc from fbclid, _fbp
 *     when the Meta pixel has not set one, ttclid, gclid, a visitor id and UTMs;
 *   - sends every order from your server with the customer's IP and browser,
 *     so Meta / TikTok / GA4 get a high match quality without the browser pixel;
 *   - optional page views, sent after the page has gone out (never slows it).
 *
 * Your API key is secret: keep it on the server (env var), never in HTML or JS.
 *
 * Requires PHP 7.4+ and the cURL extension (falls back to streams without it).
 */

namespace EcomManager\Sdk;

final class Client {

	public const VERSION = '1.1.0';

	public const DEFAULT_URL = 'https://cloud.ecomanager.pro';

	private const EVENTS = array(
		'pageview'          => 'pageview',
		'page_view'         => 'pageview',
		'view_content'      => 'view_content',
		'viewcontent'       => 'view_content',
		'view_item'         => 'view_content',
		'add_to_cart'       => 'add_to_cart',
		'addtocart'         => 'add_to_cart',
		'initiate_checkout' => 'initiate_checkout',
		'initiatecheckout'  => 'initiate_checkout',
		'begin_checkout'    => 'initiate_checkout',
		'lead'              => 'lead',
		'generate_lead'     => 'lead',
		'submit_form'       => 'lead',
		'submitform'        => 'lead',
		'search'            => 'search',
		'view_cart'         => 'view_cart',
		'viewcart'          => 'view_cart',
		'add_payment_info'  => 'add_payment_info',
		'addpaymentinfo'    => 'add_payment_info',
		'add_to_wishlist'   => 'add_to_wishlist',
		'addtowishlist'     => 'add_to_wishlist',
	);

	/** A sale is counted from order(), never from an event. */
	private const SALES = array( 'purchase', 'completepayment', 'placeanorder' );

	private const BOTS = '/bot|crawl|spider|slurp|facebookexternalhit|facebookcatalog|preview|headless|lighthouse|pingdom|uptime|monitor|curl\/|wget|python|java\/|go-http|okhttp|axios|node-fetch|scrapy|phantom|selenium/i';

	/** @var string */
	private $apiKey;
	/** @var string */
	private $url;
	/** @var array<string,mixed> */
	private $opt;

	/** @var array<string,string> request facts */
	private $server = array();
	/** @var array<string,string> */
	private $query = array();
	/** @var array<string,string> */
	private $cookies = array();
	/** @var array<string,array{0:string,1:int,2:bool}> cookies to send: name => [value, max-age, httpOnly] */
	private $set = array();
	/** @var bool */
	private $captured = false;
	/** @var array<int,array{0:string,1:array}> sends waiting for the end of the request */
	private $later = array();
	/** @var bool */
	private $shutdownHooked = false;

	/**
	 * @param string              $apiKey Your site's API key (Ecom Manager → Install → Server API key).
	 * @param array<string,mixed> $options {
	 *     url              Cloud address. Default https://cloud.ecomanager.pro.
	 *     timeout          Seconds for an order call (default 8).
	 *     event_timeout    Seconds for an event call (default 3).
	 *     track_page_views Send a page view for each HTML page (default true).
	 *     cookie_domain    e.g. ".myshop.com" to share ids across sub-domains (default: this host).
	 *     currency         Default currency (default BDT).
	 *     trust_proxy_headers  Read the visitor IP from CF-Connecting-IP / X-Forwarded-For (default true;
	 *                      set false if your server is reached directly and nobody should set those).
	 *     test_mode        true while testing: orders and events are checked and shown in Ecom Manager →
	 *                      Integration → Test log, never saved as real orders (no call, SMS, courier or ad event).
	 * }
	 */
	public function __construct( string $apiKey, array $options = array() ) {
		$this->apiKey = trim( $apiKey );
		$this->url    = rtrim( (string) ( $options['url'] ?? self::DEFAULT_URL ), '/' );
		$this->opt    = $options + array(
			'timeout'             => 8,
			'event_timeout'       => 3,
			'track_page_views'    => true,
			'cookie_domain'       => '',
			'currency'            => 'BDT',
			'trust_proxy_headers' => true,
			'test_mode'           => false,
		);
	}

	/** Build from ECOM_MANAGER_API_KEY (and optional ECOM_MANAGER_URL, ECOM_MANAGER_TEST_MODE). */
	public static function fromEnv( array $options = array() ): self {
		$key = (string) ( getenv( 'ECOM_MANAGER_API_KEY' ) ?: ( $_ENV['ECOM_MANAGER_API_KEY'] ?? ( $_SERVER['ECOM_MANAGER_API_KEY'] ?? '' ) ) );
		$url = (string) ( getenv( 'ECOM_MANAGER_URL' ) ?: ( $_ENV['ECOM_MANAGER_URL'] ?? '' ) );
		if ( '' !== $url && ! isset( $options['url'] ) ) {
			$options['url'] = $url;
		}
		if ( ! isset( $options['test_mode'] ) ) {
			$options['test_mode'] = self::truthy( (string) ( getenv( 'ECOM_MANAGER_TEST_MODE' ) ?: ( $_ENV['ECOM_MANAGER_TEST_MODE'] ?? '' ) ) );
		}
		return new self( $key, $options );
	}

	/** "true", "1", "yes", "on" → true. */
	public static function truthy( string $v ): bool {
		return in_array( strtolower( trim( $v ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/** Is test mode on? */
	public function testMode(): bool {
		return (bool) $this->opt['test_mode'];
	}

	/* ================================================================ request */

	/**
	 * Read the current request (superglobals by default; frameworks pass their own)
	 * and work out which first-party cookies to set.
	 *
	 * @param array<string,mixed>|null $server  $_SERVER-like array.
	 * @param array<string,mixed>|null $query   Query string values.
	 * @param array<string,mixed>|null $cookies Request cookies.
	 */
	public function capture( ?array $server = null, ?array $query = null, ?array $cookies = null ): self {
		$this->server   = self::strings( null === $server ? $_SERVER : $server );
		$this->query    = self::strings( null === $query ? $_GET : $query );
		$this->cookies  = self::strings( null === $cookies ? $_COOKIE : $cookies );
		$this->set      = array();
		$this->captured = true;

		$ms      = (string) (int) round( microtime( true ) * 1000 );
		$fbclid  = self::clean( $this->query['fbclid'] ?? '', 500 );
		$fbc     = $this->cookies['_fbc'] ?? '';
		if ( '' !== $fbclid && substr( $fbc, - strlen( $fbclid ) ) !== $fbclid ) {
			$this->remember( '_fbc', 'fb.1.' . $ms . '.' . $fbclid, 90, false );
		}
		if ( '' === ( $this->cookies['_fbp'] ?? '' ) ) {
			$this->remember( '_fbp', 'fb.1.' . $ms . '.' . random_int( 1000000000, 2147483647 ), 90, false );
		}
		if ( '' === ( $this->cookies['ecom_vid'] ?? '' ) ) {
			$this->remember( 'ecom_vid', self::uuid(), 365, true );
		}
		foreach ( array( 'ttclid' => 30, 'gclid' => 90, 'gbraid' => 90, 'wbraid' => 90 ) as $k => $days ) {
			$v = self::clean( $this->query[ $k ] ?? '', 300 );
			if ( '' !== $v ) {
				$this->remember( 'ecom_' . $k, $v, $days, true );
			}
		}
		$utm = array();
		foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign' ) as $k ) {
			$utm[] = str_replace( '|', ' ', self::clean( $this->query[ $k ] ?? '', 160 ) );
		}
		if ( '' !== implode( '', $utm ) ) {
			$this->remember( 'ecom_utm', implode( '|', $utm ), 30, true );
		}
		return $this;
	}

	/**
	 * One line for plain PHP pages: read the request, set the cookies, and (for a
	 * normal page load) send a page view after the page is delivered. Call it
	 * before any output.
	 */
	public function start(): self {
		$this->capture();
		$this->sendCookies();
		if ( $this->isPageLoad() ) {
			$this->pageViewLater();
		}
		return $this;
	}

	/**
	 * Cookies to put on the response: name => [value, max-age seconds, httpOnly].
	 * _fbp / _fbc stay readable by the Meta pixel (not httpOnly).
	 *
	 * @return array<string,array{0:string,1:int,2:bool}>
	 */
	public function cookiesToSet(): array {
		return $this->set;
	}

	/** Cookie domain, secure flag and path for frameworks that set cookies themselves. */
	public function cookieOptions(): array {
		return array(
			'domain'   => (string) $this->opt['cookie_domain'],
			'secure'   => $this->isHttps(),
			'path'     => '/',
			'samesite' => 'Lax',
		);
	}

	/** setcookie() for each cookie (plain PHP). Must run before output. */
	public function sendCookies(): void {
		if ( headers_sent() ) {
			return;
		}
		$o = $this->cookieOptions();
		foreach ( $this->set as $name => $c ) {
			setcookie(
				$name,
				$c[0],
				array(
					'expires'  => time() + $c[1],
					'path'     => '/',
					'domain'   => $o['domain'],
					'secure'   => $o['secure'],
					'httponly' => $c[2],
					'samesite' => 'Lax',
				)
			);
		}
	}

	/** True for a normal browser page load (GET, wants HTML, not a bot, not a prefetch, not AJAX). */
	public function isPageLoad(): bool {
		$s = $this->server;
		if ( 'GET' !== strtoupper( $s['REQUEST_METHOD'] ?? 'GET' ) ) {
			return false;
		}
		if ( false === stripos( $s['HTTP_ACCEPT'] ?? '', 'text/html' ) ) {
			return false;
		}
		if ( 'xmlhttprequest' === strtolower( $s['HTTP_X_REQUESTED_WITH'] ?? '' ) ) {
			return false;
		}
		// Browsers say what a request is for: only a real page navigation counts.
		$dest = strtolower( $s['HTTP_SEC_FETCH_DEST'] ?? '' );
		$mode = strtolower( $s['HTTP_SEC_FETCH_MODE'] ?? '' );
		if ( ( '' !== $dest && 'document' !== $dest ) || ( '' !== $mode && 'navigate' !== $mode ) ) {
			return false;
		}
		$purpose = strtolower( ( $s['HTTP_PURPOSE'] ?? '' ) . ( $s['HTTP_SEC_PURPOSE'] ?? '' ) . ( $s['HTTP_X_MOZ'] ?? '' ) );
		if ( false !== strpos( $purpose, 'prefetch' ) || false !== strpos( $purpose, 'prerender' ) ) {
			return false;
		}
		$ua = $s['HTTP_USER_AGENT'] ?? '';
		return '' !== $ua && ! preg_match( self::BOTS, $ua );
	}

	/**
	 * Everything the platforms use to match the visitor, from this request: IP,
	 * browser, fbp / fbc, ttclid / ttp, gclid, visitor id, page, UTMs.
	 *
	 * @return array<string,string>
	 */
	public function context(): array {
		if ( ! $this->captured ) {
			$this->capture();
		}
		$c   = function ( string $name ): string {
			return isset( $this->set[ $name ] ) ? $this->set[ $name ][0] : (string) ( $this->cookies[ $name ] ?? '' );
		};
		$utm = explode( '|', $c( 'ecom_utm' ) . '||' );
		$out = array(
			'client_ip'    => $this->clientIp(),
			'user_agent'   => self::clean( $this->server['HTTP_USER_AGENT'] ?? '', 255 ),
			'fbp'          => $c( '_fbp' ),
			'fbc'          => $c( '_fbc' ),
			'ttclid'       => $c( 'ecom_ttclid' ),
			'ttp'          => $c( '_ttp' ),
			'gclid'        => $c( 'ecom_gclid' ),
			'gbraid'       => $c( 'ecom_gbraid' ),
			'wbraid'       => $c( 'ecom_wbraid' ),
			// Google tag cookies (raw): GA4 from our server joins the browser's own GA visitor + session.
			'ga'           => self::clean( $c( '_ga' ), 80 ),
			'ga_sid'       => self::clean( $this->gaSession(), 200 ),
			'visitor_id'   => $c( 'ecom_vid' ),
			'page_url'     => $this->currentUrl(),
			'utm_source'   => $utm[0],
			'utm_medium'   => $utm[1],
			'utm_campaign' => $utm[2],
		);
		return array_filter( $out, static function ( $v ) { return '' !== $v; } );
	}

	/** The GA4 session cookie's raw value (the first _ga_<id> one), '' when none. */
	private function gaSession(): string {
		foreach ( $this->cookies as $n => $v ) {
			if ( 1 === preg_match( '/^_ga_[A-Z0-9]{4,20}$/', (string) $n ) ) {
				return (string) $v;
			}
		}
		return '';
	}

	/** Visitor IP: Cloudflare / proxy headers when allowed, else REMOTE_ADDR. */
	public function clientIp(): string {
		$remote = (string) ( $this->server['REMOTE_ADDR'] ?? '' );
		if ( $this->opt['trust_proxy_headers'] ) {
			$cands = array( $this->server['HTTP_CF_CONNECTING_IP'] ?? '', $this->server['HTTP_TRUE_CLIENT_IP'] ?? '' );
			foreach ( explode( ',', (string) ( $this->server['HTTP_X_FORWARDED_FOR'] ?? '' ) ) as $x ) {
				$cands[] = trim( $x );
			}
			$cands[] = $this->server['HTTP_X_REAL_IP'] ?? '';
			foreach ( $cands as $ip ) {
				if ( self::publicIp( $ip ) ) {
					return $ip;
				}
			}
		}
		return filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
	}

	/* ==================================================================== API */

	/**
	 * Send an order. Returns a Result; it never throws, so a network problem
	 * never breaks your checkout — check $res->ok and keep your own order anyway.
	 *
	 * @param array<string,mixed> $order {
	 *     order_id   Your order number (makes retries safe — strongly recommended).
	 *     name, phone, address, city, email, note
	 *     items      [ ['id'=>'SKU-1','name'=>'Shirt','qty'=>2,'price'=>600], ... ]
	 *     total      Order total incl. delivery.
	 *     currency   Default BDT.
	 * }
	 */
	public function order( array $order ): Result {
		$body = array_merge( $this->context(), array( 'currency' => (string) $this->opt['currency'] ), $order );
		if ( isset( $body['items'] ) && ! is_array( $body['items'] ) ) {
			unset( $body['items'] );
		}
		if ( $this->opt['test_mode'] ) {
			$body['test'] = true;
		}
		$res = $this->post( '/v1/collect/order', $body, (int) $this->opt['timeout'] );
		if ( 0 === $res->status ) { // one quick retry on a network blip; order_id keeps it safe
			usleep( 300000 );
			$res = $this->post( '/v1/collect/order', $body, (int) $this->opt['timeout'] );
		}
		return $res;
	}

	/**
	 * Send a funnel event now: view_content, search, add_to_cart, view_cart, initiate_checkout,
	 * add_payment_info, add_to_wishlist, lead (Meta / TikTok / GA4 names work too). Any other
	 * name goes as a custom event. Prefer eventLater() on page loads.
	 *
	 * @param array<string,mixed> $data value, currency, product_id, product, event_id, url ...
	 */
	public function event( string $name, array $data = array() ): Result {
		if ( self::isSale( $name ) ) {
			return new Result( false, 0, array(), 'use_order', 'A purchase is counted from order(). Do not send it as an event.' );
		}
		return $this->post( '/v1/collect/event', $this->eventBody( $name, $data ), (int) $this->opt['event_timeout'] );
	}

	/** Send an event after the response has gone to the visitor (PHP-FPM / LiteSpeed), else at script end. */
	public function eventLater( string $name, array $data = array() ): void {
		if ( self::isSale( $name ) ) {
			return;
		}
		$this->later[] = array( '/v1/collect/event', $this->eventBody( $name, $data ) );
		$this->hookShutdown();
	}

	/**
	 * Your own event now, e.g. custom( 'Contact', array(), array( 'meta', 'ga4' ) ).
	 *
	 * @param array<string,mixed> $data      value, currency ...
	 * @param string[]            $platforms meta, tiktok, ga4. Empty = all of them.
	 */
	public function custom( string $name, array $data = array(), array $platforms = array() ): Result {
		return $this->event( 'custom', array( 'name' => $name, 'platforms' => $platforms ) + $data );
	}

	/** Page view, sent after the response (does nothing when track_page_views is off). */
	public function pageViewLater(): void {
		if ( $this->opt['track_page_views'] ) {
			$this->eventLater( 'pageview' );
		}
	}

	/** Send everything queued with eventLater() now (frameworks call this from their "terminate" step). */
	public function flush(): void {
		$jobs        = $this->later;
		$this->later = array();
		foreach ( $jobs as $j ) {
			$this->post( $j[0], $j[1], (int) $this->opt['event_timeout'] );
		}
	}

	/** Has the API key been set? */
	public function ready(): bool {
		return '' !== $this->apiKey;
	}

	/* ============================================================== internals */

	private function eventBody( string $name, array $data ): array {
		$key   = strtolower( str_replace( array( ' ', '-' ), '_', trim( $name ) ) );
		$event = self::EVENTS[ $key ] ?? ( self::EVENTS[ str_replace( '_', '', $key ) ] ?? 'custom' );
		$ctx   = $this->context();
		$body  = array_merge(
			$ctx,
			'custom' === $event && 'custom' !== $key ? array( 'name' => trim( $name ) ) : array(),
			array(
				'event'    => $event,
				'event_id' => 'ev-' . self::uuid(),
				'url'      => $ctx['page_url'] ?? '',
				'referrer' => self::clean( $this->server['HTTP_REFERER'] ?? '', 400 ),
			),
			$data
		);
		unset( $body['page_url'] );
		if ( $this->opt['test_mode'] ) {
			$body['test'] = true;
		}
		return $body;
	}

	private static function isSale( string $name ): bool {
		return in_array( preg_replace( '/[^a-z]/', '', strtolower( $name ) ), self::SALES, true );
	}

	private function hookShutdown(): void {
		if ( $this->shutdownHooked ) {
			return;
		}
		$this->shutdownHooked = true;
		register_shutdown_function(
			function (): void {
				if ( ! $this->later ) {
					return;
				}
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					@fastcgi_finish_request();
				} elseif ( function_exists( 'litespeed_finish_request' ) ) {
					@litespeed_finish_request();
				}
				ignore_user_abort( true );
				$this->flush();
			}
		);
	}

	private function post( string $path, array $body, int $timeout ): Result {
		if ( ! $this->ready() ) {
			return new Result( false, 0, array(), 'no_api_key', 'Set ECOM_MANAGER_API_KEY (Ecom Manager → Install → Server API key).' );
		}
		$json    = (string) json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$headers = array(
			'Content-Type: application/json',
			'Accept: application/json',
			'Authorization: Bearer ' . $this->apiKey,
			'User-Agent: EcomManager-PHP/' . self::VERSION,
		);
		$status = 0;
		$raw    = '';
		$err    = '';
		if ( function_exists( 'curl_init' ) ) {
			$ch = curl_init( $this->url . $path );
			curl_setopt_array(
				$ch,
				array(
					CURLOPT_POST           => true,
					CURLOPT_POSTFIELDS     => $json,
					CURLOPT_HTTPHEADER     => $headers,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => max( 1, $timeout ),
					CURLOPT_CONNECTTIMEOUT => min( 5, max( 1, $timeout ) ),
				)
			);
			$raw    = (string) curl_exec( $ch );
			$status = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			$err    = curl_error( $ch );
			curl_close( $ch );
		} else {
			$ctx = stream_context_create( array( 'http' => array( 'method' => 'POST', 'header' => implode( "\r\n", $headers ), 'content' => $json, 'timeout' => max( 1, $timeout ), 'ignore_errors' => true ) ) );
			$raw = (string) @file_get_contents( $this->url . $path, false, $ctx );
			if ( isset( $http_response_header[0] ) && preg_match( '#\s(\d{3})\s#', $http_response_header[0], $m ) ) {
				$status = (int) $m[1];
			} else {
				$err = 'network error';
			}
		}
		$data = json_decode( $raw, true );
		$data = is_array( $data ) ? $data : array();
		if ( 0 === $status ) {
			return new Result( false, 0, array(), 'network', 'Could not reach Ecom Manager: ' . ( '' !== $err ? $err : 'no answer' ) );
		}
		$ok = $status >= 200 && $status < 300 && false !== ( $data['ok'] ?? true );
		return new Result( $ok, $status, $data, $ok ? '' : (string) ( $data['error'] ?? 'http_' . $status ), (string) ( $data['message'] ?? '' ) );
	}

	private function remember( string $name, string $value, int $days, bool $httpOnly ): void {
		$this->set[ $name ] = array( $value, $days * 86400, $httpOnly );
	}

	private function isHttps(): bool {
		$s = $this->server;
		return ( ! empty( $s['HTTPS'] ) && 'off' !== strtolower( $s['HTTPS'] ) )
			|| 'https' === strtolower( $s['HTTP_X_FORWARDED_PROTO'] ?? '' )
			|| '443' === (string) ( $s['SERVER_PORT'] ?? '' );
	}

	private function currentUrl(): string {
		$host = $this->server['HTTP_HOST'] ?? '';
		if ( '' === $host ) {
			return '';
		}
		return self::clean( ( $this->isHttps() ? 'https' : 'http' ) . '://' . $host . ( $this->server['REQUEST_URI'] ?? '/' ), 400 );
	}

	private static function publicIp( string $ip ): bool {
		return false !== filter_var( trim( $ip ), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	private static function clean( string $v, int $max ): string {
		$v = trim( preg_replace( '/[\x00-\x1F\x7F]/u', '', $v ) ?? '' );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	}

	/** @return array<string,string> */
	private static function strings( array $a ): array {
		$out = array();
		foreach ( $a as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$out[ (string) $k ] = (string) $v;
			}
		}
		return $out;
	}

	private static function uuid(): string {
		$b    = random_bytes( 16 );
		$b[6] = chr( ord( $b[6] ) & 0x0f | 0x40 );
		$b[8] = chr( ord( $b[8] ) & 0x3f | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
	}
}

/**
 * Answer from Ecom Manager.
 *
 * $res->ok, $res->status (HTTP), $res->error ('bad_phone', 'rate_limited', 'network', ...),
 * $res->message (readable), $res->data (the JSON), $res->orderId(), $res->purchaseEventId().
 */
final class Result {

	/** @var bool */
	public $ok;
	/** @var int */
	public $status;
	/** @var array<string,mixed> */
	public $data;
	/** @var string */
	public $error;
	/** @var string */
	public $message;

	public function __construct( bool $ok, int $status, array $data, string $error = '', string $message = '' ) {
		$this->ok      = $ok;
		$this->status  = $status;
		$this->data    = $data;
		$this->error   = $error;
		$this->message = $message;
	}

	/** Ecom Manager's order number (0 if not saved). */
	public function orderId(): int {
		return (int) ( $this->data['order_id'] ?? 0 );
	}

	/** True when the same order_id was sent before (a safe retry). */
	public function existed(): bool {
		return ! empty( $this->data['existed'] );
	}

	/** Give this to your browser pixel's Purchase as eventID, so the platforms count the order once. */
	public function purchaseEventId(): string {
		return (string) ( $this->data['purchase_event_id'] ?? '' );
	}

	/** The customer typed a wrong number: show "সঠিক ১১ সংখ্যার মোবাইল নম্বর দিন". */
	public function badPhone(): bool {
		return 'bad_phone' === $this->error;
	}

	/** A test-mode answer: checked, but not saved as a real order. */
	public function isTest(): bool {
		return ! empty( $this->data['test'] );
	}
}
