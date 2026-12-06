// Nitida Images: migration card (Media > Nitida Images).
//
// Finds the WebP/AVIF files other image plugins already made and keeps them: files at our own names are adopted,
// files elsewhere are copied. Both the scan and the run work in batches on the server; this script only calls the
// routes in a loop and shows the state. All text comes from the script module data (translated in PHP) and is
// written with textContent.

const dataEl = document.getElementById( 'wp-script-module-data-nitida-images-migrate' );
const D = dataEl ? JSON.parse( dataEl.textContent ) : null;
const S = D && D.strings ? D.strings : {};
const $ = ( id ) => document.getElementById( id );

/* ------------------------------------------------------------------ helpers */

let numberFormat;
try {
	numberFormat = new Intl.NumberFormat( document.documentElement.lang || undefined );
} catch ( e ) {
	numberFormat = { format: ( n ) => String( n ) };
}
const fmtNum = ( n ) => numberFormat.format( Number( n ) || 0 );

function fmtBytes( n ) {
	n = Number( n ) || 0;
	if ( n >= 1073741824 ) {
		return ( n / 1073741824 ).toFixed( 2 ) + ' GB';
	}
	if ( n >= 1048576 ) {
		return ( n / 1048576 ).toFixed( 1 ) + ' MB';
	}
	return Math.max( 0, Math.round( n / 1024 ) ) + ' KB';
}

// Minimal sprintf for translated strings: %s, %d and numbered %1$s.
function sprintf( tpl, ...args ) {
	let i = 0;
	return String( tpl ).replace( /%(?:(\d+)\$)?([sd])/g, ( m, pos, type ) => {
		const v = args[ pos ? Number( pos ) - 1 : i++ ];
		return 'd' === type ? fmtNum( v ) : String( v );
	} );
}

const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

function el( tag, text, className ) {
	const node = document.createElement( tag );
	if ( undefined !== text && null !== text ) {
		node.textContent = text;
	}
	if ( className ) {
		node.className = className;
	}
	return node;
}

function clear( node ) {
	while ( node && node.firstChild ) {
		node.removeChild( node.firstChild );
	}
}

/* ------------------------------------------------------------------ REST */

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

async function api( path, json ) {
	const res = await fetch( restUrl( path ), {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': D.nonce, 'Content-Type': 'application/json' },
		body: JSON.stringify( json || {} ),
	} );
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
		const err = new Error( ( body && body.message ) || 'HTTP ' + res.status );
		err.status = res.status;
		throw err;
	}
	return body;
}

// Network errors and 5xx are retried (the server may be busy); 4xx are not.
async function apiRetry( path, json ) {
	let last;
	for ( let attempt = 1; attempt <= 3; attempt++ ) {
		try {
			return await api( path, json );
		} catch ( err ) {
			last = err;
			if ( err.status && err.status < 500 ) {
				break;
			}
			await sleep( 1000 * attempt );
		}
	}
	throw last;
}

/* ------------------------------------------------------------------ view */

let state = D ? D.state : null;
let busy = false;
let stopRequested = false;

function setStatus( text ) {
	const node = $( 'nt-mg-status' );
	if ( node ) {
		node.textContent = text;
	}
}

function setProgress( done, total ) {
	const bar = $( 'nt-mg-progress' );
	if ( ! bar ) {
		return;
	}
	bar.hidden = false;
	bar.value = total > 0 ? Math.min( 100, Math.round( ( done / total ) * 100 ) ) : 100;
}

function renderWarnings( st ) {
	const box = $( 'nt-mg-warnings' );
	clear( box );
	( st.warnings || [] ).forEach( ( text ) => box.appendChild( el( 'p', text, 'nt-keepopen' ) ) );
}

function sourceTitle( src ) {
	let flag = S.leftovers;
	if ( src.active ) {
		flag = S.active;
	} else if ( src.installed ) {
		flag = S.installed;
	}
	return src.label + ' (' + flag + ')';
}

function renderSources( st ) {
	const box = $( 'nt-mg-sources' );
	clear( box );
	const scanned = '' !== st.scan.status;
	const rows = ( st.sources || [] ).slice();
	if ( st.other > 0 ) {
		rows.push( { label: S.otherFiles, other: true, adopt: st.other, copy: 0, notes: [], backups: [], delivery: [] } );
	}
	if ( ! rows.length ) {
		return;
	}
	const table = el( 'table', null, 'nt-table' );
	const body = el( 'tbody' );
	rows.forEach( ( src ) => {
		const tr = el( 'tr' );
		tr.appendChild( el( 'th', src.other ? src.label : sourceTitle( src ) ) );
		const td = el( 'td' );
		td.appendChild( el( 'div', scanned ? sprintf( S.counts, src.adopt, src.copy ) : S.notScanned ) );
		( src.backups || [] ).forEach( ( b ) => {
			td.appendChild( el( 'div', sprintf( b.partial ? S.backupMore : S.backup, b.path, b.files, fmtBytes( b.bytes ) ), 'nt-muted' ) );
		} );
		if ( src.notes && src.notes.length ) {
			const details = el( 'details', null, 'nt-details' );
			details.appendChild( el( 'summary', S.details ) );
			src.notes.forEach( ( note ) => details.appendChild( el( 'p', note ) ) );
			td.appendChild( details );
		}
		tr.appendChild( td );
		body.appendChild( tr );
	} );
	table.appendChild( body );
	box.appendChild( table );
}

function addStat( list, label, value ) {
	const wrap = el( 'div', null, 'nt-stat' );
	wrap.appendChild( el( 'dt', label ) );
	wrap.appendChild( el( 'dd', fmtNum( value ) ) );
	list.appendChild( wrap );
}

function renderRun( st ) {
	const list = $( 'nt-mg-stats' );
	const reasons = $( 'nt-mg-reasons' );
	const errors = $( 'nt-mg-errors' );
	const touched = '' !== st.run.status;
	list.hidden = ! touched;
	clear( list );
	clear( reasons );
	clear( errors );
	reasons.hidden = true;
	errors.hidden = true;
	if ( ! touched ) {
		return;
	}
	addStat( list, S.adopted, st.run.adopted );
	addStat( list, S.copied, st.run.copied );
	addStat( list, S.skipped, st.run.skipped );
	addStat( list, S.errors, st.run.errors );
	const codes = Object.keys( st.run.reasons || {} );
	if ( codes.length ) {
		reasons.hidden = false;
		reasons.appendChild( el( 'h3', S.reasonsTitle ) );
		const ul = el( 'ul', null, 'nt-muted' );
		codes.forEach( ( code ) => {
			ul.appendChild( el( 'li', fmtNum( st.run.reasons[ code ] ) + ' × ' + ( ( S.reasons && S.reasons[ code ] ) || code ) ) );
		} );
		reasons.appendChild( ul );
	}
	if ( ( st.run.log || [] ).length ) {
		errors.hidden = false;
		st.run.log.forEach( ( item ) => errors.appendChild( el( 'li', sprintf( S.errorItem, item.id, item.size, item.format, item.message ) ) ) );
	}
}

function render( st ) {
	state = st;
	$( 'nt-mg-report' ).hidden = ! ( ( st.sources && st.sources.length ) || st.other > 0 || '' !== st.scan.status || '' !== st.run.status );
	renderWarnings( st );
	renderSources( st );
	renderRun( st );
	updateButtons();
}

function hasWork() {
	return state && state.scan.adopt + state.scan.copy > 0; // The totals include files no known plugin claims.
}

function runLabel() {
	if ( state.run.status === 'running' && state.run.processed > 0 ) {
		return S.continue;
	}
	return state.run.status === 'done' ? S.startAgain : S.start;
}

function updateButtons() {
	const scan = $( 'nt-mg-scan' );
	const run = $( 'nt-mg-run' );
	const stop = $( 'nt-mg-stop' );
	scan.disabled = busy;
	scan.textContent = busy ? S.scanning : S.scan;
	run.hidden = ! ( state && state.scan.status === 'done' && hasWork() );
	run.disabled = busy;
	run.textContent = state ? runLabel() : S.start;
	stop.hidden = ! busy;
}

/* ------------------------------------------------------------------ loops */

// One request; while the server is busy converting (it holds the lock) wait and ask again.
async function call( path, reset ) {
	for ( let attempt = 0; attempt < 60; attempt++ ) {
		const st = await apiRetry( path, { reset } );
		if ( ! st.busy ) {
			return st;
		}
		setStatus( S.busy );
		if ( stopRequested ) {
			return st;
		}
		await sleep( 2000 );
	}
	throw new Error( S.busy );
}

async function loop( path, kind, first, message ) {
	busy = true;
	stopRequested = false;
	updateButtons();
	try {
		let st = await call( path, first );
		render( st );
		while ( ! st.busy && ! st.unavailable && st[ kind ].status === 'running' && ! stopRequested ) {
			setStatus( sprintf( message, st[ kind ].processed, st[ kind ].total ) );
			setProgress( st[ kind ].processed, st[ kind ].total );
			st = await call( path, false );
			render( st );
		}
		return st;
	} catch ( err ) {
		setStatus( S.connection + ' (' + err.message + ')' );
		return null;
	} finally {
		busy = false;
		updateButtons();
	}
}

async function doScan() {
	const st = await loop( '/migrate/scan', 'scan', true, S.scanProgress );
	if ( ! st || st.busy ) {
		return;
	}
	if ( st.unavailable ) {
		setStatus( S.unavailable );
		return;
	}
	if ( stopRequested ) {
		setStatus( S.stopped );
		return;
	}
	setProgress( 1, 1 );
	const found = st.scan.adopt + st.scan.copy;
	let text = found > 0 ? sprintf( S.scanDone, st.scan.adopt, st.scan.copy ) : S.scanNothing;
	if ( st.scan.skipped > 0 ) {
		text += ' ' + sprintf( S.scanSkipped, st.scan.skipped );
	}
	setStatus( text );
}

async function doRun() {
	// A run that was stopped (or whose tab was closed) continues at its cursor; anything else starts again.
	const first = ! ( state.run.status === 'running' && state.run.processed > 0 );
	const st = await loop( '/migrate/run', 'run', first, S.running );
	if ( ! st || st.busy ) {
		return;
	}
	if ( st.unavailable ) {
		setStatus( S.unavailable );
		return;
	}
	if ( stopRequested ) {
		setStatus( S.stopped );
		return;
	}
	setProgress( 1, 1 );
	setStatus( sprintf( S.runDone, st.run.adopted, st.run.copied, st.run.skipped ) );
}

function init() {
	if ( ! D || ! $( 'nt-mg-scan' ) ) {
		return;
	}
	$( 'nt-mg-scan' ).addEventListener( 'click', doScan );
	$( 'nt-mg-run' ).addEventListener( 'click', doRun );
	$( 'nt-mg-stop' ).addEventListener( 'click', () => {
		stopRequested = true;
	} );
	render( state );
	if ( state.run.status === 'running' && state.run.processed > 0 ) {
		setStatus( S.stopped );
	}
}

init();
