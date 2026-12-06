// Nitida Images: bulk screen (Media > Nitida Images).
//
// Two engines drive the same bulk state on the server:
//  - browser: a pool of Blob URL module workers, each with its own wasm-vips instance (core module
//    @wordpress/vips/worker). Needs crossOriginIsolated. Claims jobs from /bulk/jobs, uploads results.
//  - server: this screen calls /bulk/tick in a loop while it stays open.
// All text comes from the script module data (translated in PHP). Everything is written with textContent.

const dataEl = document.getElementById( 'wp-script-module-data-nitida-images-bulk' );
const D = dataEl ? JSON.parse( dataEl.textContent ) : null;
const S = D && D.strings ? D.strings : {};
const $ = ( id ) => document.getElementById( id );

const LOAD_MS = 180000; // Module download and compile (about 3.7 MB gzip on the first run).
const FIRST_MS = 60000; // First conversion per worker: the core module hangs silently without isolation.
const NEXT_MS = 120000; // Every later conversion.
const MAX_RESPAWNS = 3;
const MAX_ENCODER_STREAK = 12;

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

function setText( id, text ) {
	const node = $( id );
	if ( node && node.textContent !== text ) {
		node.textContent = text;
	}
}

function show( id, on ) {
	const node = $( id );
	if ( node ) {
		node.hidden = ! on;
	}
}

/* ------------------------------------------------------------------ REST */

function restUrl( path, query ) {
	const u = new URL( D.rest, window.location.href );
	const route = u.searchParams.get( 'rest_route' ); // Plain permalinks: the route is a query argument.
	if ( null !== route ) {
		u.searchParams.set( 'rest_route', route.replace( /\/$/, '' ) + path );
	} else {
		u.pathname = u.pathname.replace( /\/$/, '' ) + path;
	}
	if ( query ) {
		Object.keys( query ).forEach( ( k ) => u.searchParams.set( k, query[ k ] ) );
	}
	return u.toString();
}

async function api( path, opts = {} ) {
	const init = { method: opts.method || 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': D.nonce } };
	if ( opts.keepalive ) {
		init.keepalive = true; // Survives a page navigation (small bodies only).
	}
	if ( undefined !== opts.json ) {
		init.headers[ 'Content-Type' ] = 'application/json';
		init.body = JSON.stringify( opts.json );
	} else if ( opts.body ) {
		init.headers[ 'Content-Type' ] = 'application/octet-stream';
		init.body = opts.body;
	}
	const res = await fetch( restUrl( path, opts.query ), init );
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
		err.code = body && body.code ? String( body.code ) : '';
		throw err;
	}
	return body;
}

// Network errors and 5xx are retried (the server may be busy converting); 4xx are not.
async function apiRetry( path, opts ) {
	let last;
	for ( let attempt = 1; attempt <= 3; attempt++ ) {
		try {
			return await api( path, opts );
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

/* ------------------------------------------------------------------ state */

let state = null; // Bulk state from the server.
let lastStats = null; // Stats::summary() from /status.
const run = {
	active: false, // A loop of this tab is driving the bulk.
	engine: '', // browser | server
	phase: '', // loading | browser | server
	pausing: false,
	stop: false,
	inflight: 0,
	workers: 0,
	browserFailed: false,
	notice: '', // Message that explains the current situation (fallback, connection lost).
	encoderStreak: 0,
	broken: false,
	workerList: [],
};
const recentErrors = [];
let lastProcessed = -1;

function browserWhy() {
	if ( ! D.browser ) {
		return D.browserWhy || S.whyUnavailable;
	}
	if ( true !== window.crossOriginIsolated || 'undefined' === typeof SharedArrayBuffer ) {
		return S.whyIsolated;
	}
	if ( 'undefined' === typeof Worker ) {
		return S.whyNoWorker;
	}
	return '';
}

function browserUsable() {
	return '' === browserWhy() && ! run.browserFailed;
}

function poolSize() {
	const cores = navigator.hardwareConcurrency || 2;
	let n = Math.min( 4, Math.max( 1, cores - 1 ) );
	if ( navigator.deviceMemory ) {
		n = Math.min( n, Math.max( 1, Math.floor( navigator.deviceMemory / 2 ) ) ); // About 1.2 GB per vips instance on a 12 MP image.
	}
	return n;
}

/* ------------------------------------------------------------------ UI */

function percent() {
	if ( ! state || ! state.total ) {
		return 0;
	}
	return Math.max( 0, Math.min( 100, Math.floor( ( state.processed / state.total ) * 100 ) ) );
}

function renderStats() {
	const s = state || {};
	setText( 'nt-n-processed', fmtNum( s.processed ) + ' / ' + fmtNum( s.total ) );
	setText( 'nt-n-skipped', fmtNum( s.skipped ) );
	setText( 'nt-n-errors', fmtNum( s.errors ) );
	const saved = Math.max( 0, ( Number( s.bytes_before ) || 0 ) - ( Number( s.bytes_after ) || 0 ) );
	const pct = s.bytes_before ? Math.round( ( saved / s.bytes_before ) * 100 ) : 0;
	setText( 'nt-n-saved', fmtBytes( saved ) + ( s.bytes_before ? ' (' + fmtNum( pct ) + ' %)' : '' ) );

	setText( 'nt-percent', 'loading' === run.phase || ( ! run.active && ( ! state || 'idle' === state.status ) ) ? '' : sprintf( S.percent, percent() ) );

	const bar = $( 'nt-progress' );
	if ( bar ) {
		if ( 'loading' === run.phase ) {
			bar.removeAttribute( 'value' ); // Indeterminate while the engine loads.
		} else {
			bar.value = percent();
		}
	}
}

function renderLibrary() {
	const s = lastStats;
	if ( ! s ) {
		return;
	}
	setText( 'nt-lib-images', fmtNum( s.images ) );
	setText( 'nt-lib-optimized', fmtNum( s.optimized ) );
	const pct = s.saved_pct ? ' (' + fmtNum( Math.round( s.saved_pct ) ) + ' %)' : '';
	setText( 'nt-lib-saved', fmtBytes( s.saved ) + pct );
}

function statusMessage() {
	if ( run.notice ) {
		return run.notice;
	}
	const st = state ? state.status : 'idle';
	if ( run.active ) {
		if ( run.pausing ) {
			return S.pausing;
		}
		if ( 'loading' === run.phase ) {
			return S.loading;
		}
		return 'browser' === run.engine ? sprintf( S.runningBrowser, run.workers ) : S.runningServer;
	}
	if ( 'running' === st ) {
		return D && D.background ? S.background : S.stalled;
	}
	if ( 'paused' === st ) {
		return S.paused;
	}
	if ( 'done' === st ) {
		return S.done;
	}
	return S.ready;
}

function renderControls() {
	const st = state ? state.status : 'idle';
	const running = 'running' === st;
	show( 'nt-start', ! run.active && ! running && 'paused' !== st );
	setText( 'nt-start', 'done' === st ? S.startAgain : S.start );
	show( 'nt-pause', run.active || running );
	const pause = $( 'nt-pause' );
	if ( pause ) {
		pause.disabled = run.pausing;
		pause.textContent = run.pausing ? S.pausing : S.pause;
	}
	// A run driven in the background by the server can be continued here too: the browser engine is faster.
	const here = running && D && D.background && '' === browserWhy();
	show( 'nt-resume', ! run.active && ( ( running && ! ( D && D.background ) ) || here || 'paused' === st ) );
	setText( 'nt-resume', here ? S.continueHere : ( running ? S.continue : S.resume ) );
	show( 'nt-loading', run.active && 'loading' === run.phase );
	show( 'nt-keepopen', run.active ); // Both engines stop when the tab closes; only the server engine gets the Pro hint.

	const box = $( 'nt-bulk' );
	if ( box ) {
		box.setAttribute( 'aria-busy', run.active ? 'true' : 'false' );
		box.dataset.state = run.active ? 'working' : st;
	}
	const restore = $( 'nt-restore' );
	if ( restore ) {
		restore.disabled = run.active || running;
	}
	syncHints();
}

function renderErrors() {
	const list = $( 'nt-errors' );
	if ( ! list ) {
		return;
	}
	list.textContent = '';
	recentErrors.slice( -10 ).reverse().forEach( ( e ) => {
		const li = document.createElement( 'li' );
		li.textContent = sprintf( S.errorItem, e.id, e.title || '', e.text );
		list.append( li );
	} );
	show( 'nt-errors-box', recentErrors.length > 0 );
}

// The live region holds the phase message only; the percentage sits next to it, computed from the same state.
function renderStatus() {
	let msg = statusMessage();
	setText( 'nt-status', msg );
}

function render() {
	renderStats();
	renderControls();
	renderStatus();
	renderErrors();
}

// At most one Pro hint at a time: the "bulk with the server engine" hint replaces the static one while it applies.
function syncHints() {
	const bulkHint = $( 'nt-hint-bulk' );
	const staticHint = $( 'nt-hint-static' );
	const bulkOn = !! bulkHint && run.active && 'server' === run.engine;
	if ( bulkHint ) {
		bulkHint.hidden = ! bulkOn;
	}
	if ( staticHint ) {
		staticHint.hidden = bulkOn;
	}
}

function applyState( next ) {
	if ( ! next || 'object' !== typeof next || ! next.status ) {
		return;
	}
	lastProcessed = state ? state.processed : -1;
	state = next;
	renderStats();
	renderStatus();
}

function addError( id, title, text ) {
	recentErrors.push( { id, title, text } );
	if ( recentErrors.length > 50 ) {
		recentErrors.shift();
	}
	renderErrors();
}

function reasonText( reason, message ) {
	const base = ( S.reasons && S.reasons[ reason ] ) || reason || '';
	return message ? ( base ? base + ': ' : '' ) + message : base;
}

let refreshing = false;
async function refreshStatus() {
	if ( refreshing ) {
		return;
	}
	refreshing = true;
	try {
		const s = await api( '/status', { method: 'GET' } );
		if ( s && s.bulk && ! run.active ) {
			applyState( s.bulk );
		}
		if ( s && s.stats ) {
			lastStats = s.stats;
			renderLibrary();
		}
		if ( s && s.delivery ) {
			renderDelivery( s.delivery );
		}
	} catch ( e ) {
		// The screen still works without the status numbers.
	}
	refreshing = false;
	render();
}

function renderDelivery( d ) {
	if ( ! d ) {
		return;
	}
	const mode = d.active && S.delivery && S.delivery[ d.active ] ? S.delivery[ d.active ] : S.delivery && S.delivery.off;
	let text = mode || '';
	if ( d.error ) {
		text += ' (' + d.error + ')';
	}
	setText( 'nt-delivery-text', text );
}

/* ------------------------------------------------------------------ browser engine */

// Fetches the worker source and turns it into a Blob URL: workers from a static URL are blocked under COEP.
async function workerBlobUrl() {
	const res = await fetch( D.workerUrl, { credentials: 'same-origin' } );
	if ( ! res.ok ) {
		throw new Error( 'worker.js: HTTP ' + res.status );
	}
	return URL.createObjectURL( new Blob( [ await res.text() ], { type: 'text/javascript' } ) );
}

// The core module is a dynamic dependency, so it is in the import map. The workers need its absolute URL.
function vipsUrl() {
	try {
		return import.meta.resolve( D.vipsModule );
	} catch ( e ) {
		const map = document.querySelector( 'script[type="importmap"]' );
		let json = {};
		try {
			json = map ? JSON.parse( map.textContent ) : {};
		} catch ( err ) {
			json = {};
		}
		const rel = json.imports && json.imports[ D.vipsModule ];
		return rel ? new URL( rel, window.location.href ).href : '';
	}
}

async function tinyJpeg() {
	const c = document.createElement( 'canvas' );
	c.width = 32;
	c.height = 32;
	const g = c.getContext( '2d' );
	g.fillStyle = '#3a7';
	g.fillRect( 0, 0, 32, 32 );
	g.fillStyle = '#e52';
	g.fillRect( 8, 8, 16, 16 );
	const blob = await new Promise( ( resolve ) => c.toBlob( resolve, 'image/jpeg', 0.9 ) );
	if ( ! blob ) {
		throw new Error( 'canvas' );
	}
	return blob.arrayBuffer();
}

class PoolWorker {
	constructor( blobUrl ) {
		this.worker = new Worker( blobUrl, { type: 'module' } );
		this.pending = new Map();
		this.seq = 0;
		this.converted = false;
		this.dead = false;
		this.worker.onmessage = ( e ) => {
			const m = e.data || {};
			const p = this.pending.get( m.id );
			if ( ! p ) {
				return;
			}
			this.pending.delete( m.id );
			clearTimeout( p.timer );
			if ( m.ok ) {
				p.resolve( m );
			} else {
				p.reject( new Error( m.error || 'worker error' ) );
			}
		};
		const failed = ( e ) => this.fail( new Error( e && e.message ? e.message : 'worker failed' ) );
		this.worker.onerror = failed;
		this.worker.onmessageerror = failed;
	}

	fail( err ) {
		this.dead = true;
		this.pending.forEach( ( p ) => {
			clearTimeout( p.timer );
			p.reject( err );
		} );
		this.pending.clear();
	}

	call( msg, ms, transfer ) {
		return new Promise( ( resolve, reject ) => {
			if ( this.dead ) {
				reject( new Error( 'worker stopped' ) );
				return;
			}
			const id = ++this.seq;
			const timer = setTimeout( () => {
				this.fail( new Error( S.timeout ) );
				this.worker.terminate();
			}, ms );
			this.pending.set( id, { resolve, reject, timer } );
			this.worker.postMessage( { ...msg, id }, transfer || [] );
		} );
	}

	// Imports the core module, then runs a first conversion on a tiny image (60 s limit).
	async start( url, tiny ) {
		await this.call( { type: 'load', url }, LOAD_MS );
		const copy = tiny.slice( 0 );
		await this.convert( copy, 'image/jpeg', 'image/webp', 0.8, true );
	}

	// Resolves to { buffer, q }: q is the quality an add-on worker reports it used (smart quality), else null.

	// `extra` is the job's opaque `worker` field: an add-on's worker (set through nitida_images_bulk_data) may use it,
	// the free worker ignores it. `size` lets such a worker know which size it converts.
	async convert( buffer, inType, outType, quality, stripMeta, extra, size ) {
		const r = await this.call( { type: 'convert', buffer, inType, outType, quality, stripMeta, extra: extra || null, size: size || null }, this.converted ? NEXT_MS : FIRST_MS, [ buffer ] );
		this.converted = true;
		const q = r.smart && Number.isInteger( r.smart.q ) && r.smart.q >= 1 && r.smart.q <= 100 ? r.smart.q : null;
		return { buffer: r.buffer, q };
	}

	terminate() {
		this.dead = true;
		this.pending.forEach( ( p ) => clearTimeout( p.timer ) );
		this.pending.clear();
		this.worker.terminate();
	}
}

async function spawnWorker( ctx ) {
	const w = new PoolWorker( ctx.blobUrl );
	try {
		await w.start( ctx.vipsUrl, ctx.tiny );
	} catch ( err ) {
		w.terminate();
		throw err;
	}
	return w;
}

// The first worker proves that the engine works (isolation, module, wasm). Only then are the others started.
async function startPool( ctx ) {
	const first = await spawnWorker( ctx );
	const wanted = poolSize();
	const rest = await Promise.all(
		Array.from( { length: wanted - 1 }, () => spawnWorker( ctx ).catch( () => null ) )
	);
	return [ first, ...rest.filter( Boolean ) ];
}

async function fetchBuffer( url ) {
	const res = await fetch( url, { credentials: 'same-origin', cache: 'no-cache' } );
	if ( ! res.ok ) {
		throw new Error( sprintf( S.fetchFailed, res.status ) );
	}
	return res.arrayBuffer();
}

async function uploadVariant( id, size, format, buffer, q ) {
	const query = { size, format };
	if ( q ) {
		query.q = q;
	}
	return api( '/attachments/' + id + '/variant', { query, body: buffer } );
}

function failure( size, format, reason, message ) {
	return { size, format, status: 'error', reason, message: String( message || '' ).slice( 0, 200 ) };
}

// Converts every size of one attachment. Fills `results` with what the browser did not upload and `handled` with
// every "size|format" that has an outcome, so the caller can still report the rest if this throws half way.
async function processJob( worker, job, results, handled ) {
	const quality = job.quality || {};
	const done = ( size, format ) => handled.add( size + '|' + format );
	const fail = ( size, format, reason, message ) => {
		results.push( failure( size, format, reason, message ) );
		done( size, format );
	};
	for ( const item of job.sizes || [] ) {
		const formats = item.formats || [];
		if ( ! formats.length ) {
			continue;
		}
		let buffer = null;
		try {
			buffer = worker.dead ? null : await fetchBuffer( item.url );
		} catch ( err ) {
			formats.forEach( ( f ) => fail( item.size, f, 'encoder', err.message ) );
			continue;
		}
		if ( ! buffer ) {
			formats.forEach( ( f ) => fail( item.size, f, 'encoder', S.workerStopped ) );
			continue;
		}
		const sourceBytes = buffer.byteLength; // The buffer is transferred to the worker, so read this first.
		for ( let i = 0; i < formats.length; i++ ) {
			const format = formats[ i ];
			if ( worker.dead ) {
				fail( item.size, format, 'encoder', S.workerStopped );
				continue;
			}
			let out;
			let usedQ = null;
			try {
				const input = i < formats.length - 1 ? buffer.slice( 0 ) : buffer;
				const res = await worker.convert( input, item.mime, 'image/' + format, undefined === quality[ format ] ? 0.8 : quality[ format ], false !== job.strip, job.worker, item.size );
				out = res.buffer;
				usedQ = res.q;
				run.encoderStreak = 0;
			} catch ( err ) {
				run.encoderStreak++;
				fail( item.size, format, 'encoder', err.message );
				continue;
			}
			if ( out.byteLength >= sourceBytes ) {
				results.push( { size: item.size, format, status: 'skipped', reason: 'larger', message: '' } );
				done( item.size, format );
				continue;
			}
			try {
				await uploadVariant( job.id, item.size, format, out, usedQ );
				done( item.size, format );
			} catch ( err ) {
				const code = err.code && 0 === err.code.indexOf( 'nt_' ) ? err.code : 'encoder';
				fail( item.size, format, code, err.message );
			}
		}
	}
}

// Completes that could not be sent (the page was navigating away, the connection dropped) are kept and retried.
const unsent = [];

async function sendComplete( job, results ) {
	try {
		applyState( await apiRetry( '/attachments/' + job.id + '/complete', { json: { results }, keepalive: true } ) );
		return true;
	} catch ( err ) {
		return false;
	}
}

// Never throws. Without /complete the lease would only end after five minutes.
async function completeJob( job, results ) {
	try {
		if ( ! ( await sendComplete( job, results ) ) ) {
			await sleep( 1500 );
			if ( ! ( await sendComplete( job, results ) ) ) {
				unsent.push( { job, results } );
			}
		}
		results.forEach( ( r ) => {
			if ( 'error' === r.status ) {
				addError( job.id, job.title, reasonText( r.reason, r.message ) );
			}
		} );
	} catch ( err ) {
		unsent.push( { job, results } );
	}
}

async function flushUnsent( attempts ) {
	for ( let n = 0; n < attempts && unsent.length; n++ ) {
		const list = unsent.splice( 0, unsent.length );
		for ( const item of list ) {
			if ( ! ( await sendComplete( item.job, item.results ) ) ) {
				unsent.push( item );
			}
		}
		if ( unsent.length ) {
			await sleep( 2000 );
		}
	}
}

// Hands out one job at a time, so a pause leaves no claimed-but-unstarted work behind.
async function claim() {
	while ( run.active && ! run.pausing && ! run.stop ) {
		if ( unsent.length ) {
			await flushUnsent( 1 );
		}
		let r;
		try {
			r = await apiRetry( '/bulk/jobs', { json: { limit: 1 } } );
		} catch ( err ) {
			run.notice = S.connection;
			run.stop = true;
			return null;
		}
		applyState( r && r.state );
		if ( r && r.jobs && r.jobs.length ) {
			return r.jobs[ 0 ];
		}
		if ( ! state || 'running' !== state.status ) {
			return null;
		}
		// Other slots still hold leases, or some attachments had nothing left to do.
		await sleep( state.processed !== lastProcessed ? 200 : 1500 );
	}
	return null;
}

// One slot = one worker. Returns false when its worker is lost for good.
async function slot( first, ctx ) {
	let worker = first;
	let respawns = 0;
	while ( run.active && ! run.pausing && ! run.stop ) {
		const job = await claim();
		if ( ! job ) {
			break;
		}
		run.inflight++;
		const results = [];
		const handled = new Set();
		try {
			await processJob( worker, job, results, handled );
		} catch ( err ) {
			// Report what has no outcome yet. Variants that were already uploaded stay as they are.
			( job.sizes || [] ).forEach( ( item ) => ( item.formats || [] ).forEach( ( f ) => {
				if ( ! handled.has( item.size + '|' + f ) ) {
					results.push( failure( item.size, f, 'encoder', err && err.message ) );
				}
			} ) );
		} finally {
			await completeJob( job, results ); // Always: it drops the lease and counts the image.
			run.inflight--;
		}
		if ( run.encoderStreak >= MAX_ENCODER_STREAK ) {
			run.stop = true;
			run.broken = true;
			break;
		}
		if ( worker.dead ) {
			worker.terminate();
			if ( ++respawns > MAX_RESPAWNS ) {
				return false;
			}
			try {
				worker = await spawnWorker( ctx );
				run.workerList.push( worker );
			} catch ( err ) {
				return false;
			}
		}
	}
	return true;
}

async function runBrowser() {
	run.active = true;
	run.engine = 'browser';
	run.phase = 'loading';
	run.broken = false;
	run.encoderStreak = 0;
	run.workerList = [];
	render();
	let blobUrl = '';
	try {
		const url = vipsUrl();
		if ( ! url ) {
			throw new Error( S.noModule );
		}
		blobUrl = await workerBlobUrl();
		const ctx = { blobUrl, vipsUrl: url, tiny: await tinyJpeg() };
		const workers = await startPool( ctx );
		run.workerList = workers.slice();
		run.workers = workers.length;
		run.phase = 'browser';
		render();
		const ok = await Promise.all( workers.map( ( w ) => slot( w, ctx ) ) );
		await flushUnsent( 3 );
		run.workerList.forEach( ( w ) => w.terminate() );
		URL.revokeObjectURL( blobUrl );
		if ( run.broken || ( ! run.pausing && ! run.stop && ok.every( ( v ) => ! v ) && state && 'running' === state.status ) ) {
			return fallbackToServer( S.encoderBroken );
		}
	} catch ( err ) {
		( run.workerList || [] ).forEach( ( w ) => w.terminate() );
		if ( blobUrl ) {
			URL.revokeObjectURL( blobUrl );
		}
		return fallbackToServer( err && err.message ? err.message : S.unknownError );
	}
	return finishRun();
}

async function fallbackToServer( reason ) {
	run.browserFailed = true;
	if ( run.pausing || run.stop ) {
		return finishRun();
	}
	run.notice = sprintf( S.fallback, reason );
	run.active = false;
	// The server state must say "server" so the status endpoint and other tabs agree.
	try {
		applyState( await api( '/bulk', { json: { action: 'start', engine: 'server' } } ) );
	} catch ( err ) {
		run.notice = err.message;
		return finishRun();
	}
	return runServer();
}

/* ------------------------------------------------------------------ server engine */

async function runServer() {
	run.active = true;
	run.engine = 'server';
	run.phase = 'server';
	render();
	let failures = 0;
	while ( ! run.pausing && ! run.stop ) {
		try {
			const next = await api( '/bulk/tick' );
			failures = 0;
			applyState( next );
			if ( ! next || 'running' !== next.status ) {
				break;
			}
		} catch ( err ) {
			failures++;
			if ( failures >= 3 || ( err.status && err.status < 500 ) ) {
				run.notice = err.status && err.status < 500 ? err.message : S.connection;
				break;
			}
			await sleep( 2000 * failures );
		}
		render();
	}
	return finishRun();
}

/* ------------------------------------------------------------------ controls */

async function finishRun() {
	const wasPausing = run.pausing;
	run.active = false;
	run.pausing = false;
	run.stop = false;
	run.phase = '';
	run.inflight = 0;
	if ( state && 'done' === state.status ) {
		run.notice = '';
	}
	if ( wasPausing && state && 'running' === state.status ) {
		try {
			applyState( await api( '/bulk', { json: { action: 'pause' } } ) );
		} catch ( err ) {
			run.notice = err.message;
		}
	}
	await refreshStatus();
}

function chooseEngine() {
	if ( browserUsable() ) {
		return 'browser';
	}
	return 'server';
}

// Start and Resume both use the "start" action: on a paused or running bulk it keeps the counters and only sets the
// engine (a done or idle bulk starts fresh). There is no engine argument on "resume".
async function begin() {
	if ( run.active ) {
		return;
	}
	run.notice = '';
	run.stop = false;
	run.pausing = false;
	const engine = chooseEngine();
	if ( 'server' === engine && 'browser' === D.engine && ! run.browserFailed ) {
		run.notice = sprintf( S.browserOff, browserWhy() );
	}
	try {
		applyState( await api( '/bulk', { json: { action: 'start', engine } } ) );
	} catch ( err ) {
		run.notice = err.message;
		render();
		return;
	}
	return 'browser' === engine ? runBrowser() : runServer();
}

async function onPause() {
	if ( run.active ) {
		run.pausing = true; // In-flight jobs finish, then the server is told to pause.
		render();
		return;
	}
	try {
		applyState( await api( '/bulk', { json: { action: 'pause' } } ) );
	} catch ( err ) {
		run.notice = err.message;
	}
	render();
}

function describeEngine() {
	const why = browserWhy();
	let text = '' === why ? sprintf( S.engineBrowser, poolSize() ) : sprintf( S.engineServer, why );
	if ( run.browserFailed ) {
		text = S.engineBrowserFailed;
	}
	setText( 'nt-engine-note', text );
	setText( 'nt-env-browser', '' === why ? sprintf( S.envBrowserOk, poolSize() ) : why );
}

/* ------------------------------------------------------------------ restore all (two steps) */

const restoreUi = { armed: false, timer: 0, busy: false };

function renderRestore() {
	const btn = $( 'nt-restore' );
	if ( ! btn ) {
		return;
	}
	btn.textContent = restoreUi.armed ? S.restoreConfirm : S.restore;
	btn.classList.toggle( 'nt-danger', restoreUi.armed );
	show( 'nt-restore-cancel', restoreUi.armed );
}

function disarmRestore() {
	restoreUi.armed = false;
	clearTimeout( restoreUi.timer );
	renderRestore();
}

async function onRestore() {
	if ( restoreUi.busy ) {
		return;
	}
	if ( ! restoreUi.armed ) {
		restoreUi.armed = true;
		restoreUi.timer = setTimeout( disarmRestore, 10000 );
		renderRestore();
		return;
	}
	disarmRestore();
	restoreUi.busy = true;
	const btn = $( 'nt-restore' );
	btn.disabled = true;
	let removed = 0;
	try {
		let left = 0;
		for ( ;; ) {
			setText( 'nt-restore-status', sprintf( S.restoring, removed ) );
			const r = await apiRetry( '/restore-all', { json: { limit: 50 } } );
			removed += Number( r && ( undefined !== r.files ? r.files : r.removed ) ) || 0; // Files, as the message says.
			left = Number( r && r.remaining ) || 0;
			if ( ! r || ! left || ! r.removed ) {
				break; // Done, or only images that failed are left (the server walks past them, so stop).
			}
		}
		setText( 'nt-restore-status', left ? sprintf( S.restorePartial, left ) : sprintf( S.restoreDone, removed ) );
	} catch ( err ) {
		setText( 'nt-restore-status', sprintf( S.restoreFailed, err.message ) );
	}
	restoreUi.busy = false;
	btn.disabled = false;
	await refreshStatus();
}

async function onDeliveryTest() {
	const btn = $( 'nt-delivery-test' );
	btn.disabled = true;
	setText( 'nt-delivery-status', S.testing );
	try {
		renderDelivery( await api( '/delivery/test' ) );
		setText( 'nt-delivery-status', S.tested );
	} catch ( err ) {
		setText( 'nt-delivery-status', err.message );
	}
	btn.disabled = false;
}

/* ------------------------------------------------------------------ dismissing hints */

function onDismiss( button ) {
	const box = button.closest( '[data-nt-hint-key]' );
	if ( ! box ) {
		return;
	}
	const key = box.getAttribute( 'data-nt-hint-key' );
	box.remove();
	syncHints();
	const h1 = document.querySelector( '.nt-wrap h1' );
	if ( h1 ) {
		h1.setAttribute( 'tabindex', '-1' );
		h1.focus( { preventScroll: true } );
	}
	if ( ! D.dismiss || ! D.ajaxUrl ) {
		return;
	}
	const body = new URLSearchParams();
	body.set( 'action', D.dismiss.action );
	body.set( 'nonce', D.dismiss.nonce );
	body.set( 'key', key );
	fetch( D.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } ).catch( () => {} );
}

/* ------------------------------------------------------------------ init */

function init() {
	describeEngine();
	render();
	renderRestore();
	$( 'nt-start' ).addEventListener( 'click', begin );
	$( 'nt-resume' ).addEventListener( 'click', begin );
	$( 'nt-pause' ).addEventListener( 'click', onPause );
	const restore = $( 'nt-restore' );
	if ( restore ) {
		restore.addEventListener( 'click', onRestore );
		$( 'nt-restore-cancel' ).addEventListener( 'click', disarmRestore );
	}
	const test = $( 'nt-delivery-test' );
	if ( test ) {
		test.addEventListener( 'click', onDeliveryTest );
	}
	document.addEventListener( 'click', ( e ) => {
		const btn = e.target.closest ? e.target.closest( '[data-nt-dismiss]' ) : null;
		if ( btn ) {
			onDismiss( btn );
		}
	} );
	window.addEventListener( 'beforeunload', ( e ) => {
		if ( run.active ) {
			e.preventDefault(); // Closing the tab stops the conversion; the browser asks first.
		}
	} );
	refreshStatus();
	setInterval( () => {
		// Keeps the status card current during a run, also one driven in the background by an add-on's cron.
		if ( run.active || ( D.background && state && 'running' === state.status ) ) {
			refreshStatus();
		}
	}, 15000 );
}

if ( D ) {
	init();
}
