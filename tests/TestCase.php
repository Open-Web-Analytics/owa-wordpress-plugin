<?php

namespace owaWp\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

/**
 * Unit tests run without WordPress: Brain Monkey supplies the hook API and
 * each test stubs the template tags it depends on.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {

		parent::setUp();
		Monkey\setUp();

		Functions\stubEscapeFunctions();
		Functions\stubTranslationFunctions();

		Functions\stubs( [
			'plugin_dir_path'          => fn( $file ) => dirname( $file ) . '/',
			'plugin_basename'          => fn( $file ) => basename( dirname( $file ) ) . '/' . basename( $file ),
			'wp_doing_cron'            => false,
			'esc_url_raw'              => fn( $url ) => $url,
			'wp_parse_url'             => fn( $url, $component = -1 ) => parse_url( $url, $component ),
			'wp_strip_all_tags'        => fn( $text ) => trim( strip_tags( $text ) ),
			'wp_kses'                  => fn( $html ) => $html,
			'is_user_logged_in'        => false,
			'is_admin'                 => false,
			'is_preview'               => false,
			'is_customize_preview'     => false,
			'is_multisite'             => false,
			'get_current_screen'       => fn() => null,
			// an OWA 2.x server at every endpoint: saving one asks for its tracker and its version
			'wp_remote_get'            => fn( $url = '' ) => str_contains( (string) $url, \owaWp\server::PROBE_PATH ) ? self::owa2Answer() : [ 'response' => [ 'code' => 200 ] ],
			'is_wp_error'              => fn( $thing ) => $thing instanceof \WP_Error,
			'wp_remote_retrieve_response_code' => fn( $response ) => $response['response']['code'] ?? '',
			'wp_remote_retrieve_header' => fn( $response, $name ) => $response['headers'][ $name ] ?? '',
			'wp_remote_retrieve_body'  => fn( $response ) => $response['body'] ?? '',
			'trailingslashit'          => fn( $text ) => rtrim( $text, '/' ) . '/',
			'wp_doing_ajax'            => false,
			'get_transient'            => false,
			'set_transient'            => true,
		] );

		require_once dirname( __DIR__ ) . '/owa-plugin.php';
	}

	protected function tearDown(): void {

		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A plugin instance with the given options set, as initOptions() would
	 * leave them after reading the owa_wp option. The server is 1.x unless
	 * owaVersion says otherwise ('' for none detected).
	 */
	protected function makePlugin( array $options = [] ): \owaWp_plugin {

		$options += [ 'owaVersion' => '1' ];

		$plugin = new \owaWp_plugin();

		foreach ( $options as $key => $value ) {

			$plugin->setOption( $key, $value );
		}

		return $plugin;
	}

	/**
	 * A wp_remote_get() result for the version probe.
	 *
	 * @param array<string, string> $headers
	 */
	protected static function probeResponse( int $code, array $headers = [], string $body = '' ): array {

		return [ 'response' => [ 'code' => $code ], 'headers' => $headers, 'body' => $body ];
	}

	/** What OWA 2.x answers the probe. */
	protected static function owa2Answer(): array {

		return self::probeResponse( 401, [ 'www-authenticate' => 'Bearer realm="OWA"' ],
			'{"data":null,"error":"Check the API credentials or this user\'s permissions."}' );
	}

	/** What OWA 1.14 answers the probe: its envelope (401 for a route it does not have). */
	protected static function owa1Answer( int $code = 401 ): array {

		return self::probeResponse( $code, [],
			$code === 200
				? '{"requestId":"1","httpResponse":{"status_code":200},"error":[],"data":{"abc123":{"site_id":"abc123","domain":"https://wp.example.test"}}}'
				: '{"requestId":"1","httpResponse":{"status_code":' . $code . '},"error":[{"headline":"Not authenticated."}],"data":null}' );
	}

	/**
	 * OWA at every endpoint (its tracker loads), answering the version probe
	 * with $probe. Returns the requests made: [url, args].
	 */
	protected function owaServer( array|\WP_Error $probe ): \ArrayObject {

		$requests = new \ArrayObject();

		Functions\when( 'wp_remote_get' )->alias( function ( $url, $args = [] ) use ( $probe, $requests ) {
			$requests[] = [ $url, $args ];
			return str_contains( $url, \owaWp\server::PROBE_PATH ) ? $probe : [ 'response' => [ 'code' => 200 ] ];
		} );

		return $requests;
	}

	/**
	 * Every WordPress conditional getPageType() asks, false unless named.
	 */
	protected function stubConditionals( array $true = [] ): void {

		$tags = [ 'is_home', 'is_attachment', 'is_page', 'is_single', 'is_feed', 'is_author',
			'is_category', 'is_search', 'is_month', 'is_day', 'is_year', 'is_time', 'is_tag',
			'is_tax', 'is_archive' ];

		foreach ( $tags as $tag ) {

			Functions\when( $tag )->justReturn( in_array( $tag, $true, true ) );
		}
	}

	/**
	 * The owa_cmds.push() arguments in a tag, decoded, in order.
	 */
	protected function pushedCmds( string $tag ): array {

		preg_match_all( '/^owa_cmds\.push\((.*)\);\s*$/m', $tag, $m );

		return array_map( fn( $json ) => json_decode( $json, true ), $m[1] );
	}
}
