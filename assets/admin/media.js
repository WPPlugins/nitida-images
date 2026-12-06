// Nitida Images: "Nitida" column of the Media Library list. Convert and Restore buttons call the REST routes.
// Text comes from the script module data (translated in PHP); everything is written with textContent.

const dataEl = document.getElementById( 'wp-script-module-data-nitida-images-media' );
const D = dataEl ? JSON.parse( dataEl.textContent ) : null;
const L = D && D.labels ? D.labels : {};

function restUrl( path ) {
	const u = new URL( D.rest, window.location.href );
	const route = u.searchParams.get( 'rest_route' ); // Plain permalinks: the route is a query argument.
	if ( null !== route ) {
		u.searchParams.set( 'rest_route', route.replace( /\/$/, '' ) + path );
	} else {
		u.pathname = u.pathname.replace( /\/$/, '' ) + path;
	}
	return u.toString();
}

async function call( path ) {
	const res = await fetch( restUrl( path ), { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': D.nonce } } );
	const fresh = res.headers.get( 'X-WP-Nonce' );
	if ( fresh ) {
		D.nonce = fresh;
	}
	let body = null;
	try {
		body = await res.json();
	} catch ( e ) {
		body = null;
	}
	if ( ! res.ok ) {
		throw new Error( ( body && body.message ) || 'HTTP ' + res.status );
	}
	return body || {};
}

// Which buttons make sense for a status.
function applyStatus( cell, status, savedPct ) {
	cell.dataset.ntStatus = status;
	const badge = cell.querySelector( '.nt-badge' );
	if ( badge ) {
		badge.className = 'nt-badge nt-badge-' + status;
		badge.textContent = L[ status ] || status;
	}
	const saved = cell.querySelector( '.nt-saved' );
	if ( saved ) {
		saved.textContent = null !== savedPct && undefined !== savedPct && savedPct > 0 ? L.saved.replace( '%s', Math.round( savedPct ) ) : '';
	}
	const error = cell.querySelector( '.nt-error' );
	if ( error ) {
		error.hidden = true;
	}
	const convert = cell.querySelector( '[data-nt-action="convert"]' );
	const restore = cell.querySelector( '[data-nt-action="restore"]' );
	if ( convert ) {
		convert.hidden = ! [ 'none', 'partial', 'error' ].includes( status );
	}
	if ( restore ) {
		restore.hidden = 'none' === status;
	}
}

function say( cell, text ) {
	const live = cell.querySelector( '[data-nt-live]' );
	if ( live ) {
		live.textContent = text;
	}
}

async function onClick( button ) {
	const cell = button.closest( '.nt-cell' );
	if ( ! cell || button.disabled ) {
		return;
	}
	const id = parseInt( cell.dataset.ntId, 10 );
	const action = button.dataset.ntAction;
	if ( ! id || ! [ 'convert', 'restore' ].includes( action ) ) {
		return;
	}
	const label = button.textContent;
	cell.querySelectorAll( 'button' ).forEach( ( b ) => ( b.disabled = true ) );
	button.textContent = L.working;
	say( cell, L.working );
	try {
		const r = await call( '/attachments/' + id + '/' + action );
		const status = r.status && 'string' === typeof r.status ? r.status : 'restore' === action ? 'none' : 'done';
		applyStatus( cell, status, 'restore' === action ? null : r.saved_pct );
		say( cell, 'restore' === action ? L.restored : r.queued ? L.queued : L.converted );
	} catch ( err ) {
		say( cell, L.failed.replace( '%s', err.message ) );
		const error = cell.querySelector( '.nt-error' );
		if ( error ) {
			error.textContent = err.message;
			error.hidden = false;
		}
	}
	button.textContent = label;
	cell.querySelectorAll( 'button' ).forEach( ( b ) => ( b.disabled = false ) );
}

if ( D ) {
	document.addEventListener( 'click', ( e ) => {
		const button = e.target.closest ? e.target.closest( '.nt-cell [data-nt-action]' ) : null;
		if ( button ) {
			onClick( button );
		}
	} );
}
