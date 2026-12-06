// Nitida Images: browser engine worker.
//
// Not loaded from a URL. bulk.js fetches this file as text and starts it from a Blob URL, because a worker from a
// static URL is blocked under COEP in Chrome and Safari (Faz 0). The core vips module is imported by the absolute
// URL the page resolved, so every worker has its own vips instance (the module starts its own nested worker).
let vips = null;
let counter = 0;

function toArrayBuffer( out ) {
	if ( out instanceof ArrayBuffer ) {
		return out;
	}
	if ( out && out.buffer instanceof ArrayBuffer ) {
		return out.buffer.slice( out.byteOffset, out.byteOffset + out.byteLength );
	}
	throw new Error( 'Unexpected encoder output.' );
}

self.onmessage = async ( event ) => {
	const msg = event.data;
	try {
		if ( 'load' === msg.type ) {
			vips = await import( msg.url );
			self.postMessage( { id: msg.id, ok: true, isolated: self.crossOriginIsolated === true } );
			return;
		}
		if ( 'convert' === msg.type ) {
			if ( ! vips ) {
				throw new Error( 'The vips module is not loaded.' );
			}
			counter++;
			const out = toArrayBuffer(
				await vips.vipsConvertImageFormat( 'nt' + counter, msg.buffer, msg.inType, msg.outType, {
					quality: msg.quality,
					stripMeta: msg.stripMeta !== false,
				} )
			);
			self.postMessage( { id: msg.id, ok: true, buffer: out }, [ out ] );
			return;
		}
		throw new Error( 'Unknown message.' );
	} catch ( err ) {
		self.postMessage( { id: msg.id, ok: false, error: String( err && err.message ? err.message : err ) } );
	}
};
