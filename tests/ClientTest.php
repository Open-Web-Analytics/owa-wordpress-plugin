<?php

namespace owaWp\Tests;

use Brain\Monkey\Functions;
use owaWp\client;

/**
 * owaWp\client against canned wp_remote_get() answers. The live servers'
 * side of the contract is in tests/Integration/RestContractTest.php.
 */
class ClientTest extends TestCase {

	const ENDPOINT = 'https://owa.example.com/owa/';

	private array $sent = [];

	private function answer( int $code, string $body = '', array $headers = [] ): void {

		Functions\when( 'wp_remote_get' )->alias( function ( $url, $args ) use ( $code, $body, $headers ) {
			$this->sent[] = [ 'url' => $url, 'args' => $args ];
			return [ 'response' => [ 'code' => $code ], 'headers' => $headers, 'body' => $body ];
		} );
	}

	private static function v1(): client {

		return new client( [ 'instance_url' => self::ENDPOINT, 'credentials' => [ 'api_key' => 'k', 'auth_key' => 'a' ] ] );
	}

	private static function v2( string $endpoint = self::ENDPOINT, bool $insecure = false ): client {

		return new client( [ 'instance_url' => $endpoint, 'credentials' => [ 'app_password' => 'pw' ], 'allow_insecure_app_password' => $insecure ] );
	}

	/**
	 * The value OWA 1.x computes in owa_auth::isRequestSignatureValid(), and
	 * what SDK 1.2 sent for the same input.
	 */
	public function testTheSignatureIsOwas(): void {

		$this->assertSame(
			base64_encode( hash( 'sha256', 'OWASIGNATUREkhttps://owa.example.com/owa/api/index.php?owa_rest_params=base/v1/sites20261219a' ) ),
			client::signature( 'https://owa.example.com/owa/api/index.php?owa_rest_params=base/v1/sites', 'k', 'a', '20261219' )
		);
	}

	public function testA1xRequestIsSignedOverTheUrlItIsSentTo(): void {

		$this->answer( 200, '{"data":[]}' );

		self::v1()->listSites();

		$this->assertSame( self::ENDPOINT . client::SITES_PATH, $this->sent[0]['url'] );
		$headers = $this->sent[0]['args']['headers'];
		$this->assertSame( 'k', $headers['X-API-KEY'] );
		$this->assertSame( client::signature( $this->sent[0]['url'], 'k', 'a' ), $headers['X-SIGNATURE'] );
		$this->assertArrayNotHasKey( 'Authorization', $headers );
	}

	public function testAnApplicationPasswordWinsOverTheKeys(): void {

		$this->answer( 200, '{"data":[]}' );

		( new client( [ 'instance_url' => self::ENDPOINT, 'credentials' => [ 'app_password' => 'pw', 'api_key' => 'k', 'auth_key' => 'a' ] ] ) )->listSites();

		$this->assertSame( 'Bearer pw', $this->sent[0]['args']['headers']['Authorization'] );
		$this->assertArrayNotHasKey( 'X-SIGNATURE', $this->sent[0]['args']['headers'] );
	}

	public function testRedirectsAreNotFollowed(): void {

		$this->answer( 200, '{"data":[]}' );

		self::v2()->listSites();

		$this->assertSame( 0, $this->sent[0]['args']['redirection'] );
	}

	public function testTheEndpointGetsItsTrailingSlash(): void {

		$this->answer( 200, '{"data":[]}' );

		self::v2( 'https://owa.example.com/owa' )->listSites();

		$this->assertSame( 'https://owa.example.com/owa/' . client::SITES_PATH, $this->sent[0]['url'] );
	}

	public function testTheRowsAreTheEnvelopesData(): void {

		$rows = [ 'OWA-1' => [ 'site_id' => 'OWA-1', 'domain' => 'https://wp.test', 'property_name' => 'WP' ] ];
		$this->answer( 200, json_encode( [ 'requestId' => 'x', 'httpResponse' => 200, 'error' => [], 'data' => $rows ] ) );

		$client = self::v2();

		$this->assertSame( $rows, $client->listSites() );
		$this->assertSame( [], $client->getLastErrors() );
	}

	public function testThe2xErrorStringIsReported(): void {

		$this->answer( 401, '{"data":null,"error":"Invalid application password."}' );

		$client = self::v2();

		$this->assertNull( $client->listSites() );
		$this->assertSame( [ 'Invalid application password.' ], $client->getLastErrors() );
	}

	public function testThe1xErrorListIsReported(): void {

		$this->answer( 403, '{"requestId":"x","httpResponse":403,"error":{"auth":["Bad signature","Retry"]},"data":null}' );

		$client = self::v1();

		$this->assertNull( $client->listSites() );
		$this->assertSame( [ 'Bad signature', 'Retry' ], $client->getLastErrors() );
	}

	public function testWithoutAnEnvelopeTheStatusIsReported(): void {

		$this->answer( 502, '<html>Bad Gateway</html>' );

		$client = self::v2();

		$this->assertNull( $client->listSites() );
		$this->assertSame( [ 'HTTP 502' ], $client->getLastErrors() );
	}

	public function testARedirectIsAFailure(): void {

		$this->answer( 301, '', [ 'location' => 'https://elsewhere.example.com/' ] );

		$client = self::v2();

		$this->assertNull( $client->listSites() );
		$this->assertSame( [ 'HTTP 301' ], $client->getLastErrors() );
	}

	public function testATransportFailureIsReported(): void {

		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ) );

		$client = self::v2();

		$this->assertNull( $client->listSites() );
		$this->assertSame( [ 'cURL error 6: Could not resolve host' ], $client->getLastErrors() );
	}

	public function testAnApplicationPasswordIsNotSentOverHttp(): void {

		Functions\expect( 'wp_remote_get' )->never();

		$client = self::v2( 'http://owa.example.com/' );

		$this->assertNull( $client->listSites() );
		$this->assertSame( [ 'Application password not sent: the OWA Server Endpoint is not https' ], $client->getLastErrors() );
	}

	public function testHttpCanBeAllowed(): void {

		$this->answer( 200, '{"data":[]}' );

		$this->assertSame( [], self::v2( 'http://owa.example.com/', true )->listSites() );
	}

	public function testWithoutCredentialsNothingIsSent(): void {

		Functions\expect( 'wp_remote_get' )->never();

		$client = new client( [ 'instance_url' => self::ENDPOINT, 'credentials' => [ 'api_key' => 'k' ] ] );

		$this->assertNull( $client->listSites() );
	}

	public function testErrorsAreClearedByTheNextRequest(): void {

		$client = self::v2();

		$this->answer( 500 );
		$client->listSites();

		$this->answer( 200, '{"data":[]}' );
		$client->listSites();

		$this->assertSame( [], $client->getLastErrors() );
	}
}
