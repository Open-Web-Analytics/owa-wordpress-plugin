/**
 * OWA > Settings: the site's settings, from GET/POST owa-wp/v1/settings.
 *
 * The fields come from the server (owaWp_plugin::registerOptions()), with
 * the version each belongs to and whether the network manages it, and the
 * version detected at the saved endpoint (payload.server), so this page
 * decides only how each type is drawn and which ones show. A URL typed in
 * place of the saved one is checked first (POST owa-wp/v1/server, nothing
 * stored); its version's fields then show, and Save Changes once its
 * credentials are entered.
 */
import { createRoot, useEffect, useState } from '@wordpress/element';
import {
	Button,
	ExternalLink,
	Notice,
	RadioControl,
	SelectControl,
	Spinner,
	TabPanel,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

import { canSave, fieldText, serverState, setupNotices, shownServer, showPicker, showTagSettingsLink, visibleFields, visibleSections } from '../lib/fields';
import { secretHint, secretsPayload } from '../lib/secrets';
import './style.css';

const SETTINGS = '/owa-wp/v1/settings';
const SITES = '/owa-wp/v1/sites';
const SERVER = '/owa-wp/v1/server';

function FieldError( { message } ) {
	return message ? <p className="owa-wp-field-error">{ message }</p> : null;
}

/** Under the endpoint: the OWA version found there, or why none was, and Check. */
function ServerStatus( { server, onCheck, checking } ) {
	const state = serverState( server );
	const check = ( label ) => (
		<Button className="owa-wp-check" variant="secondary" onClick={ onCheck } isBusy={ checking } disabled={ checking || ! server.url }>
			{ checking ? __( 'Checking…', 'open-web-analytics' ) : label }
		</Button>
	);
	// changes with every check, so a check that finds the same still shows
	const when = server.checkedAt ? (
		<span className="owa-wp-checked-at" role="status">
			{ sprintf(
				/* translators: %s: a time of day */
				__( 'Checked at %s.', 'open-web-analytics' ),
				new Date( server.checkedAt * 1000 ).toLocaleTimeString()
			) }
		</span>
	) : null;

	switch ( state ) {
		case 'none':
		case 'unchecked':
			return (
				<div className="owa-wp-server">
					<p>{ __( 'Enter the URL of your OWA server and check it. The settings for the OWA version it runs then appear.', 'open-web-analytics' ) }</p>
					{ check( __( 'Check', 'open-web-analytics' ) ) }
				</div>
			);
		case 'unidentified':
			return (
				<Notice className="owa-wp-server" status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: the OWA Server Endpoint URL, 2: the error */
						__( 'The OWA server at %1$s did not answer (%2$s). Check the URL and try again.', 'open-web-analytics' ),
						server.url,
						server.reason
					) }{ ' ' }{ when }{ ' ' }{ check( __( 'Check again', 'open-web-analytics' ) ) }
				</Notice>
			);
		case 'stale':
			return (
				<Notice className="owa-wp-server" status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: the OWA Server Endpoint URL, 2: the error, 3: the OWA major version found before */
						__( 'The OWA server at %1$s did not answer (%2$s). Showing the settings for OWA %3$s.x, the version found there before.', 'open-web-analytics' ),
						server.url,
						server.reason,
						server.version
					) }{ ' ' }{ when }{ ' ' }{ check( __( 'Check again', 'open-web-analytics' ) ) }
				</Notice>
			);
		case 'identified':
			return (
				<p className="owa-wp-server">
					{ sprintf(
						/* translators: %s: the OWA major version */
						__( 'This is an OWA %s.x server.', 'open-web-analytics' ),
						server.version
					) }{ ' ' }{ when }{ ' ' }{ check( __( 'Check again', 'open-web-analytics' ) ) }
				</p>
			);
		default:
			return null;
	}
}

function WebsiteId( { field, value, onChange, sites, payload, values, version } ) {
	const v2 = version === '2';
	const text = fieldText( field, version );
	const options = [ { label: sites.loading ? 'Loading…' : v2 ? 'Select Profile…' : 'Select…', value: '' }, ...sites.choices ];

	return (
		<>
			{ showPicker( field, sites ) && (
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ text.title }
					value={ value }
					options={ options }
					onChange={ onChange }
					disabled={ field.readonly || sites.loading }
					help={ field.readonly ? '' : text.description }
				/>
			) }
			{ sites.notice && <p className="owa-wp-field-error">{ sites.notice }</p> }
			{ payload.network.note && <p className="description">{ payload.network.note }</p> }
			{ v2 && showTagSettingsLink( payload, values ) && (
				<p>
					<ExternalLink href={ payload.tagSettingsUrl }>Configure this Observation Profile&apos;s tracking tag in OWA</ExternalLink>
				</p>
			) }
		</>
	);
}

function Field( { field, payload, values, setValue, secrets, setSecret, sites, version, server } ) {
	const value = values[ field.key ];
	const text = fieldText( field, version );
	const common = { label: text.title, help: text.description };

	switch ( field.type ) {
		case 'radio':
			return <RadioControl { ...common } selected={ value } options={ field.options } onChange={ ( v ) => setValue( field.key, v ) } />;

		case 'boolean':
			return <ToggleControl __nextHasNoMarginBottom { ...common } checked={ !! value } onChange={ ( v ) => setValue( field.key, v ) } />;

		case 'secret':
		case 'app_password': {
			const edit = secrets[ field.key ] || {};
			const saved = payload.secrets[ field.key ];
			return (
				<>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						{ ...common }
						type="password"
						autoComplete="off"
						value={ edit.value || '' }
						placeholder={ saved && ! edit.clear ? '••••••••' : '' }
						onChange={ ( v ) => setSecret( field.key, { value: v, clear: false } ) }
					/>
					<p className="owa-wp-secret-hint">
						{ secretHint( saved, edit ) }
						{ saved && ! edit.clear && (
							<Button variant="link" isDestructive onClick={ () => setSecret( field.key, { value: '', clear: true } ) }>
								Remove
							</Button>
						) }
					</p>
					{ field.helpUrl && (
						<p>
							<ExternalLink href={ field.helpUrl }>{ __( 'How to create an application password', 'open-web-analytics' ) }</ExternalLink>
						</p>
					) }
				</>
			);
		}

		case 'select':
			return <WebsiteId field={ field } value={ value } onChange={ ( v ) => setValue( field.key, v ) } sites={ sites } payload={ payload } values={ values } version={ version } />;

		default:
			return (
				<>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						{ ...common }
						type={ field.type === 'url' ? 'url' : 'text' }
						value={ value }
						onChange={ ( v ) => setValue( field.key, v ) }
					/>
					{ field.type === 'url' && server && <ServerStatus { ...server } /> }
				</>
			);
	}
}

function SettingsPage() {
	const [ payload, setPayload ] = useState( null );
	const [ values, setValues ] = useState( {} );
	const [ secrets, setSecrets ] = useState( {} );
	const [ sites, setSites ] = useState( { choices: [], notice: '', loading: true, loaded: false } );
	const [ errors, setErrors ] = useState( {} );
	const [ notice, setNotice ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ checking, setChecking ] = useState( false );
	// the result of checking a URL that is not the saved one
	const [ checked, setChecked ] = useState( null );

	const loadSites = () => {
		setSites( ( current ) => ( { ...current, loading: true } ) );
		apiFetch( { path: SITES } )
			.then( ( result ) => setSites( { ...result, loading: false } ) )
			.catch( ( error ) => setSites( { choices: [], notice: error.message, loading: false, loaded: false } ) );
	};

	const apply = ( result ) => {
		setPayload( result );
		setValues( result.values );
		setSecrets( {} );
		setErrors( {} );
		setChecked( null );
	};

	useEffect( () => {
		apiFetch( { path: SETTINGS } )
			.then( apply )
			.catch( ( error ) => setNotice( { status: 'error', text: error.message } ) );
		loadSites();
	}, [] );

	const save = () => {
		setSaving( true );
		setNotice( null );
		apiFetch( { path: SETTINGS, method: 'POST', data: { ...values, ...secretsPayload( secrets ) } } )
			.then( ( result ) => {
				apply( result );
				setNotice( { status: 'success', text: 'Settings saved.' } );
				loadSites();
			} )
			.catch( ( error ) => {
				setErrors( error.data?.errors || {} );
				setNotice( { status: 'error', text: error.message } );
			} )
			.finally( () => setSaving( false ) );
	};

	// checks the URL in the field; what was typed stays
	const checkServer = () => {
		const started = Date.now();
		setChecking( true );
		setNotice( null );
		setErrors( ( current ) => ( { ...current, owaEndpoint: '' } ) );
		apiFetch( { path: SERVER, method: 'POST', data: { owaEndpoint: values.owaEndpoint || '' } } )
			.then( ( result ) => {
				if ( ! result.server ) {
					setErrors( ( current ) => ( { ...current, owaEndpoint: result.error } ) );
					return;
				}
				// the URL as it would be stored: with its scheme and slash
				setValues( ( current ) => ( { ...current, owaEndpoint: result.server.url } ) );
				if ( result.saved ) {
					setPayload( ( current ) => ( { ...current, server: result.server, notices: result.notices, tagSettingsUrl: result.tagSettingsUrl } ) );
					setChecked( null );
					loadSites();
				} else {
					setChecked( result.server );
				}
			} )
			.catch( ( error ) => setNotice( { status: 'error', text: error.message } ) )
			// long enough to be seen when OWA answers at once
			.finally( () => setTimeout( () => setChecking( false ), Math.max( 0, 600 - ( Date.now() - started ) ) ) );
	};

	if ( ! payload ) {
		return notice ? <Notice status={ notice.status } isDismissible={ false }>{ notice.text }</Notice> : <Spinner />;
	}

	const server = shownServer( payload, values, checked );
	const version = server.version;
	// another server than the saved one: the saved one's list and notices do not apply
	const isSaved = server === payload.server;
	const shownSites = isSaved ? sites : { choices: [], notice: '', loading: false, loaded: false };
	const tabs = visibleSections( payload.sections, payload.fields, version ).map( ( section ) => ( {
		name: section.name,
		title: section.title,
		description: section.description,
	} ) );

	const setValue = ( key, value ) => setValues( ( current ) => ( { ...current, [ key ]: value } ) );
	const setSecret = ( key, edit ) => setSecrets( ( current ) => ( { ...current, [ key ]: edit } ) );

	return (
		<div className="owa-wp-settings">
			{ notice && (
				<Notice status={ notice.status } onRemove={ () => setNotice( null ) }>
					{ notice.text }
				</Notice>
			) }
			{ isSaved && setupNotices( payload, values ).map( ( text ) => (
				<Notice key={ text } status="warning" isDismissible={ false }>
					{ text }
				</Notice>
			) ) }
			<p>Settings for integrating WordPress with an existing Open Web Analytics (OWA) server instance.</p>
			<TabPanel tabs={ tabs } key={ tabs.map( ( tab ) => tab.name ).join() }>
				{ ( tab ) => (
					<div className="owa-wp-section">
						<p className="description">{ tab.description }</p>
						{ visibleFields( payload.fields, version, tab.name ).map( ( field ) => (
							<div className={ `owa-wp-field owa-wp-field-${ field.key }` } key={ field.key }>
								<Field
									field={ field }
									payload={ payload }
									values={ values }
									setValue={ setValue }
									secrets={ secrets }
									setSecret={ setSecret }
									sites={ sites }
									version={ version }
									server={ { server, onCheck: checkServer, checking } }
								/>
								<FieldError message={ errors[ field.key ] } />
							</div>
						) ) }
					</div>
				) }
			</TabPanel>
			{ canSave( payload, values, secrets, server ) && (
				<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving }>
					Save Changes
				</Button>
			) }
		</div>
	);
}

const root = document.getElementById( 'owa-wp-settings' );

if ( root ) {
	createRoot( root ).render( <SettingsPage /> );
}
