import { test, expect } from 'vitest';
import { canSave, fieldText, isVisible, serverState, setupNotices, shownServer, showPicker, showTagSettingsLink, visibleFields, visibleSections } from '../../js/lib/fields';

const FIELDS = [
	{ key: 'owaEndpoint', type: 'url', section: 'general', version: null },
	{ key: 'apiKey', type: 'secret', section: 'general', version: '1' },
	{ key: 'authKey', type: 'secret', section: 'general', version: '1' },
	{ key: 'appPassword', type: 'app_password', section: 'general', version: '2' },
	{ key: 'siteId', type: 'select', section: 'general', version: null },
	{ key: 'enable', type: 'boolean', section: 'general', version: null },
	{ key: 'trackClicks', type: 'boolean', section: 'tracking', version: '1' },
	{ key: 'trackDomstreams', type: 'boolean', section: 'tracking', version: '1' },
	{ key: 'trackNamedUsers', type: 'boolean', section: 'tracking', version: null },
	{ key: 'excludeLoggedInUsers', type: 'boolean', section: 'tracking', version: null },
	{ key: 'debug', type: 'boolean', section: 'advanced', version: '1' },
];

const SECTIONS = [ { name: 'general' }, { name: 'tracking' }, { name: 'advanced' } ];

const keys = ( fields ) => fields.map( ( field ) => field.key );

test( 'each detected version shows its own fields and those of both, never the other\'s', () => {
	expect( keys( visibleFields( FIELDS, '1', 'general' ) ) ).toEqual( [ 'owaEndpoint', 'apiKey', 'authKey', 'siteId', 'enable' ] );
	expect( keys( visibleFields( FIELDS, '2', 'general' ) ) ).toEqual( [ 'owaEndpoint', 'appPassword', 'siteId', 'enable' ] );
} );

test( 'the Tracking tab: all of it on 1.x; on 2.x without clicks and Domstreams, which OWA sets per Profile', () => {
	expect( keys( visibleFields( FIELDS, '1', 'tracking' ) ) ).toEqual( [ 'trackClicks', 'trackDomstreams', 'trackNamedUsers', 'excludeLoggedInUsers' ] );
	expect( keys( visibleFields( FIELDS, '2', 'tracking' ) ) ).toEqual( [ 'trackNamedUsers', 'excludeLoggedInUsers' ] );
} );

test( 'with no version detected, only the endpoint shows', () => {
	expect( keys( visibleFields( FIELDS, '' ) ) ).toEqual( [ 'owaEndpoint' ] );
	expect( visibleSections( SECTIONS, FIELDS, '' ).map( ( s ) => s.name ) ).toEqual( [ 'general' ] );
} );

test( 'a tab with nothing to show is left out', () => {
	expect( visibleSections( SECTIONS, FIELDS, '1' ).map( ( s ) => s.name ) ).toEqual( [ 'general', 'tracking', 'advanced' ] );
	expect( visibleSections( SECTIONS, FIELDS, '2' ).map( ( s ) => s.name ) ).toEqual( [ 'general', 'tracking' ] );
} );

test( 'what the page says about the server', () => {
	const server = { version: '2', url: 'https://owa.example.com/', identified: true, reason: '', network: false };
	expect( serverState( server ) ).toBe( 'identified' );
	expect( serverState( { ...server, identified: false, reason: 'HTTP 502' } ) ).toBe( 'stale' );
	expect( serverState( { ...server, version: '', identified: false } ) ).toBe( 'unidentified' );
	expect( serverState( { ...server, version: '', url: '' } ) ).toBe( 'none' );
	expect( serverState( { ...server, network: true } ) ).toBe( 'network' );
} );

const SAVED_2X = { version: '2', url: 'https://owa.example.com/', identified: true, reason: '', checkedAt: 1, network: false };
const page = ( server, secrets = {} ) => ( { fields: FIELDS, server, secrets } );

test( 'the server shown follows the URL in the field', () => {
	const payload = page( SAVED_2X );
	const checked = { ...SAVED_2X, version: '1', url: 'https://owa1.example.com/' };

	expect( shownServer( payload, { owaEndpoint: 'https://owa.example.com/' }, checked ) ).toBe( payload.server );
	expect( shownServer( payload, { owaEndpoint: 'https://owa1.example.com/' }, checked ) ).toBe( checked );
	expect( serverState( shownServer( payload, { owaEndpoint: 'https://owa1.example.com/x' }, checked ) ) ).toBe( 'unchecked' );
	expect( serverState( shownServer( page( { ...SAVED_2X, url: '', version: '' } ), { owaEndpoint: '' }, null ) ) ).toBe( 'none' );
	expect( shownServer( page( { ...SAVED_2X, network: true } ), { owaEndpoint: 'typed' }, null ).network ).toBe( true );
} );

test( 'a fresh install saves once the server is identified and its credentials are entered', () => {
	const payload = page( { version: '', url: '', identified: false, reason: '', checkedAt: 0, network: false }, { apiKey: false, authKey: false, appPassword: false } );
	const values = { owaEndpoint: 'https://owa.example.com/' };

	expect( canSave( payload, { owaEndpoint: '' }, {}, shownServer( payload, { owaEndpoint: '' }, null ) ) ).toBe( false );
	expect( canSave( payload, values, {}, shownServer( payload, values, null ) ) ).toBe( false );

	const v2 = shownServer( payload, values, SAVED_2X );
	expect( canSave( payload, values, {}, v2 ) ).toBe( false );
	expect( canSave( payload, values, { appPassword: { value: 'A'.repeat( 44 ), clear: false } }, v2 ) ).toBe( true );

	const v1 = shownServer( payload, values, { ...SAVED_2X, version: '1' } );
	expect( canSave( payload, values, { apiKey: { value: 'k' } }, v1 ) ).toBe( false );
	expect( canSave( payload, values, { apiKey: { value: 'k' }, authKey: { value: 'a' } }, v1 ) ).toBe( true );
	expect( canSave( payload, values, {}, { ...v1, version: '', identified: false, reason: 'HTTP 503' } ) ).toBe( false );
} );

test( 'the saved server saves without new credentials; another needs its own', () => {
	const payload = page( { ...SAVED_2X, version: '1' }, { apiKey: true, authKey: true, appPassword: false } );
	const saved = { owaEndpoint: 'https://owa.example.com/' };
	const moved = { owaEndpoint: 'https://owa2.example.com/' };

	expect( canSave( payload, saved, {}, payload.server ) ).toBe( true );
	expect( canSave( { ...payload, server: SAVED_2X }, saved, {}, SAVED_2X ), 'Upgraded to 2.x, no password yet.' ).toBe( true );
	expect( canSave( payload, moved, {}, { ...SAVED_2X, url: moved.owaEndpoint, version: '1' } ), 'The saved 1.x keys.' ).toBe( true );
	expect( canSave( payload, moved, { apiKey: { clear: true } }, { ...SAVED_2X, url: moved.owaEndpoint, version: '1' } ) ).toBe( false );
	expect( canSave( payload, moved, {}, { ...SAVED_2X, url: moved.owaEndpoint } ), 'A 2.x server needs a password.' ).toBe( false );
	expect( canSave( payload, { owaEndpoint: '' }, {}, shownServer( payload, { owaEndpoint: '' }, null ) ), 'Emptying the endpoint.' ).toBe( true );
} );

test( 'a field the network manages is hidden unless shown read-only', () => {
	expect( isVisible( { key: 'owaEndpoint', managed: true, readonly: false }, '2' ) ).toBe( false );
	expect( isVisible( { key: 'siteId', managed: true, readonly: true }, '2' ) ).toBe( true );
} );

test( 'the link to OWA\'s tracking tag screen shows only for the saved Website ID', () => {
	const saved = { owaEndpoint: 'https://owa.example.com/', siteId: 'OWA-1', trackNamedUsers: true };
	const payload = { tagSettingsUrl: 'https://owa.example.com/index.php?owa_do=base.sitesInvocation&owa_siteId=OWA-1', values: saved };

	expect( showTagSettingsLink( payload, saved ) ).toBe( true );
	expect( showTagSettingsLink( payload, { ...saved, trackNamedUsers: false } ) ).toBe( true );
	expect( showTagSettingsLink( payload, { ...saved, siteId: 'OWA-2' } ) ).toBe( false );
	expect( showTagSettingsLink( payload, { ...saved, owaEndpoint: 'https://other.example.com/' } ) ).toBe( false );
	expect( showTagSettingsLink( { ...payload, tagSettingsUrl: '' }, saved ) ).toBe( false );
} );

test( 'a field takes its 2.x wording only while 2.x is detected', () => {
	const siteId = { title: 'Website ID', description: 'Pick a website.', v2: { title: 'Observation Profile', description: 'Pick a Profile.' } };
	expect( fieldText( siteId, '1' ) ).toEqual( { title: 'Website ID', description: 'Pick a website.' } );
	expect( fieldText( siteId, '2' ) ).toEqual( { title: 'Observation Profile', description: 'Pick a Profile.' } );
	expect( fieldText( { title: 'OWA Server Endpoint', description: 'The URL.', v2: [] }, '2' ) ).toEqual( { title: 'OWA Server Endpoint', description: 'The URL.' } );
} );

test( 'the setup notices are the server\'s, and go while tracking is off', () => {
	const payload = { notices: [ 'Enter an Application Password.' ] };
	expect( setupNotices( payload, { enable: true } ) ).toEqual( [ 'Enter an Application Password.' ] );
	expect( setupNotices( payload, { enable: false } ) ).toEqual( [] );
	expect( setupNotices( {}, { enable: true } ) ).toEqual( [] );
} );

test( 'the Website ID picker shows once OWA has returned its list', () => {
	const field = { key: 'siteId', readonly: false };

	expect( showPicker( field, { loading: true, loaded: false } ) ).toBe( false );
	expect( showPicker( field, { loading: false, loaded: false } ) ).toBe( false );
	expect( showPicker( field, { loading: false, loaded: true } ) ).toBe( true );
	expect( showPicker( field, { loading: true, loaded: true } ) ).toBe( true );
	expect( showPicker( { ...field, readonly: true }, { loading: false, loaded: false } ) ).toBe( true );
} );
