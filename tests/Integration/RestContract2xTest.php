<?php

namespace owaWp\Tests\Integration;

use owaWp\client;
use owaWp\rest;
use owaWp\server;
use owaWp\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The contract between the plugin and an OWA 2.x server, in raw requests:
 * what owaWp\client, server::probe() and rest::normalizeEndpoint() assume.
 * A failure here means the server changed under the plugin.
 *
 * Needs OWA_URL, OWA_APP_PASSWORD and OWA_SITE_ID, with application passwords
 * allowed over http when OWA_URL is http (CI).
 */
#[Group( 'owa2' )]
class RestContract2xTest extends TestCase {

	use RealHttp;

	protected function setUp(): void {

		parent::setUp();

		foreach ( [ 'OWA_URL', 'OWA_APP_PASSWORD', 'OWA_SITE_ID' ] as $name ) {

			if ( ! getenv( $name ) ) {

				$this->markTestSkipped( "$name is not set; these tests need a running OWA 2.x server." );
			}
		}
	}

	private static function sitesUrl(): string {

		return getenv( 'OWA_URL' ) . client::SITES_PATH;
	}

	public function testAnApplicationPasswordListsTheProfiles(): void {

		$rows = $this->assertSitesAnswer( self::rawGet( self::sitesUrl(), [ 'Authorization' => 'Bearer ' . getenv( 'OWA_APP_PASSWORD' ) ] ) );

		foreach ( $rows as $row ) {

			$this->assertArrayHasKey( 'property_name', $row, 'The picker labels a Profile with its Property\'s name.' );
			$this->assertTrue( $row['property_name'] === null || is_string( $row['property_name'] ) );
		}
	}

	public function testTheProfileIdsAreBundleFileNames(): void {

		$rows = $this->assertSitesAnswer( self::rawGet( self::sitesUrl(), [ 'Authorization' => 'Bearer ' . getenv( 'OWA_APP_PASSWORD' ) ] ) );

		foreach ( array_column( $rows, 'site_id' ) as $id ) {

			$this->assertMatchesRegularExpression( \owaWp_plugin::BUNDLE_SITE_ID_PATTERN, $id, 'The 2.x tag loads public/tracker/<site_id>.js.' );
		}
	}

	public function testAnUnknownApplicationPasswordIsRefused(): void {

		// well formed, so OWA looks it up
		$this->assertRefused( self::rawGet( self::sitesUrl(), [ 'Authorization' => 'Bearer ' . str_repeat( 'Z', 44 ) ] ) );
	}

	public function testTheLegacyKeysAreRefused(): void {

		// why 2.x mode asks for an application password
		$url = self::sitesUrl();

		$this->assertRefused( self::rawGet( $url, [
			'X-API-KEY'   => getenv( 'OWA_API_KEY' ) ?: 'key',
			'X-SIGNATURE' => client::signature( $url, getenv( 'OWA_API_KEY' ) ?: 'key', getenv( 'OWA_AUTH_KEY' ) ?: 'auth' ),
		] ) );
	}

	/**
	 * server::classify() reads 2.x from either mark: the {data, error}
	 * envelope, or a 401 with a Bearer challenge. 2.x sends both.
	 */
	public function testTheProbeAnswerCarriesBoth2xMarks(): void {

		$answer = self::rawGet( getenv( 'OWA_URL' ) . server::PROBE_PATH, [ 'Authorization' => 'Bearer ' . server::PROBE_TOKEN ] );

		$this->assertSame( 401, $answer['status'], substr( $answer['body'], 0, 300 ) );
		$this->assertTrue( server::hasBearerChallenge( $answer['headers']['www-authenticate'] ?? '' ), 'WWW-Authenticate: ' . ( $answer['headers']['www-authenticate'] ?? '(none)' ) );
		$this->assertTrue( server::isV2Envelope( $answer['body'] ), substr( $answer['body'], 0, 300 ) );
	}

	public function testTheTrackerTheEndpointCheckLooksForIsServed(): void {

		$answer = self::rawGet( getenv( 'OWA_URL' ) . rest::TRACKER_PATH );

		$this->assertSame( 200, $answer['status'], 'rest::normalizeEndpoint() refuses an endpoint without it.' );
	}
}
