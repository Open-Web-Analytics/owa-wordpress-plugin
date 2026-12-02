<?php

namespace owaWp\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use owaWp\rest;
use owaWp\server;

/**
 * Which OWA version the endpoint runs, and what the plugin does with it: the
 * probe, the stored version, the checks after an update, daily and on
 * request, and the notice when a 1.x server becomes 2.x.
 */
class ServerTest extends TestCase {

	const TOKEN = 'AbCdEfGhIjKl0123456789abcdefghijABCDEFGHIJ01';

	private array $options = [];
	private array $transients = [];

	protected function setUp(): void {

		parent::setUp();

		$this->options = [];
		$this->transients = [];

		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias( function ( $name, $value ) { $this->options[ $name ] = $value; return true; } );
		Functions\when( 'get_transient' )->alias( fn( $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias( function ( $name, $value ) { $this->transients[ $name ] = $value; return true; } );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( fn( $path ) => 'https://wp.test/wp-admin/' . $path );
	}

	private function plugin(): \owaWp_plugin {

		$plugin = new \owaWp_plugin();
		$plugin->reloadOptions();

		return $plugin;
	}

	// ---- the probe ------------------------------------------------------------

	public function testOwa2IsA401WithABearerChallenge(): void {

		$this->assertSame( [ 'version' => 2, 'reason' => '' ], server::classify( self::owa2Answer() ) );
	}

	public function testOwa1IsItsEnvelopeWithoutAChallenge(): void {

		$this->assertSame( 1, server::classify( self::owa1Answer( 401 ) )['version'], 'Anonymous visitors may not list sites.' );
		$this->assertSame( 1, server::classify( self::owa1Answer( 403 ) )['version'] );
		$this->assertSame( 1, server::classify( self::owa1Answer( 200 ) )['version'], 'A public install lists them.' );
	}

	public function testANetworkErrorIdentifiesNothing(): void {

		$this->assertSame(
			[ 'version' => 0, 'reason' => 'cURL error 6: Could not resolve host: owa.example.com' ],
			server::classify( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: owa.example.com' ) )
		);
	}

	public function testAnHtml404IdentifiesNothing(): void {

		$this->assertSame(
			[ 'version' => 0, 'reason' => 'HTTP 404, not an answer from the OWA REST API' ],
			server::classify( self::probeResponse( 404, [ 'content-type' => 'text/html' ], '<html><body>Not Found</body></html>' ) )
		);
	}

	public function testOtherAnswersIdentifyNothing(): void {

		$this->assertSame( 0, server::classify( self::probeResponse( 200, [ 'www-authenticate' => 'Bearer realm="OWA"' ], '{}' ) )['version'], 'A challenge without the 401.' );
		$this->assertSame( 0, server::classify( self::probeResponse( 401, [ 'www-authenticate' => 'Basic realm="staging"' ], '<html>401</html>' ) )['version'], 'A proxy\'s login.' );
		$this->assertSame( 0, server::classify( self::probeResponse( 404, [], '{"requestId":"1","httpResponse":{"status_code":404}}' ) )['version'], 'The route is missing.' );
		$this->assertSame( 0, server::classify( self::probeResponse( 200, [], '{"data":[]}' ) )['version'], 'Some other JSON.' );
		$this->assertSame( 0, server::classify( self::probeResponse( 200, [], '' ) )['version'] );
	}

	public function testTheBearerSchemeIsFoundAmongOthers(): void {

		$this->assertTrue( server::hasBearerChallenge( 'Basic realm="x", Bearer realm="OWA"' ) );
		$this->assertTrue( server::hasBearerChallenge( [ 'Basic realm="x"', 'bearer realm="OWA"' ] ), 'One header line each.' );
		$this->assertFalse( server::hasBearerChallenge( 'BearerToken realm="x"' ) );
		$this->assertFalse( server::hasBearerChallenge( '' ) );
	}

	public function testTheProbeSendsOnlyTheInvalidToken(): void {

		$requests = $this->owaServer( self::owa2Answer() );

		$this->assertSame( 2, server::probe( 'http://owa.example.com:8080/owa' )['version'] );

		[ $url, $args ] = $requests[0];

		$this->assertSame( 'http://owa.example.com:8080/owa/api/index.php?owa_rest_params=base/v1/sites', $url, 'The stored scheme, unchanged.' );
		$this->assertSame( 'Bearer owa-version-probe', $args['headers']['Authorization'] );
		$this->assertArrayNotHasKey( 'X-API-KEY', $args['headers'] );
		$this->assertArrayNotHasKey( 'X-SIGNATURE', $args['headers'] );
	}

	// ---- the stored version -----------------------------------------------------

	public function testAFreshInstallHasNoVersionAndALegacyOneIs1(): void {

		$this->assertSame( '', server::storedVersion( false ), 'Never saved.' );
		$this->assertSame( '1', server::storedVersion( [ 'owaEndpoint' => 'https://owa.example.com/' ] ), 'Saved before 2.5.0 without choosing: the old default.' );
		$this->assertSame( '2', server::storedVersion( [ 'owaVersion' => '2' ] ) );
		$this->assertSame( '', server::storedVersion( [ 'owaVersion' => '' ] ) );

		$this->assertSame( 0, $this->plugin()->getOwaVersion() );
	}

	public function testACheckThatFindsNothingKeepsTheVersionBefore(): void {

		$stored = server::applyResult( [ 'owaVersion' => '2' ], 'https://owa.example.com/', [ 'version' => 0, 'reason' => 'HTTP 502, not an answer from the OWA REST API' ], 1700000000 );

		$this->assertSame( '2', $stored['owaVersion'] );
		$this->assertSame( [ 'url' => 'https://owa.example.com/', 'version' => 0, 'reason' => 'HTTP 502, not an answer from the OWA REST API', 'at' => 1700000000 ], $stored['owaVersionCheck'] );
	}

	public function testA1xServerThatBecomes2xFlagsTheNotice(): void {

		$stored = server::applyResult( [ 'owaVersion' => '1', 'apiKey' => 'k', 'authKey' => 'a' ], 'https://owa.example.com/', [ 'version' => 2, 'reason' => '' ], 1 );

		$this->assertSame( '2', $stored['owaVersion'] );
		$this->assertSame( 1, $stored['owaUpgradeNotice'] );
		$this->assertSame( [ 'k', 'a' ], [ $stored['apiKey'], $stored['authKey'] ], 'The 1.x keys are kept.' );

		$with_password = server::applyResult( [ 'owaVersion' => '1', 'appPassword' => self::TOKEN ], 'https://owa.example.com/', [ 'version' => 2, 'reason' => '' ], 1 );
		$this->assertArrayNotHasKey( 'owaUpgradeNotice', $with_password, 'Nothing to add.' );

		$fresh = server::applyResult( [ 'owaVersion' => '' ], 'https://owa.example.com/', [ 'version' => 2, 'reason' => '' ], 1 );
		$this->assertArrayNotHasKey( 'owaUpgradeNotice', $fresh, 'Not an upgrade.' );

		$back = server::applyResult( $stored, 'https://owa1.example.com/', [ 'version' => 1, 'reason' => '' ], 1 );
		$this->assertArrayNotHasKey( 'owaUpgradeNotice', $back );
	}

	public function testASaveChecksANewEndpointOrOneNotIdentified(): void {

		$identified = [ 'owaVersion' => '1', 'owaEndpoint' => 'https://owa.example.com/', 'owaVersionCheck' => [ 'url' => 'https://owa.example.com/', 'version' => 1 ] ];

		$this->assertFalse( server::needsCheck( $identified, 'https://owa.example.com/' ) );
		$this->assertTrue( server::needsCheck( $identified, 'https://other.example.com/' ) );
		$this->assertTrue( server::needsCheck( [ 'owaVersionCheck' => [ 'version' => 0 ] ] + $identified, 'https://owa.example.com/' ) );
		$this->assertTrue( server::needsCheck( [ 'owaEndpoint' => 'https://owa.example.com/' ], 'https://owa.example.com/' ), 'Never checked.' );
		$this->assertFalse( server::needsCheck( $identified, '' ) );
	}

	// ---- saving the endpoint ------------------------------------------------------

	public function testSavingTheEndpointStoresTheVersionFound(): void {

		$this->owaServer( self::owa2Answer() );

		$result = rest::saveSettings( $this->plugin(), [ 'owaEndpoint' => 'https://owa.example.com/' ] );

		$this->assertSame( '2', $this->options['owa_wp']['owaVersion'] );
		$this->assertSame( '2', $result['server']['version'] );
		$this->assertTrue( $result['server']['identified'] );
		$this->assertSame( 'https://owa.example.com/', $this->transients[ server::TRANSIENT ], 'Not checked again today.' );
	}

	public function testSavingAnEndpointThatIsNotIdentifiedShowsOnlyTheEndpoint(): void {

		$this->owaServer( self::probeResponse( 404, [], '<html></html>' ) );

		$result = rest::saveSettings( $this->plugin(), [ 'owaEndpoint' => 'https://owa.example.com/' ] );

		$this->assertTrue( $result['saved'] );
		$this->assertSame( '', $this->options['owa_wp']['owaVersion'] );
		$this->assertSame( [ 'version' => '', 'url' => 'https://owa.example.com/', 'identified' => false, 'reason' => 'HTTP 404, not an answer from the OWA REST API', 'checkedAt' => $result['server']['checkedAt'], 'network' => false ], $result['server'] );
		$this->assertSame( [], $result['notices'], 'The server status says it.' );
	}

	public function testAnUnchangedIdentifiedEndpointIsNotCheckedOnSave(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '1', 'owaEndpoint' => 'https://owa.example.com/', 'owaVersionCheck' => [ 'url' => 'https://owa.example.com/', 'version' => 1, 'reason' => '', 'at' => 1 ] ];
		$requests = $this->owaServer( self::owa2Answer() );

		rest::saveSettings( $this->plugin(), [ 'owaEndpoint' => 'https://owa.example.com/', 'trackClicks' => false ] );

		$this->assertCount( 0, $requests );
		$this->assertSame( '1', $this->options['owa_wp']['owaVersion'] );
	}

	public function testTheVersionCannotBeSetFromThePage(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '1', 'owaEndpoint' => 'https://owa.example.com/', 'owaVersionCheck' => [ 'url' => 'https://owa.example.com/', 'version' => 1, 'reason' => '', 'at' => 1 ] ];

		rest::saveSettings( $this->plugin(), [ 'owaVersion' => '2' ] );

		$this->assertSame( '1', $this->options['owa_wp']['owaVersion'] );
	}

	public function testSavingAnApplicationPasswordEndsTheUpgradeNotice(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '2', 'owaUpgradeNotice' => 1, 'owaEndpoint' => 'https://owa.example.com/', 'owaVersionCheck' => [ 'url' => 'https://owa.example.com/', 'version' => 2, 'reason' => '', 'at' => 1 ] ];

		rest::saveSettings( $this->plugin(), [ 'appPassword' => self::TOKEN ] );

		$this->assertArrayNotHasKey( 'owaUpgradeNotice', $this->options['owa_wp'] );
	}

	// ---- what each version's page shows ---------------------------------------------

	public function testEachVersionIsGivenItsOwnSetupNotices(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '2', 'owaEndpoint' => 'https://owa.example.com/' ];
		$this->assertSame( [ 'Enter your OWA Endpoint and an Application Password to load the list of Observation Profiles from OWA.' ], rest::settingsPayload( $this->plugin() )['notices'] );

		$this->options['owa_wp'] = [ 'owaVersion' => '1', 'owaEndpoint' => 'https://owa.example.com/' ];
		$this->assertSame( [ 'Enter your OWA Endpoint, API Key and Secret Auth Key to load the list of websites from OWA.' ], rest::settingsPayload( $this->plugin() )['notices'] );
	}

	public function testOnTheDashboardAnUnidentifiedServerIsSaidSo(): void {

		$this->assertSame( [ 'Enter the URL of your OWA server as the OWA Endpoint under OWA > Settings.' ], $this->makePlugin( [ 'owaVersion' => '' ] )->setupNotices() );
		$this->assertSame( [ 'No OWA server could be identified at https://owa.example.com/. Check the OWA Endpoint under OWA > Settings.' ],
			$this->makePlugin( [ 'owaVersion' => '', 'owaEndpoint' => 'https://owa.example.com/' ] )->setupNotices() );
	}

	public function testThePageSaysWhenTheVersionShownWasFoundBefore(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '1', 'owaEndpoint' => 'https://owa.example.com/', 'owaVersionCheck' => [ 'url' => 'https://owa.example.com/', 'version' => 0, 'reason' => 'cURL error 28: timed out', 'at' => 5 ] ];

		$server = rest::settingsPayload( $this->plugin() )['server'];

		$this->assertSame( [ '1', false, 'cURL error 28: timed out', 5 ], [ $server['version'], $server['identified'], $server['reason'], $server['checkedAt'] ] );
	}

	// ---- checking again ---------------------------------------------------------------

	public function testCheckAgainChecksNowAndPurgesWhenTheTagChanges(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '1', 'owaEndpoint' => 'https://owa.example.com/', 'siteId' => 'abc123', 'apiKey' => 'k', 'authKey' => 'a' ];
		$this->transients[ server::TRANSIENT ] = 'https://owa.example.com/';
		$this->owaServer( self::owa2Answer() );

		Actions\expectDone( \owaWp\cache::TAG_CHANGED )->once();

		$result = rest::checkServer( $this->plugin() );

		$this->assertTrue( $result['checked'] );
		$this->assertSame( '2', $result['server']['version'] );
		$this->assertSame( 'k', $this->options['owa_wp']['apiKey'], 'The 1.x key is not deleted.' );
	}

	public function testTheCheckRouteNeedsManageOptions(): void {

		$routes = [];

		Functions\when( 'register_rest_route' )->alias( function ( $namespace, $route, $handlers ) use ( &$routes ) {
			foreach ( $handlers as $handler ) {
				$routes[ $handler['methods'] . ' ' . $route ] = $handler['permission_callback'];
			}
		} );

		rest::registerRoutes( new \owaWp_plugin() );

		Functions\when( 'current_user_can' )->alias( fn( $capability ) => $capability === 'manage_options' );
		$this->assertTrue( $routes['POST /server']() );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertFalse( $routes['POST /server']() );
	}

	public function testAdminPagesCheckAtMostOnceADay(): void {

		$this->options[ server::VERSION_OPTION ] = OWA_WP_VERSION;
		$this->options['owa_wp'] = [ 'owaVersion' => '1', 'owaEndpoint' => 'https://owa.example.com/' ];
		$requests = $this->owaServer( self::owa1Answer() );

		$plugin = $this->plugin();

		server::onAdminInit( $plugin );
		server::onAdminInit( $plugin );

		$this->assertCount( 1, $requests );
		$this->assertSame( 1, $this->options['owa_wp']['owaVersionCheck']['version'] );
	}

	public function testOnlyAdministratorsPageLoadsCheck(): void {

		$this->options[ server::VERSION_OPTION ] = OWA_WP_VERSION;
		$this->options['owa_wp'] = [ 'owaVersion' => '1', 'owaEndpoint' => 'https://owa.example.com/' ];
		$requests = $this->owaServer( self::owa1Answer() );

		Functions\when( 'current_user_can' )->justReturn( false );
		server::onAdminInit( $this->plugin() );

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( true );
		server::onAdminInit( $this->plugin() );

		$this->assertCount( 0, $requests );
	}

	public function testNetworkModeIsNeverChecked(): void {

		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_site_option' )->justReturn( [ 'owaEndpoint' => 'https://owa.example.com/', 'appPassword' => self::TOKEN ] );
		$this->options[ server::VERSION_OPTION ] = OWA_WP_VERSION;
		$this->options['owa_wp'] = [ 'owaVersion' => '1', 'owaEndpoint' => 'https://own.example.com/' ];
		$requests = $this->owaServer( self::owa1Answer() );

		$plugin = $this->plugin();
		server::onAdminInit( $plugin );

		$this->assertCount( 0, $requests );
		$this->assertSame( 2, $plugin->getOwaVersion(), 'The network\'s server is 2.x.' );
	}

	// ---- updating from 2.4 --------------------------------------------------------------

	public function testAnUpdateReplacesTheChosenVersionWithTheDetectedOne(): void {

		// left on 1 (never saved) against a 2.x server: its site list was broken
		$this->options['owa_wp'] = [ 'owaEndpoint' => 'https://owa.example.com/', 'apiKey' => 'k', 'authKey' => 'a', 'siteId' => 'abc123' ];
		$this->owaServer( self::owa2Answer() );

		$plugin = $this->plugin();
		$this->assertSame( 1, $plugin->getOwaVersion(), 'Until an administrator loads a page, the tag stays as it was.' );

		server::onAdminInit( $plugin );

		$this->assertSame( OWA_WP_VERSION, $this->options[ server::VERSION_OPTION ] );
		$this->assertSame( '2', $this->options['owa_wp']['owaVersion'] );
		$this->assertSame( 1, $this->options['owa_wp']['owaUpgradeNotice'] );
		$this->assertSame( 2, $plugin->getOwaVersion() );
	}

	public function testAnUpdateKeepsTheChosenVersionWhenTheServerIsNotIdentified(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '2', 'owaEndpoint' => 'https://owa.example.com/', 'appPassword' => self::TOKEN ];
		$this->owaServer( new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) );

		server::onAdminInit( $this->plugin() );

		$this->assertSame( '2', $this->options['owa_wp']['owaVersion'] );
		$this->assertSame( 0, $this->options['owa_wp']['owaVersionCheck']['version'] );

		// never chosen: the old default
		unset( $this->options[ server::VERSION_OPTION ] );
		$this->options['owa_wp'] = [ 'owaEndpoint' => 'https://owa.example.com/' ];

		server::onAdminInit( $this->plugin() );

		$this->assertSame( '1', $this->options['owa_wp']['owaVersion'] );
	}

	public function testAnUpdateWithoutAnEndpointLeavesNoVersion(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '1', 'enable' => 1 ];
		$requests = $this->owaServer( self::owa1Answer() );

		server::onAdminInit( $this->plugin() );

		$this->assertCount( 0, $requests );
		$this->assertSame( '', $this->options['owa_wp']['owaVersion'] );
	}

	public function testAFreshInstallRecordsTheUpdateAndChecksNothing(): void {

		$requests = $this->owaServer( self::owa2Answer() );

		server::onAdminInit( $this->plugin() );

		$this->assertCount( 0, $requests );
		$this->assertSame( OWA_WP_VERSION, $this->options[ server::VERSION_OPTION ] );
		$this->assertArrayNotHasKey( 'owa_wp', $this->options );
	}

	public function testTheHeaderVersionIsTheOneTheMigrationRecords(): void {

		preg_match( '/^Version:\s*(\S+)$/m', file_get_contents( dirname( __DIR__ ) . '/owa-plugin.php' ), $m );

		$this->assertSame( $m[1], OWA_WP_VERSION );
	}

	// ---- the upgrade notice ---------------------------------------------------------------

	private function noticeOn( string $screen ): string {

		Functions\when( 'get_current_screen' )->justReturn( (object) [ 'id' => $screen ] );
		Functions\when( 'wp_create_nonce' )->justReturn( 'n0nce' );

		ob_start();
		server::showUpgradeNotice( $this->plugin() );

		return ob_get_clean();
	}

	public function testTheUpgradeNoticeShowsOnTheDashboardPluginsAndSettings(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '2', 'owaUpgradeNotice' => 1, 'owaEndpoint' => 'https://owa.example.com/', 'siteId' => 'abc123' ];

		foreach ( [ 'dashboard', 'plugins', 'toplevel_page_owa-wordpress' ] as $screen ) {

			$html = $this->noticeOn( $screen );

			$this->assertStringContainsString( 'class="notice notice-warning is-dismissible owa-wp-server-notice"', $html, $screen );
			$this->assertStringContainsString( 'Your OWA server is now version 2. <a href="https://wp.test/wp-admin/admin.php?page=owa-wordpress">Add an application password</a>', $html, $screen );
		}

		$this->assertSame( '', $this->noticeOn( 'edit-post' ) );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( '', $this->noticeOn( 'dashboard' ), 'Only for those who can add one.' );
	}

	public function testWithoutTheFlagThereIsNoUpgradeNotice(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '2', 'owaEndpoint' => 'https://owa.example.com/' ];

		$this->assertSame( '', $this->noticeOn( 'dashboard' ) );
	}

	public function testTheUpgradeNoticeReplacesTheSetupNoticeOnTheDashboard(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '2', 'owaUpgradeNotice' => 1, 'owaEndpoint' => 'https://owa.example.com/', 'siteId' => 'abc123' ];
		Functions\when( 'get_current_screen' )->justReturn( (object) [ 'id' => 'dashboard' ] );

		ob_start();
		$this->plugin()->showNag();

		$this->assertSame( '', ob_get_clean() );
	}

	public function testDismissingTheUpgradeNoticeClearsIt(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '2', 'owaUpgradeNotice' => 1 ];

		Functions\expect( 'check_ajax_referer' )->once()->with( server::DISMISS_ACTION );
		Functions\expect( 'wp_send_json_success' )->once();

		server::dismissUpgradeNotice();

		$this->assertSame( [ 'owaVersion' => '2' ], $this->options['owa_wp'] );
	}

	public function testOnlyAdministratorsCanDismissIt(): void {

		$this->options['owa_wp'] = [ 'owaVersion' => '2', 'owaUpgradeNotice' => 1 ];

		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_send_json_error' )->once()->andReturnUsing( function () { throw new \RuntimeException( 'sent' ); } );

		try {

			server::dismissUpgradeNotice();

		} catch ( \RuntimeException $e ) {}

		$this->assertSame( 1, $this->options['owa_wp']['owaUpgradeNotice'] );
	}
}
