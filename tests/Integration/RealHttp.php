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
}
