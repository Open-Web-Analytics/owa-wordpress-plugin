<?php

namespace owaWp\Tests\Integration;

use Brain\Monkey\Functions;

/**
 * wp_remote_get() over a real HTTP request, in the shape the plugin reads
 * (response code, lower-case header names, body), for tests against a live
 * OWA server without WordPress.
 */
trait RealHttp {

	protected function realWpRemoteGet(): void {

		Functions\when( 'wp_remote_get' )->alias( function ( $url, $args = [] ) {

			$headers = '';

			foreach ( (array) ( $args['headers'] ?? [] ) as $name => $value ) {

				$headers .= "$name: $value\r\n";
			}

			$body = @file_get_contents( $url, false, stream_context_create( [ 'http' => [
				'ignore_errors' => true,
				'header'        => $headers,
				'timeout'       => (float) ( $args['timeout'] ?? 5 ),
				// as WordPress does: 'redirection' => 0 returns the 3xx itself
				'follow_location' => ( $args['redirection'] ?? 5 ) > 0 ? 1 : 0,
				// as WordPress sends one
				'user_agent'    => 'WordPress/6.8; https://wp.example.test',
			] ] ) );

			if ( $body === false || empty( $http_response_header ) ) {

				return new \WP_Error( 'http_request_failed', "GET $url failed" );
			}

			preg_match( '#^HTTP/\S+ (\d{3})#', $http_response_header[0], $m );
			$response_headers = [];

			foreach ( array_slice( $http_response_header, 1 ) as $line ) {

				if ( str_contains( $line, ':' ) ) {

					[ $name, $value ] = explode( ':', $line, 2 );
					$response_headers[ strtolower( trim( $name ) ) ] = trim( $value );
				}
			}

			return [ 'response' => [ 'code' => (int) $m[1] ], 'headers' => $response_headers, 'body' => (string) $body ];
		} );
	}

	/**
	 * A GET as the plugin sends it (no redirects followed), with the answer
	 * read as the plugin reads it.
	 *
	 * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
	 */
	protected static function rawGet( string $url, array $headers = [] ): array {

		$lines = '';

		foreach ( $headers + [ 'Accept' => 'application/json' ] as $name => $value ) {

			$lines .= "$name: $value\r\n";
		}

		$body = @file_get_contents( $url, false, stream_context_create( [ 'http' => [
			'ignore_errors'   => true,
			'follow_location' => 0,
			'header'          => $lines,
			'timeout'         => 10,
			'user_agent'      => 'WordPress/6.8; https://wp.example.test',
		] ] ) );

		self::assertNotEmpty( $http_response_header ?? [], "GET $url got no answer" );

		preg_match( '#^HTTP/\S+ (\d{3})#', $http_response_header[0], $m );
		$response_headers = [];

		foreach ( array_slice( $http_response_header, 1 ) as $line ) {

			if ( str_contains( $line, ':' ) ) {

				[ $name, $value ] = explode( ':', $line, 2 );
				$response_headers[ strtolower( trim( $name ) ) ] = trim( $value );
			}
		}

		return [ 'status' => (int) $m[1], 'headers' => $response_headers, 'body' => (string) $body, 'json' => json_decode( (string) $body, true ) ];
	}

	/**
	 * The parts of a sites-route answer the picker reads: a JSON object whose
	 * 'data' is the rows, each with a string site_id and domain.
	 *
	 * @return array<int|string, array<string, mixed>> the rows
	 */
	protected function assertSitesAnswer( array $answer ): array {

		$this->assertSame( 200, $answer['status'], 'GET base/v1/sites: ' . substr( $answer['body'], 0, 300 ) );
		$this->assertIsArray( $answer['json'], 'The answer is JSON.' );
		$this->assertArrayHasKey( 'data', $answer['json'], 'The rows are the envelope\'s data.' );
		$this->assertIsArray( $answer['json']['data'] );
		$this->assertNotEmpty( $answer['json']['data'], 'The install has a site.' );

		foreach ( $answer['json']['data'] as $row ) {

			$this->assertIsArray( $row );
			$this->assertIsString( $row['site_id'] ?? null, 'Each row has a site_id: ' . json_encode( $row ) );
			$this->assertIsString( $row['domain'] ?? null, 'Each row has a domain: ' . json_encode( $row ) );
		}

		$this->assertContains( getenv( 'OWA_SITE_ID' ), array_column( $answer['json']['data'], 'site_id' ) );

		return $answer['json']['data'];
	}

	/**
	 * A refused request: a 4xx (not a redirect to a login screen, not a 5xx)
	 * whose envelope says why, and no rows.
	 */
	protected function assertRefused( array $answer ): void {

		$this->assertGreaterThanOrEqual( 400, $answer['status'], substr( $answer['body'], 0, 300 ) );
		$this->assertLessThan( 500, $answer['status'], substr( $answer['body'], 0, 300 ) );
		$this->assertIsArray( $answer['json'], 'A refusal is JSON too.' );
		$this->assertNotEmpty( $answer['json']['error'] ?? null, 'The envelope says why; the picker shows it.' );
		$this->assertEmpty( $answer['json']['data'] ?? null );
	}
}
