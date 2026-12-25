<?php

namespace EcomManager\Sdk\Laravel;

use EcomManager\Sdk\Client;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\ServiceProvider;

/**
 * Laravel integration (auto-discovered).
 *
 *  - One Client per request, built from config/ecommanager.php (.env ECOM_MANAGER_API_KEY).
 *  - TrackVisitor middleware is added to the "web" group automatically (turn off with
 *    ECOM_MANAGER_AUTO_MIDDLEWARE=false and add the 'ecommanager' alias yourself).
 *  - Facade: EcomManager::order([...]), EcomManager::event('add_to_cart', [...]).
 */
final class EcomManagerServiceProvider extends ServiceProvider {

	public function register(): void {
		$this->mergeConfigFrom( __DIR__ . '/config.php', 'ecommanager' );

		$this->app->scoped(
			Client::class,
			static function ( $app ): Client {
				$c = (array) $app['config']->get( 'ecommanager', array() );
				return new Client(
					(string) ( $c['api_key'] ?? '' ),
					array(
						'url'                 => (string) ( $c['url'] ?? Client::DEFAULT_URL ),
						'timeout'             => (int) ( $c['timeout'] ?? 8 ),
						'event_timeout'       => (int) ( $c['event_timeout'] ?? 3 ),
						'track_page_views'    => (bool) ( $c['track_page_views'] ?? true ),
						'cookie_domain'       => (string) ( $c['cookie_domain'] ?? '' ),
						'currency'            => (string) ( $c['currency'] ?? 'BDT' ),
						'trust_proxy_headers' => (bool) ( $c['trust_proxy_headers'] ?? true ),
						'test_mode'           => is_bool( $c['test_mode'] ?? false ) ? (bool) ( $c['test_mode'] ?? false ) : Client::truthy( (string) $c['test_mode'] ),
					)
				);
			}
		);
		$this->app->alias( Client::class, 'ecommanager' );
	}

	public function boot(): void {
		$this->publishes( array( __DIR__ . '/config.php' => $this->app->configPath( 'ecommanager.php' ) ), 'ecommanager-config' );

		// The Meta / TikTok pixels read _fbp / _fbc / _ttp themselves, so Laravel must
		// not encrypt these cookies (Laravel 10+). On older versions TrackVisitor
		// sets them with PHP's own setcookie() instead.
		$enc = '\Illuminate\Cookie\Middleware\EncryptCookies';
		if ( class_exists( $enc ) && method_exists( $enc, 'except' ) ) {
			$enc::except( TrackVisitor::COOKIES );
			TrackVisitor::$plainCookiesAllowed = true;
		}

		$router = $this->app['router'];
		$router->aliasMiddleware( 'ecommanager', TrackVisitor::class );
		if ( (bool) $this->app['config']->get( 'ecommanager.auto_middleware', true ) ) {
			$router->pushMiddlewareToGroup( 'web', TrackVisitor::class );
		}
	}
}
