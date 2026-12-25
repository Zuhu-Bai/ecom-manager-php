<?php

namespace EcomManager\Sdk\Laravel;

use Closure;
use EcomManager\Sdk\Client;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Keeps the ad click ids first-party (_fbc, _fbp, ttclid, gclid, visitor id, UTMs)
 * and, for normal page loads, sends a page view after the response has gone out
 * (Laravel's terminate step) — the page is never slower.
 */
final class TrackVisitor {

	/** Cookies this package reads and writes (kept out of Laravel's cookie encryption). */
	public const COOKIES = array( '_fbp', '_fbc', '_ttp', 'ecom_vid', 'ecom_ttclid', 'ecom_gclid', 'ecom_gbraid', 'ecom_wbraid', 'ecom_utm', '_ga' );

	/** @var bool true when EncryptCookies::except() took our names (Laravel 10+). */
	public static $plainCookiesAllowed = false;

	/** @var Client */
	private $ecom;

	public function __construct( Client $ecom ) {
		$this->ecom = $ecom;
	}

	/**
	 * @param \Illuminate\Http\Request $request
	 * @return mixed
	 */
	public function handle( $request, Closure $next ) {
		// Raw cookies first: the pixels' own _fbp / _fbc are not Laravel-encrypted.
		$raw = array();
		foreach ( self::COOKIES as $n ) {
			if ( isset( $_COOKIE[ $n ] ) && is_string( $_COOKIE[ $n ] ) ) {
				$raw[ $n ] = $_COOKIE[ $n ];
			} elseif ( is_string( $request->cookies->get( $n ) ) ) {
				$raw[ $n ] = (string) $request->cookies->get( $n );
			}
		}
		// The GA4 session cookie has the property in its name (_ga_ABC123): the Google tag's own, never encrypted.
		foreach ( $_COOKIE as $n => $v ) {
			if ( is_string( $v ) && 1 === preg_match( '/^_ga_[A-Z0-9]{4,20}$/', (string) $n ) ) {
				$raw[ $n ] = $v;
				break;
			}
		}
		$this->ecom->capture( $request->server->all(), $request->query->all(), $raw );

		$response = $next( $request );

		if ( ! self::$plainCookiesAllowed ) {
			$this->ecom->sendCookies(); // older Laravel: plain setcookie(), untouched by EncryptCookies
		} elseif ( is_object( $response ) && isset( $response->headers ) ) {
			$o = $this->ecom->cookieOptions();
			foreach ( $this->ecom->cookiesToSet() as $name => $c ) {
				$response->headers->setCookie(
					Cookie::create( $name, $c[0], time() + $c[1], '/', '' !== $o['domain'] ? $o['domain'] : null, $o['secure'], $c[2], true, Cookie::SAMESITE_LAX )
				);
			}
		}
		return $response;
	}

	/**
	 * Runs after the response is sent (PHP-FPM).
	 *
	 * @param \Illuminate\Http\Request                    $request
	 * @param \Symfony\Component\HttpFoundation\Response $response
	 */
	public function terminate( $request, $response ): void {
		$status = is_object( $response ) && method_exists( $response, 'getStatusCode' ) ? (int) $response->getStatusCode() : 200;
		$type   = is_object( $response ) && isset( $response->headers ) ? (string) $response->headers->get( 'Content-Type', 'text/html' ) : 'text/html';
		if ( 200 === $status && false !== stripos( $type, 'text/html' ) && $this->ecom->isPageLoad() ) {
			$this->ecom->pageViewLater();
		}
		$this->ecom->flush(); // page view + any eventLater() calls from your controllers
	}
}
