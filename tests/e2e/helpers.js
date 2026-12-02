const { execFileSync } = require( 'child_process' );
const path = require( 'path' );
const fs = require( 'fs' );
const { expect } = require( '@playwright/test' );

const env = ( name ) => {
	const value = process.env[ name ];
	if ( ! value ) {
		throw new Error( `${ name } is not set: these tests run in CI's WordPress job.` );
	}
	return value;
};

/**
 * Logs in to wp-admin on a host of the install. wp-login.php focuses and
 * selects the username field on a 200ms timer, so the form is filled after
 * that and checked before it is sent.
 */
async function login( page, host = 'wp.test' ) {
	await page.goto( `http://${ host }/wp-login.php` );
	await page.waitForLoadState( 'load' );
	await page.waitForTimeout( 400 );
	await page.locator( '#user_login' ).fill( 'admin' );
	await page.locator( '#user_pass' ).fill( 'password' );
	await expect( page.locator( '#user_login' ) ).toHaveValue( 'admin' );
	await expect( page.locator( '#user_pass' ) ).toHaveValue( 'password' );
	await Promise.all( [ page.waitForURL( /wp-admin/ ), page.locator( '#wp-submit' ).click() ] );
}

/**
 * A notice on the page. WordPress also announces a notice's text to screen
 * readers in a hidden live region, so the text alone matches twice.
 */
function notice( page, text ) {
	return page.locator( '.components-notice' ).filter( { hasText: text } );
}

/** A full-page screenshot into screenshots/<project>/, for the job artifact. */
async function shot( page, testInfo, name ) {
	const dir = path.join( 'screenshots', testInfo.project.name );
	fs.mkdirSync( dir, { recursive: true } );
	await page.screenshot( { path: path.join( dir, `${ name }.png` ), fullPage: true } );
}

/**
 * A WordPress.org screenshot (.wordpress-org/screenshot-N.png): the admin
 * page's content, without the menu and toolbar.
 */
async function docShot( page, number ) {
	const dir = path.join( 'screenshots', 'wordpress-org' );
	fs.mkdirSync( dir, { recursive: true } );
	// the toolbar is fixed and the footer absolute: both would overlap the content
	await page.addStyleTag( { content: '#wpadminbar, #wpfooter { display: none !important; }' } );
	await page.locator( '#wpbody-content' ).screenshot( { path: path.join( dir, `screenshot-${ number }.png` ) } );
}

/** A Profile's row for a domain, from the OWA database; OWA 2.0 stores the bare host. */
function owaSite( domain ) {
	const host = domain.replace( /^https?:\/\//, '' );
	const row = execFileSync( 'mysql', [ '-h', '127.0.0.1', '-uroot', '-proot', 'owa', '-N', '-B', '-e',
		`SELECT site_id, domain FROM owa_site WHERE domain IN ( '${ domain }', '${ host }' ) LIMIT 1` ] ).toString().trim().split( '\t' );
	return { id: row[ 0 ] || '', domain: row[ 1 ] || '' };
}

/** The OWA site ID (Profile) of a domain. */
function owaSiteId( domain ) {
	return owaSite( domain ).id;
}

/** A Profile's label in the plugin: "site ID – domain (name)", with the domain as OWA stored it. */
function profileLabel( domain, name ) {
	const site = owaSite( domain );
	return `${ site.id } – ${ site.domain } (${ name })`;
}

/** Runs OWA's CLI in the CI install. */
function owaCli( ...args ) {
	return execFileSync( 'php', [ 'cli.php', ...args ], { cwd: env( 'OWA_DIR' ) } ).toString();
}

/** Runs WP-CLI against the CI install. */
function wp( ...args ) {
	return execFileSync( 'wp', [ `--path=${ env( 'WP_DIR' ) }`, ...args ] ).toString();
}

module.exports = { env, docShot, login, notice, shot, owaSiteId, profileLabel, owaCli, wp };
