<?php

namespace owaWp\Tests\Integration;

use owaWp\client;
use owaWp\rest;
use owaWp\server;
use owaWp\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The contract between the plugin and an OWA 1.x server, in raw requests:
 * what owaWp\client, server::probe() and rest::normalizeEndpoint() assume.
 * A failure here means the server changed under the plugin.
 *
 * Needs OWA_URL, OWA_API_KEY, OWA_AUTH_KEY and OWA_SITE_ID.
 */
#[Group( 'owa1' )]
class RestContract1xTest extends TestCase {

	use RealHttp;

	protected function setUp(): void {

		parent::setUp();

		foreach ( [ 'OWA_URL', 'OWA_API_KEY', 'OWA_AUTH_KEY', 'OWA_SITE_ID' ] as $name ) {

			if ( ! getenv( $name ) ) {

				$this->markTestSkipped( "$name is not set; these tests need a running OWA 1.x server." );
			}
		}
	}

	private static function sitesUrl(): string {

		return getenv( 'OWA_URL' ) . client::SITES_PATH;
	}

	private static function signed( string $url, string $auth_key, ?string $date = null ): array {

		return self::rawGet( $url, [
			'X-API-KEY'   => getenv( 'OWA_API_KEY' ),
			'X-SIGNATURE' => client::signature( $url, getenv( 'OWA_API_KEY' ), $auth_key, $date ),
		] );
	}

	public function testASignedRequestListsTheSites(): void {

		$rows = $this->assertSitesAnswer( self::signed( self::sitesUrl(), getenv( 'OWA_AUTH_KEY' ) ) );

		$this->assertStringContainsString( 'wp.example.test', implode( ' ', array_column( $rows, 'domain' ) ) );
	}

	public function testTheSignatureCoversTheAuthKey(): void {

		$this->assertRefused( self::signed( self::sitesUrl(), 'not-the-auth-key' ) );
	}

	public function testTheSignatureCoversTheDate(): void {

		$this->assertRefused( self::signed( self::sitesUrl(), getenv( 'OWA_AUTH_KEY' ), '20000101' ) );
	}

	public function testTheSignatureCoversTheUrl(): void {

		// signed for another route, sent to the sites route
		$answer = self::rawGet( self::sitesUrl(), [
			'X-API-KEY'   => getenv( 'OWA_API_KEY' ),
			'X-SIGNATURE' => client::signature( getenv( 'OWA_URL' ) . 'api/index.php?owa_rest_params=base/v1/other', getenv( 'OWA_API_KEY' ), getenv( 'OWA_AUTH_KEY' ) ),
		] );

		$this->assertRefused( $answer );
	}

	public function testAnUnsignedRequestIsRefused(): void {

		$this->assertRefused( self::rawGet( self::sitesUrl() ) );
	}

	/**
	 * server::classify() reads 1.x from the absence of 2.x's marks: no
	 * {data, error} envelope and no Bearer challenge.
	 */
	public function testTheProbeAnswerCarriesNo2xMark(): void {

		$answer = self::rawGet( getenv( 'OWA_URL' ) . server::PROBE_PATH, [ 'Authorization' => 'Bearer ' . server::PROBE_TOKEN ] );

		$this->assertFalse( server::isV2Envelope( $answer['body'] ), substr( $answer['body'], 0, 300 ) );
		$this->assertFalse( server::hasBearerChallenge( $answer['headers']['www-authenticate'] ?? '' ) );
		$this->assertNotContains( $answer['status'], [ 408, 429 ], 'Not an answer the probe retries.' );
		$this->assertLessThan( 500, $answer['status'], 'Not an answer the probe retries.' );
	}

	public function testTheTrackerTheEndpointCheckLooksForIsServed(): void {

		$answer = self::rawGet( getenv( 'OWA_URL' ) . rest::TRACKER_PATH );

		$this->assertSame( 200, $answer['status'], 'rest::normalizeEndpoint() refuses an endpoint without it.' );
	}
}
