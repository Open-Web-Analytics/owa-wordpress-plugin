<?php

namespace owaWp\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * 2.x mode: the Profile's tracking bundle, an application password for the
 * Website ID list, and none of the tag options the OWA server now owns.
 */
class OwaV2Test extends TestCase {

	const TOKEN = 'AbCdEfGhIjKl0123456789abcdefghijABCDEFGHIJ01';

	private function v2( array $options = [] ): \owaWp_plugin {

		return $this->makePlugin( $options + [
			'owaVersion'  => '2',
			'owaEndpoint' => 'https://owa.example.com/',
			'siteId'      => 'OWA-9b62dc7ce78a6934',
		] );
	}

	private function renderTag( \owaWp_plugin $plugin ): string {

		ob_start();
		$plugin->insertTrackingTag();

		return ob_get_clean();
	}

	public function testTagLoadsTheProfilesBundle(): void {

		$tag = $this->v2()->getBundleSnippet( '' );

		$this->assertStringContainsString( '<script async src="https://owa.example.com/public/tracker/OWA-9b62dc7ce78a6934.js"></script>', $tag );
		$this->assertStringContainsString( '<link rel="preconnect" href="https://owa.example.com">', $tag );
		$this->assertStringContainsString( '<script>var owa_cmds = owa_cmds || [];', $tag );
		$this->assertStringNotContainsString( 'owa.tracker.js', $tag );
	}

	public function testThePageAddsOnlyPageLevelCommands(): void {

		$this->stubConditionals( [ 'is_single' ] );
		Functions\when( 'wp_title' )->justReturn( 'Post' );

		// 1.x tag options still stored from before the switch
		$plugin = $this->v2( [ 'trackClicks' => true, 'trackDomstreams' => true, 'debug' => true ] );

		$cmds = $this->pushedCmds( $this->renderTag( $plugin ) );

		$this->assertSame( [ [ 'setPageType', 'Post' ], [ 'setPageTitle', 'Post' ] ], $cmds,
			'The bundle sets the site ID, the Profile\'s features and the page view.' );
	}

	public function testUserNameIsSentWhenNamedUsersAreTracked(): void {

		$this->stubConditionals( [ 'is_single' ] );
		Functions\when( 'wp_title' )->justReturn( 'Post' );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) [ 'user_login' => 'editor1' ] );

		$cmds = $this->pushedCmds( $this->renderTag( $this->v2( [ 'trackNamedUsers' => true ] ) ) );

		$this->assertContains( [ 'setUserName', 'editor1' ], $cmds );
	}

	public function testAdminPagesAreNeverTagged(): void {

		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'get_current_screen' )->justReturn( (object) [ 'id' => 'dashboard' ] );

		$this->assertSame( '', $this->renderTag( $this->v2( [ 'trackAdminPages' => true ] ) ) );
	}

	public function testAdminHeadIsNotHookedEvenWithTheOldSettingStored(): void {

		Functions\when( 'get_option' )->justReturn( [
			'enable' => 1, 'owaVersion' => '2', 'trackAdminPages' => 1,
			'owaEndpoint' => 'https://owa.example.com/', 'siteId' => 'OWA-9b62dc7ce78a6934',
		] );

		$hooked = [];
		Actions\expectAdded( 'admin_head' )->zeroOrMoreTimes()->whenHappen( function ( $callback ) use ( &$hooked ) { $hooked[] = $callback[1]; } );

		$this->makePlugin()->_init();

		$this->assertNotContains( 'insertTrackingTag', $hooked );
	}

	public function testASiteIdThatCannotBeABundleFileGetsNoTag(): void {

		$this->stubConditionals( [ 'is_single' ] );
		Functions\when( 'wp_title' )->justReturn( 'Post' );

		$this->assertSame( '', $this->renderTag( $this->v2( [ 'siteId' => '../owa-config' ] ) ) );
	}

	/**
	 * An excluded logged-in user gets the tracker, paused before anything is
	 * sent: OWA's overlays (the heatmap, the Domstream player) start from the
	 * tracker, so without it they never open for the site's own admins.
	 */
	public function testAnExcludedLoggedInUserGetsAPausedTrackerInBothVersions(): void {

		$this->stubConditionals( [ 'is_single' ] );
		Functions\when( 'wp_title' )->justReturn( 'Post' );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) [ 'user_login' => 'editor1' ] );

		$v2  = $this->renderTag( $this->v2( [ 'excludeLoggedInUsers' => true, 'trackNamedUsers' => true ] ) );
		$cmd = array_column( $this->pushedCmds( $v2 ), 0 );

		$this->assertStringContainsString( 'https://owa.example.com/public/tracker/OWA-9b62dc7ce78a6934.js', $v2 );
		$this->assertSame( 'pause', $cmd[0], 'Queued before the bundle\'s page view.' );
		$this->assertNotContains( 'setUserName', $cmd, 'Nothing is sent, so there is no user to name.' );

		$v1  = $this->renderTag( $this->makePlugin( [ 'owaEndpoint' => 'https://owa.example.com/', 'siteId' => 'abc123', 'excludeLoggedInUsers' => true ] ) );
		$cmd = array_column( $this->pushedCmds( $v1 ), 0 );

		$this->assertSame( 'pause', $cmd[0] );
		$this->assertLessThan( array_search( 'trackPageView', $cmd ), array_search( 'pause', $cmd ) );

		$this->assertNotContains( 'pause', array_column( $this->pushedCmds( $this->renderTag( $this->v2() ) ), 0 ),
			'Logged-in users are tracked unless excluded.' );
	}

	public function testTheApplicationPasswordGoesToTheSdk(): void {

		$plugin = $this->v2( [ 'appPassword' => self::TOKEN, 'apiKey' => 'legacy-key', 'authKey' => 'legacy-auth' ] );

		$this->assertTrue( $plugin->isOwaSdkReady() );

		$plugin->initOwaSdk();

		$credentials = $plugin->owaSdk->createSites()->getCredentials();

		$this->assertSame( self::TOKEN, $credentials['app_password'] );
		$this->assertSame( '', $credentials['api_key'], 'The 1.x keys are not sent in 2.x mode.' );
	}

	public function testAnHttpEndpointIsReportedUnderThePicker(): void {

		$plugin = $this->v2( [ 'owaEndpoint' => 'http://owa.example.com/', 'appPassword' => self::TOKEN ] );
		$plugin->initOwaSdk();

		$previous = ini_set( 'error_log', '/dev/null' );

		try {

			$sites = $plugin->getSitesFromOwa();

		} finally {

			ini_set( 'error_log', (string) $previous );
		}

		$this->assertSame( [ 'OWA-9b62dc7ce78a6934' ], array_keys( $sites ), 'The saved ID stays selectable.' );
		$this->assertSame( 'Could not load the list of Observation Profiles from OWA: Application password not sent: instance_url is not https', $plugin->getSitesNotice() );
	}

	public function testTheSdkConfigCanBeFiltered(): void {

		\Brain\Monkey\Filters\expectApplied( 'owa_wp_sdk_config' )
			->once()
			->andReturnUsing( fn( $config ) => $config + [ 'allow_insecure_app_password' => true ] );

		$plugin = $this->v2( [ 'owaEndpoint' => 'http://owa.example.com/', 'appPassword' => self::TOKEN ] );
		$plugin->initOwaSdk();

		$this->assertTrue( $plugin->owaSdk->createSites()->getSetting( 'allow_insecure_app_password' ) );
	}

	public function testTheWebsiteIdListWorksWithTrackingOff(): void {

		Functions\when( 'get_option' )->justReturn( [
			'enable' => 0, 'owaVersion' => '2', 'owaEndpoint' => 'https://owa.example.com/', 'appPassword' => self::TOKEN,
		] );

		$plugin = $this->makePlugin();
		$plugin->_init();

		$this->assertInstanceOf( \OwaSdk\sdk::class, $plugin->owaSdk, 'The settings page can still list the Website IDs.' );
	}

	public function testTheLegacyKeysAreNotEnoughIn2x(): void {

		$this->assertFalse( $this->v2( [ 'apiKey' => 'legacy-key', 'authKey' => 'legacy-auth' ] )->isOwaSdkReady() );
	}

	public function testPickerLabelsCarryThePropertyName(): void {

		$plugin = $this->v2( [ 'appPassword' => self::TOKEN, 'siteId' => '' ] );

		$client = new class {
			public function listSites(): array {
				return [ 'OWA-1' => [ 'site_id' => 'OWA-1', 'domain' => 'https://photopress.io', 'property_name' => 'PhotoPress' ] ];
			}
			public function getLastErrors(): array { return []; }
		};

		$plugin->owaSdk = new class( $client ) {
			public function __construct( private object $client ) {}
			public function createSites(): object { return $this->client; }
		};

		$this->assertSame( 'OWA-1 – https://photopress.io (PhotoPress)', $plugin->getSitesFromOwa()['OWA-1']['label'] );
	}

	public function testTheSettingsPageLinksToTheTrackingTagScreen(): void {

		$this->assertSame(
			'https://owa.example.com/index.php?owa_do=base.sitesInvocation&owa_siteId=OWA-9b62dc7ce78a6934',
			\owaWp\rest::settingsPayload( $this->v2() )['tagSettingsUrl']
		);

		$this->assertSame( '', \owaWp\rest::settingsPayload( $this->v2( [ 'siteId' => '' ] ) )['tagSettingsUrl'] );
		$this->assertSame( '', \owaWp\rest::settingsPayload( $this->v2( [ 'owaVersion' => '1' ] ) )['tagSettingsUrl'], '1.x has no such screen.' );
	}

	public function testAnUnnamedProfileHasNoParentheses(): void {

		$plugin = $this->v2( [ 'appPassword' => self::TOKEN, 'siteId' => '' ] );

		$client = new class {
			public function listSites(): array {
				return [ 'OWA-1' => [ 'site_id' => 'OWA-1', 'domain' => 'https://wp.test', 'property_name' => '' ] ];
			}
			public function getLastErrors(): array { return []; }
		};

		$plugin->owaSdk = new class( $client ) {
			public function __construct( private object $client ) {}
			public function createSites(): object { return $this->client; }
		};

		$this->assertSame( 'OWA-1 – https://wp.test', $plugin->getSitesFromOwa()['OWA-1']['label'] );
	}

	public function testOnly2xFieldsAreShownIn2x(): void {

		$shown = [];

		foreach ( $this->v2()->registerOptions() as $key => $option ) {

			if ( ( $option['field']['owa_version'] ?? '2' ) === '2' ) {

				$shown[] = $key;
			}
		}

		$this->assertSame(
			[ 'enable', 'owaEndpoint', 'appPassword', 'siteId', 'trackNamedUsers', 'excludeLoggedInUsers' ],
			$shown,
			'Enable first, then the endpoint; click tracking and Domstreams are set on the Profile in OWA.'
		);
	}

	public function testThereIsNoVersionSwitch(): void {

		$this->assertArrayNotHasKey( 'owaVersion', $this->makePlugin()->registerOptions() );
	}

	public function testTheApplicationPasswordLinksToOwasDocumentation(): void {

		$fields = array_column( \owaWp\rest::settingsPayload( $this->v2() )['fields'], null, 'key' );

		$this->assertSame( \owaWp\server::APP_PASSWORDS_URL, $fields['appPassword']['helpUrl'] );
		$this->assertSame( '', $fields['apiKey']['helpUrl'] );
	}

	/**
	 * The 2.x tag is OWA's bundle tag, with only the page's own commands in
	 * the queue: the site ID, the Profile's tracker options and features and
	 * the page view come from the bundle.
	 */
	public function testThe2xTagIsTheBundleTagWithoutWhatTheBundleCarries(): void {

		$this->stubConditionals( [ 'is_single' ] );
		Functions\when( 'wp_title' )->justReturn( 'Post' );

		$tag = $this->renderTag( $this->v2( [ 'trackClicks' => true, 'trackDomstreams' => true, 'debug' => true, 'trackNamedUsers' => false ] ) );

		$this->assertSame(
			'<link rel="preconnect" href="https://owa.example.com">' . "\n"
			. '<link rel="dns-prefetch" href="https://owa.example.com">' . "\n"
			. "<!-- Start Open Web Analytics Tracker -->\n"
			. "<script>var owa_cmds = owa_cmds || [];\n"
			. 'owa_cmds.push(["setPageType","Post"]); ' . "\n"
			. 'owa_cmds.push(["setPageTitle","Post"]); ' . "\n"
			. "</script>\n"
			. '<script async src="https://owa.example.com/public/tracker/OWA-9b62dc7ce78a6934.js"></script>' . "\n"
			. "<!-- End Open Web Analytics Code -->\n",
			$tag
		);

		foreach ( [ 'trackClicks', 'trackDomStream', 'trackPageView', 'setSiteId', 'setDebug' ] as $carried ) {

			$this->assertStringNotContainsString( $carried, $tag );
		}
	}

	public function testThe1xTagStillCarriesTheTrackingTabsCommands(): void {

		$this->stubConditionals( [ 'is_single' ] );
		Functions\when( 'wp_title' )->justReturn( 'Post' );

		$plugin = $this->makePlugin( [ 'owaEndpoint' => 'https://owa.example.com/', 'siteId' => 'abc123', 'trackClicks' => true, 'trackDomstreams' => true ] );

		$this->assertSame(
			[ 'setSiteId', 'setPageType', 'setPageTitle', 'trackClicks', 'trackDomStream', 'trackPageView' ],
			array_column( $this->pushedCmds( $this->renderTag( $plugin ) ), 0 )
		);
	}

	public function testNoVersionDetectedMeansNoTag(): void {

		$this->stubConditionals( [ 'is_single' ] );
		Functions\when( 'wp_title' )->justReturn( 'Post' );

		$this->assertSame( '', $this->renderTag( $this->v2( [ 'owaVersion' => '' ] ) ), 'Which tag works is not known.' );
	}
}
