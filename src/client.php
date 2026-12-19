<?php

namespace owaWp;

/**
 * OWA's REST API, as far as the plugin uses it: GET base/v1/sites, the list
 * the Website ID / Observation Profile picker offers.
 *
 * OWA 1.14 and 2.x both serve that route (2.x keeps it as released, from the
 * same Profile list as base/v2/profiles). The credentials decide how a request
 * is authenticated:
 *
 * - app_password (2.x): `Authorization: Bearer <password>`, sent only to an
 *   https endpoint unless allow_insecure_app_password is set.
 * - api_key + auth_key (1.x): `X-API-KEY` and `X-SIGNATURE`, see signature().
 *
 * Requests go through the WordPress HTTP API, so the site's proxy settings,
 * CA bundle and http_request_args filters apply. Redirects are not followed:
 * a 1.x signature covers the exact URL, and the credentials stay on the
 * endpoint's host.
 */
class client {

	// under the endpoint, as OWA's api/ rewrite spells it, so servers without
	// the rewrite answer too (server::PROBE_PATH has the same form)
	const SITES_PATH = 'api/index.php?owa_rest_params=base/v1/sites';

	const TIMEOUT = 5;

	/** @var array{instance_url: string, credentials: array, allow_insecure_app_password: bool} */
	private $config;

	/** @var string[] */
	private $lastErrors = [];

	/**
	 * @param array $config instance_url (the OWA Server Endpoint), credentials
	 *                      (app_password, or api_key and auth_key) and
	 *                      allow_insecure_app_password; the shape the
	 *                      owa_wp_sdk_config filter has always passed
	 */
	public function __construct( array $config ) {

		$this->config = [
			'instance_url'                => (string) ( $config['instance_url'] ?? '' ),
			'credentials'                 => (array) ( $config['credentials'] ?? [] ),
			'allow_insecure_app_password' => ! empty( $config['allow_insecure_app_password'] ),
		];
	}

	/**
	 * Builds a client from the plugin's settings, through the
	 * owa_wp_sdk_config filter.
	 *
	 * The filter keeps the name it had while the OWA PHP SDK made these
	 * requests, so code that sets allow_insecure_app_password keeps working.
	 */
	public static function make( $endpoint, array $credentials ) {

		/**
		 * The OWA client's configuration. For example, an install that serves
		 * OWA over plain http and allows application passwords there can set
		 * 'allow_insecure_app_password' => true; the plugin refuses otherwise.
		 */
		return new self( apply_filters( 'owa_wp_sdk_config', [
			'credentials'  => $credentials,
			'instance_url' => (string) $endpoint,
		] ) );
	}

	public function getSetting( $name ) {

		return $this->config[ $name ] ?? null;
	}

	/**
	 * GET base/v1/sites. Needs the view_site_list capability.
	 *
	 * @return array|null the rows, or null on failure (see getLastErrors())
	 */
	public function listSites() {

		$sites = $this->get( self::SITES_PATH );

		return is_array( $sites ) ? $sites : null;
	}

	/**
	 * Errors from the last request: a transport failure, the messages in the
	 * REST envelope's 'error' member, or the HTTP status.
	 *
	 * @return string[]
	 */
	public function getLastErrors() {

		return $this->lastErrors;
	}

	/**
	 * The X-SIGNATURE value OWA 1.x expects for a URL:
	 * base64( sha256_hex( 'OWASIGNATURE' . api_key . url . Ymd(UTC) . auth_key ) ).
	 *
	 * OWA rebuilds the URL from the scheme, Host and REQUEST_URI it receives,
	 * so the endpoint has to be the URL the server sees.
	 */
	public static function signature( $url, $api_key, $auth_key, $date = null ) {

		return base64_encode( hash( 'sha256', 'OWASIGNATURE' . $api_key . $url . ( $date ?? gmdate( 'Ymd' ) ) . $auth_key ) );
	}

	/**
	 * Sends a GET under the endpoint.
	 *
	 * @return mixed the envelope's 'data' member, or null on failure
	 */
	private function get( $path ) {

		$this->lastErrors = [];

		$url = trailingslashit( $this->config['instance_url'] ) . $path;
		$headers = [ 'Accept' => 'application/json' ];
		$credentials = $this->config['credentials'];

		if ( ! empty( $credentials['app_password'] ) ) {

			// refused before sending: over http the password would travel in clear
			if ( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) !== 'https' && ! $this->config['allow_insecure_app_password'] ) {

				$this->lastErrors = [ 'Application password not sent: the OWA Server Endpoint is not https' ];

				return null;
			}

			$headers['Authorization'] = 'Bearer ' . $credentials['app_password'];

		} elseif ( ! empty( $credentials['api_key'] ) && ! empty( $credentials['auth_key'] ) ) {

			$headers['X-API-KEY'] = $credentials['api_key'];
			$headers['X-SIGNATURE'] = self::signature( $url, $credentials['api_key'], $credentials['auth_key'] );

		} else {

			$this->lastErrors = [ 'No credentials' ];

			return null;
		}

		$response = wp_remote_get( $url, [
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => $headers,
		] );

		if ( is_wp_error( $response ) ) {

			$this->lastErrors = [ $response->get_error_message() ];

			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( is_array( $json ) && ! empty( $json['error'] ) ) {

			$this->lastErrors = self::flattenErrors( $json['error'] );
		}

		if ( $code < 200 || $code > 299 ) {

			if ( ! $this->lastErrors ) {

				$this->lastErrors = [ "HTTP $code" ];
			}

			return null;
		}

		return is_array( $json ) && array_key_exists( 'data', $json ) ? $json['data'] : null;
	}

	/**
	 * The v1 route sends a list of messages (nested on 1.14); 2.x's own
	 * routes send a string.
	 *
	 * @return string[]
	 */
	private static function flattenErrors( $error ) {

		$out = [];

		$error = (array) $error;

		array_walk_recursive( $error, function ( $value ) use ( &$out ) {

			if ( is_scalar( $value ) && (string) $value !== '' ) {

				$out[] = (string) $value;
			}
		} );

		return $out;
	}
}
