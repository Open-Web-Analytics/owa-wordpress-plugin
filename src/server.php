<?php

namespace owaWp;

/**
 * Which OWA server version the site's endpoint runs: 1 or 2.
 *
 * The probe requests a 2.x route with a deliberately invalid Bearer token.
 * OWA 2.x answers with its envelope ({data, error}, error a string or null),
 * and with 401 also `WWW-Authenticate: Bearer`. Either is a positive 2.x
 * answer. Any other answer is 1.x: 1.14 answers the unknown route with its
 * own {requestId, httpResponse, ...} envelope, and endpoints that are not
 * OWA at all are refused before this (rest::normalizeEndpoint).
 *
 * No answer (a network error, 408, 429 or 5xx) identifies nothing. The
 * version found at the same endpoint before is kept; a new endpoint gets none.
 *
 * The result is stored in the site's owa_wp option: owaVersion ('1', '2', or
 * '' before a version is known) and owaVersionCheck (the last check).
 */
class server {

	// the deliberately invalid token the probe sends
	const PROBE_TOKEN = 'owa-version-probe';

	// under the endpoint: a route only 2.x serves, as OWA's own rewrite spells it
	const PROBE_PATH = 'api/index.php?owa_rest_params=base/v2/profiles';

	// statuses that are no answer from the server: try again later
	const NO_ANSWER = [ 408, 429 ];

	// set while the stored endpoint was checked in the last day
	const TRANSIENT = 'owa_wp_server_checked';

	// the plugin version whose migration last ran on this site
	const VERSION_OPTION = 'owa_wp_plugin_version';

	const DISMISS_ACTION = 'owa_wp_dismiss_server_notice';

	// the screens the upgrade notice shows on
	const NOTICE_SCREENS = [ 'dashboard', 'plugins', 'toplevel_page_owa-wordpress' ];

	// OWA's documentation of application passwords (the 2.0 wiki's page name)
	const APP_PASSWORDS_URL = 'https://github.com/Open-Web-Analytics/Open-Web-Analytics/wiki/Application-Passwords';

	public static function register( $plugin ) {

		add_action( 'admin_init', fn() => self::onAdminInit( $plugin ) );
		add_action( 'admin_notices', fn() => self::showUpgradeNotice( $plugin ) );
		add_action( 'wp_ajax_' . self::DISMISS_ACTION, fn() => self::dismissUpgradeNotice() );
	}

	/**
	 * Requests the probe route at an endpoint and reads the answer.
	 *
	 * @return array{version: int, reason: string} version 0 when the server was not identified
	 */
	public static function probe( $endpoint ) {

		$response = wp_remote_get( trailingslashit( (string) $endpoint ) . self::PROBE_PATH, [
			'timeout' => 5,
			'headers' => [ 'Authorization' => 'Bearer ' . self::PROBE_TOKEN, 'Accept' => 'application/json' ],
		] );

		return self::classify( $response );
	}

	/**
	 * @param array|\WP_Error $response a wp_remote_get() result
	 * @return array{version: int, reason: string}
	 */
	public static function classify( $response ) {

		if ( is_wp_error( $response ) ) {

			return [ 'version' => 0, 'reason' => $response->get_error_message() ];
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code >= 500 || in_array( $code, self::NO_ANSWER, true ) ) {

			/* translators: %d: an HTTP status code */
			return [ 'version' => 0, 'reason' => sprintf( __( 'HTTP %d', 'open-web-analytics' ), $code ) ];
		}

		if ( self::isV2Envelope( (string) wp_remote_retrieve_body( $response ) )
			|| ( $code === 401 && self::hasBearerChallenge( wp_remote_retrieve_header( $response, 'www-authenticate' ) ) ) ) {

			return [ 'version' => 2, 'reason' => '' ];
		}

		return [ 'version' => 1, 'reason' => '' ];
	}

	/**
	 * Whether a WWW-Authenticate value (one string, or one per header line)
	 * offers the Bearer scheme.
	 *
	 * @param string|string[] $header
	 */
	public static function hasBearerChallenge( $header ) {

		foreach ( (array) $header as $value ) {

			if ( preg_match( '/(^|,)\s*Bearer(\s|,|$)/i', (string) $value ) ) {

				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a body is OWA 2.x's REST envelope: a JSON object with data and
	 * error, error a string or null, and none of 1.x's requestId.
	 */
	public static function isV2Envelope( $body ) {

		$json = json_decode( $body, true );

		return is_array( $json )
			&& array_key_exists( 'data', $json )
			&& array_key_exists( 'error', $json )
			&& ( $json['error'] === null || is_string( $json['error'] ) )
			&& ! array_key_exists( 'requestId', $json );
	}

	/**
	 * The stored settings after a check of $endpoint: the version found. When
	 * none was found, the version before if $endpoint is the endpoint it was
	 * found at ($previous), and none otherwise. A server that was 1 and is
	 * now 2 flags the upgrade notice, unless an application password is stored.
	 *
	 * @param array<string, mixed> $stored the owa_wp option
	 * @param array{version: int, reason: string} $result
	 * @param string $previous the endpoint stored before
	 * @return array<string, mixed>
	 */
	public static function applyResult( array $stored, $endpoint, array $result, $now, $previous ) {

		$before = (string) ( $stored['owaVersion'] ?? '' );

		$stored['owaVersionCheck'] = [
			'url'     => (string) $endpoint,
			'version' => (int) $result['version'],
			'reason'  => (string) $result['reason'],
			'at'      => (int) $now,
		];

		if ( $result['version'] === 0 ) {

			$stored['owaVersion'] = (string) $previous === (string) $endpoint ? $before : '';

			return $stored;
		}

		$stored['owaVersion'] = (string) $result['version'];

		if ( $before === '1' && $result['version'] === 2 && (string) ( $stored['appPassword'] ?? '' ) === '' ) {

			$stored['owaUpgradeNotice'] = 1;
		}

		if ( $result['version'] === 1 ) {

			unset( $stored['owaUpgradeNotice'] );
		}

		return $stored;
	}

	/**
	 * Whether a save of $endpoint should check the server: the endpoint
	 * changed, or the last check of it found no version.
	 *
	 * @param array<string, mixed> $stored
	 */
	public static function needsCheck( array $stored, $endpoint ) {

		if ( (string) $endpoint === '' ) {

			return false;
		}

		$check = (array) ( $stored['owaVersionCheck'] ?? [] );

		return (string) ( $stored['owaEndpoint'] ?? '' ) !== (string) $endpoint
			|| (string) ( $check['url'] ?? '' ) !== (string) $endpoint
			|| empty( $check['version'] )
			|| (string) ( $stored['owaVersion'] ?? '' ) === '';
	}

	/**
	 * Checks the stored endpoint now and stores the result. Pages are purged
	 * when the version, and with it the tag, changes.
	 *
	 * @return array{version: int, reason: string}|null null without an endpoint or in network mode
	 */
	public static function check( $plugin ) {

		$stored = get_option( 'owa_wp' );
		$stored = is_array( $stored ) ? $stored : [];
		$endpoint = (string) ( $stored['owaEndpoint'] ?? '' );

		if ( $endpoint === '' || network::isActive() ) {

			return null;
		}

		$result = self::probe( $endpoint );
		$after = self::applyResult( $stored + [ 'owaVersion' => self::storedVersion( $stored ) ], $endpoint, $result, time(), $endpoint );

		set_transient( self::TRANSIENT, $endpoint, DAY_IN_SECONDS );

		update_option( 'owa_wp', $after );

		if ( (string) $after['owaVersion'] !== self::storedVersion( $stored ) ) {

			cache::tagChanged();
		}

		$plugin->reloadOptions();

		return $result;
	}

	/**
	 * The version an owa_wp option stands for. Before 2.5.0 the version was
	 * chosen by the user and '1' when never saved; an install without the
	 * option has none yet.
	 *
	 * @param array<string, mixed>|false $stored
	 */
	public static function storedVersion( $stored ) {

		if ( ! is_array( $stored ) ) {

			return '';
		}

		$version = (string) ( $stored['owaVersion'] ?? '1' );

		return in_array( $version, [ '1', '2' ], true ) ? $version : '';
	}

	/**
	 * Admin page loads: the first after an update of the plugin checks the
	 * server, and keeps the version chosen before when the check finds none.
	 * Later loads check again at most once a day.
	 */
	public static function onAdminInit( $plugin ) {

		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {

			return;
		}

		if ( get_option( self::VERSION_OPTION ) !== OWA_WP_VERSION ) {

			self::migrate( $plugin );

			return;
		}

		$endpoint = (string) $plugin->getOption( 'owaEndpoint' );

		if ( $endpoint === '' || network::isActive() || get_transient( self::TRANSIENT ) === $endpoint ) {

			return;
		}

		self::check( $plugin );
	}

	/**
	 * Run once per plugin update. The stored owaVersion becomes the version
	 * the server reports; when it reports none, the version stored before
	 * (or '1', the old default) is kept. Without an endpoint there is nothing
	 * to check and no version.
	 */
	public static function migrate( $plugin ) {

		update_option( self::VERSION_OPTION, OWA_WP_VERSION );

		$stored = get_option( 'owa_wp' );

		if ( ! is_array( $stored ) || network::isActive() ) {

			return;
		}

		if ( (string) ( $stored['owaEndpoint'] ?? '' ) === '' ) {

			$stored['owaVersion'] = '';
			update_option( 'owa_wp', $stored );
			$plugin->reloadOptions();

			return;
		}

		// the version the user chose is what the check falls back to
		$stored['owaVersion'] = self::storedVersion( $stored );
		update_option( 'owa_wp', $stored );

		self::check( $plugin );
	}

	/**
	 * Whether the upgrade notice applies to this request's screen and user.
	 */
	public static function upgradeNoticeApplies( $plugin ) {

		if ( empty( $plugin->getOption( 'owaUpgradeNotice' ) ) || network::isActive() || $plugin->getOwaVersion() !== 2 ) {

			return false;
		}

		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {

			return false;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && in_array( $screen->id, self::NOTICE_SCREENS, true );
	}

	public static function upgradeNoticeHtml() {

		return sprintf(
			/* translators: %s: the URL of the plugin's settings screen */
			__( 'Your OWA server is now version 2. <a href="%s">Add an application password</a> to choose its Observation Profiles. Tracking continues meanwhile.', 'open-web-analytics' ),
			esc_url( admin_url( 'admin.php?page=' . admin::SLUG ) )
		);
	}

	public static function showUpgradeNotice( $plugin ) {

		if ( ! self::upgradeNoticeApplies( $plugin ) ) {

			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible owa-wp-server-notice" data-nonce="%s"><p>%s</p></div>',
			esc_attr( wp_create_nonce( self::DISMISS_ACTION ) ),
			wp_kses( self::upgradeNoticeHtml(), [ 'a' => [ 'href' => [] ] ] )
		);

		// the dismiss button only hides the notice; this tells the server too
		printf(
			'<script>jQuery( document ).on( "click", ".owa-wp-server-notice .notice-dismiss", function () { jQuery.post( ajaxurl, { action: %s, _ajax_nonce: jQuery( this ).closest( ".owa-wp-server-notice" ).data( "nonce" ) } ); } );</script>',
			wp_json_encode( self::DISMISS_ACTION )
		);
	}

	public static function dismissUpgradeNotice() {

		check_ajax_referer( self::DISMISS_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {

			wp_send_json_error( null, 403 );
		}

		$stored = get_option( 'owa_wp' );

		if ( is_array( $stored ) ) {

			unset( $stored['owaUpgradeNotice'] );
			update_option( 'owa_wp', $stored );
		}

		wp_send_json_success();
	}

	/**
	 * What the settings page shows about the server.
	 *
	 * @return array{version: string, url: string, identified: bool, reason: string, checkedAt: int, network: bool}
	 */
	public static function status( $plugin ) {

		$check = (array) ( $plugin->getOption( 'owaVersionCheck' ) ?: [] );
		$url = (string) $plugin->getOption( 'owaEndpoint' );
		$current = (string) ( $check['url'] ?? '' ) === $url;

		return [
			'version'    => $plugin->getOwaVersion() ? (string) $plugin->getOwaVersion() : '',
			'url'        => $url,
			// the last check of this endpoint found a version
			'identified' => $current && ! empty( $check['version'] ),
			'reason'     => $current ? (string) ( $check['reason'] ?? '' ) : __( 'not checked yet', 'open-web-analytics' ),
			'checkedAt'  => $current ? (int) ( $check['at'] ?? 0 ) : 0,
			'network'    => network::isActive(),
		];
	}
}

?>
