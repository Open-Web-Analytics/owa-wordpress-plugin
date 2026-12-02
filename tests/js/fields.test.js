import { test, expect } from 'vitest';
import { fieldText, isVisible, serverState, setupNotices, showPicker, showTagSettingsLink, visibleFields, visibleSections } from '../../js/lib/fields';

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
	expect( fieldText( { title: 'OWA Endpoint', description: 'The URL.', v2: [] }, '2' ) ).toEqual( { title: 'OWA Endpoint', description: 'The URL.' } );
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
