/**
 * Which fields and tabs the site settings page shows.
 *
 * The version is the one the server detected at the saved endpoint ("1" or
 * "2"), or "" while none is known: then only the endpoint shows. A field
 * tagged with a version shows only for that version. A field the network
 * manages is hidden, unless it is shown read-only (the Website ID the network
 * assigned).
 */
export function isVisible( field, version ) {
	if ( field.managed && ! field.readonly ) {
		return false;
	}
	if ( ! version ) {
		return field.type === 'url';
	}
	return ! field.version || field.version === version;
}

export function visibleFields( fields, version, section ) {
	return fields.filter( ( field ) => isVisible( field, version ) && ( ! section || field.section === section ) );
}

/** A field's title and description for the detected version: 2.x has its own wording for some. */
export function fieldText( field, version ) {
	const v2 = version === '2' ? field.v2 || {} : {};
	return { title: v2.title || field.title, description: v2.description || field.description };
}

/**
 * What is left to set up, as the server found it in the saved settings; none
 * while tracking is off.
 */
export function setupNotices( payload, values ) {
	if ( ! Number( values.enable ) ) {
		return [];
	}
	return payload.notices || [];
}

/**
 * The server the page shows: the saved endpoint's (payload.server) while the
 * field holds the saved URL; else the result of checking what the field
 * holds ($checked), while it still holds that; else one not checked yet.
 */
export function shownServer( payload, values, checked ) {
	const url = values.owaEndpoint || '';
	if ( payload.server.network || url === payload.server.url ) {
		return payload.server;
	}
	if ( checked && checked.url === url ) {
		return checked;
	}
	return { version: '', url, identified: false, reason: '', checkedAt: 0, network: false, unchecked: true };
}

/**
 * What the page says about the shown server:
 * - "network": the network administrator manages it; nothing is said.
 * - "none": no URL in the field.
 * - "unchecked": a URL that is not the saved one and was not checked.
 * - "unidentified": a URL, and no version was ever found there.
 * - "stale": the last check found no version; the one found before is used.
 * - "identified": the last check found the version shown.
 */
export function serverState( server ) {
	if ( server.network ) {
		return 'network';
	}
	if ( ! server.url ) {
		return 'none';
	}
	if ( server.unchecked ) {
		return 'unchecked';
	}
	if ( ! server.version ) {
		return 'unidentified';
	}
	return server.identified ? 'identified' : 'stale';
}

/**
 * Whether Save Changes shows. Emptying a saved endpoint can always be saved.
 * Otherwise the server has to be identified, and for a URL that is not the
 * saved one (a new setup, or another server) its version's credentials have
 * to be there, saved or typed.
 */
export function canSave( payload, values, secrets, server ) {
	const url = values.owaEndpoint || '';
	if ( url === '' ) {
		return Boolean( payload.server.url );
	}
	if ( ! server.version ) {
		return false;
	}
	if ( server.network || url === payload.server.url ) {
		return true;
	}
	return visibleFields( payload.fields, server.version )
		.filter( ( field ) => field.type === 'secret' || field.type === 'app_password' )
		.every( ( field ) => {
			const edit = secrets[ field.key ] || {};
			return Boolean( edit.value ) || ( Boolean( payload.secrets[ field.key ] ) && ! edit.clear );
		} );
}

/** The tabs that have something to show. */
export function visibleSections( sections, fields, version ) {
	return sections.filter( ( section ) => visibleFields( fields, version, section.name ).length > 0 );
}

/**
 * The link to the Website ID's tracking tag screen in OWA shows only for what
 * is saved: the server builds it from the saved settings, so it is hidden
 * while the endpoint or the Website ID differs from them.
 */
export function showTagSettingsLink( payload, values ) {
	return Boolean( payload.tagSettingsUrl ) &&
		[ 'owaEndpoint', 'siteId' ].every( ( key ) => values[ key ] === payload.values[ key ] );
}

/**
 * The Website ID picker shows once OWA has returned its list with the saved
 * credentials, and stays up while the list is fetched again after a save. A
 * Website ID the network assigned is shown read-only whatever OWA says.
 */
export function showPicker( field, sites ) {
	return Boolean( field.readonly || sites.loaded );
}
