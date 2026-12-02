// A single-site WordPress: setup starts with checking the OWA server's URL,
// the version found there decides which settings show (2.x here: an
// application password), Save Changes appears once the password is entered,
// and public pages get the 2.x bundle tag.
const { test, expect } = require( '@playwright/test' );
const { env, docShot, login, notice, shot } = require( './helpers' );

test( 'the URL comes first, 2.x is detected, its fields save, and pages get the bundle', async ( { page, browser }, testInfo ) => {

	const siteId = env( 'OWA_SITE_ID' );
	const save = page.getByRole( 'button', { name: 'Save Changes' } );
	const tab = ( name ) => page.getByRole( 'tab', { name } );
	const field = ( label ) => page.getByLabel( label, { exact: true } );

	await login( page );
	await page.goto( '/wp-admin/admin.php?page=owa-wordpress' );

	// a fresh install knows no version: only the URL is asked for, and no version switch exists
	await expect( field( 'OWA Server Endpoint' ) ).toBeVisible();
	await expect( page.getByText( 'Enter the URL of your OWA server and check it.' ) ).toBeVisible();
	await expect( save ).toHaveCount( 0 );
	for ( const label of [ 'API Key', 'Secret Auth Key', 'Application Password', 'Enable OWA', '1.x', '2.x (beta)' ] ) {
		await expect( field( label ) ).toHaveCount( 0 );
	}
	await expect( tab( 'Tracking' ) ).toHaveCount( 0 );
	await expect( tab( 'Advanced' ) ).toHaveCount( 0 );
	await expect( page.locator( 'div.notice-warning' ) ).toHaveCount( 0 );
	await shot( page, testInfo, '01-settings-url-first' );
	await docShot( page, 1 );

	// the endpoint without its scheme or slash: OWA is found over http://, and identified as 2.x
	const bare = env( 'OWA_URL' ).replace( /^https?:\/\//, '' ).replace( /\/$/, '' );
	await field( 'OWA Server Endpoint' ).fill( bare );
	await page.getByRole( 'button', { name: 'Check', exact: true } ).click();
	await expect( field( 'OWA Server Endpoint' ) ).toHaveValue( env( 'OWA_URL' ) );
	await expect( page.getByText( 'This is an OWA 2.x server.' ) ).toBeVisible();

	// 2.x's fields only
	await expect( field( 'Application Password' ) ).toBeVisible();
	await expect( page.getByRole( 'link', { name: /How to create an application password/ } ) ).toHaveAttribute( 'href', /wiki\/Application-Passwords$/ );
	await expect( field( 'API Key' ) ).toHaveCount( 0 );
	await expect( field( 'Secret Auth Key' ) ).toHaveCount( 0 );
	await expect( tab( 'Advanced' ) ).toHaveCount( 0 );
	await expect( field( 'Observation Profile' ) ).toHaveCount( 0 );
	// nothing is saved until the password is entered
	await expect( save ).toHaveCount( 0 );
	await shot( page, testInfo, '02-detected-2x' );

	// the Tracking tab stays, without the options OWA sets on the Profile
	await tab( 'Tracking' ).click();
	await expect( field( 'Track Clicks' ) ).toHaveCount( 0 );
	await expect( field( 'Track Domstreams' ) ).toHaveCount( 0 );
	await expect( field( 'Track Named Users' ) ).toBeVisible();
	await expect( field( "Don't Track Logged-in Users" ) ).toBeChecked();
	await shot( page, testInfo, '03-tracking-tab-2x' );
	await tab( 'General' ).click();

	// checking again asks the server again and finds the same
	await page.getByRole( 'button', { name: 'Check again' } ).click();
	await expect( page.getByText( 'This is an OWA 2.x server.' ) ).toBeVisible();
	await expect( field( 'Application Password' ) ).toBeVisible();

	// a 1.x key in the password field is refused, and nothing is saved
	await field( 'Application Password' ).fill( '0123456789abcdef0123456789abcdef' );
	await save.click();
	await expect( page.getByText( 'This looks like a 1.x API key.' ) ).toBeVisible();
	await expect( notice( page, 'The settings were not saved.' ) ).toBeVisible();
	await shot( page, testInfo, '05-invalid-password' );

	// a well-formed password OWA does not know is saved, and the picker stays hidden
	await field( 'Application Password' ).fill( 'A'.repeat( 44 ) );
	await save.click();
	await expect( notice( page, 'Settings saved.' ) ).toBeVisible();
	await expect( page.getByText( 'Could not load the list of Observation Profiles from OWA' ) ).toBeVisible();
	await expect( field( 'Observation Profile' ) ).toHaveCount( 0 );

	// the password OWA minted
	await field( 'Application Password' ).fill( env( 'OWA_APP_PASSWORD' ) );
	await save.click();
	await expect( notice( page, 'Settings saved.' ) ).toBeVisible();
	await expect( page.getByText( 'Saved. Enter a new one to replace it.' ) ).toBeVisible();
	// saved credentials: that notice goes without a reload; choosing an Observation Profile is left
	await expect( notice( page, 'to load the list of Observation Profiles from OWA' ) ).toHaveCount( 0 );
	await expect( notice( page, 'Open Web Analytics requires that you select an Observation Profile before tracking can begin.' ) ).toBeVisible();

	// the list comes from OWA with the application password
	await expect( field( 'Observation Profile' ).locator( `option[value="${ siteId }"]` ) ).toHaveCount( 1 );
	await field( 'Observation Profile' ).selectOption( siteId );

	// chosen but not saved: no link to OWA's tracking tag screen yet
	const tagLink = page.getByRole( 'link', { name: /Configure this Observation Profile's tracking tag in OWA/ } );
	await expect( tagLink ).toHaveCount( 0 );
	await save.click();
	await expect( notice( page, 'Settings saved.' ) ).toBeVisible();
	await expect( tagLink ).toBeVisible();
	await expect( notice( page, 'before tracking can begin' ) ).toHaveCount( 0 );
	await shot( page, testInfo, '06-2x-saved' );

	// choosing another Observation Profile hides it again until that is saved
	await field( 'Observation Profile' ).selectOption( '' );
	await expect( tagLink ).toHaveCount( 0 );
	await field( 'Observation Profile' ).selectOption( siteId );
	await expect( tagLink ).toBeVisible();

	// the page loads saved, and the password is not in it
	await page.reload();
	await expect( field( 'Observation Profile' ) ).toHaveValue( siteId );
	await expect( field( 'Observation Profile' ).locator( 'option:checked' ) ).not.toHaveText( /not in the list from OWA/ );
	await docShot( page, 2 );
	expect( await page.content() ).not.toContain( env( 'OWA_APP_PASSWORD' ) );

	// a visitor gets the bundle tag, and the bundle loads
	const visitor = await ( await browser.newContext() ).newPage();
	const bundle = visitor.waitForResponse( ( r ) => r.url().endsWith( `/public/tracker/${ siteId }.js` ) );
	await visitor.goto( '/' );
	expect( ( await bundle ).status() ).toBe( 200 );
	expect( await visitor.content() ).not.toContain( 'owa.tracker.js' );
} );

test( 'the Plugins screen links to the settings', async ( { page } ) => {

	await login( page );
	await page.goto( '/wp-admin/plugins.php' );
	await page.locator( 'tr[data-plugin="owa-wordpress/owa-plugin.php"]' ).getByRole( 'link', { name: 'Settings', exact: true } ).click();
	await expect( page ).toHaveURL( /\/wp-admin\/admin\.php\?page=owa-wordpress$/ );
	await expect( page.getByRole( 'heading', { name: 'OWA Settings' } ) ).toBeVisible();
} );
