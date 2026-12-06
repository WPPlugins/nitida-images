<?php
/**
 * Sidecar files: paths, validation, safe writing and deleting, and the per-attachment record.
 *
 * A sidecar sits next to the file it was made from: photo.jpg -> photo.jpg.webp and photo.jpg.avif, for the main
 * file and every intermediate size. Originals are never written to. Every path is built on the server from the
 * attachment metadata; nothing a client sends is used as a path.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sidecar paths, checks and the "_nitida_images" attachment meta.
 */
final class Nitida_Images_Variants {

	const META         = '_nitida_images';
	const FORMATS      = array( 'webp', 'avif' );
	const SOURCE_MIMES = array( 'image/jpeg', 'image/png' );

	/** Entry statuses that count as finished: a sidecar was written, or there is a reason not to have one. */
	const FINISHED = array( 'done', 'skipped' );

	/** Skip reasons that only bind the server engine; the browser engine (wasm-vips) can still make these. */
	const SERVER_LIMITS = array( 'unsupported', 'memory', 'cmyk' );

	/* ------------------------------------------------------------------ paths */

	/** Real path of the uploads folder with a trailing slash, or '' when it cannot be resolved. */
	public static function base_dir() {
		$u = wp_upload_dir( null, false );
		if ( empty( $u['basedir'] ) ) {
			return '';
		}
		$real = realpath( $u['basedir'] );
		return $real ? trailingslashit( wp_normalize_path( $real ) ) : '';
	}

	/**
	 * @param string $source Absolute path of a JPEG/PNG.
	 * @param string $format webp or avif.
	 * @return string '' for an unknown format.
	 */
	public static function sidecar_path( $source, $format ) {
		return in_array( $format, self::FORMATS, true ) ? (string) $source . '.' . $format : '';
	}

	/** Does the name look like one of our sidecars (photo.jpg.webp, photo.png.avif)? */
	public static function is_sidecar_name( $path ) {
		return (bool) preg_match( '/\.(jpe?g|png)\.(webp|avif)$/i', wp_basename( (string) $path ) );
	}

	/**
	 * May we write or delete at this path? It must be absolute, have no "." or ".." segment and no NUL byte, its
	 * folder must resolve (symlinks followed) to a place inside uploads, and the file itself must not be a symlink.
	 *
	 * @param string $path Absolute path.
	 */
	public static function is_safe_path( $path ) {
		$path = (string) $path;
		if ( '' === $path || false !== strpos( $path, "\0" ) ) {
			return false;
		}
		$path = wp_normalize_path( $path );
		if ( ! path_is_absolute( $path ) ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		$base = self::base_dir();
		$dir  = realpath( dirname( $path ) );
		if ( '' === $base || false === $dir ) {
			return false;
		}
		if ( 0 !== strpos( trailingslashit( wp_normalize_path( $dir ) ), $base ) ) {
			return false;
		}
		return ! is_link( $path );
	}

	/* ---------------------------------------------------------------- sources */

	/**
	 * The files of an attachment that get sidecars: the main file ("full", which may be a "-scaled" copy) and every
	 * intermediate size. Sizes that share a file are listed once, under the first name. Missing files are left out.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,array{size:string,path:string,url:string,width:int,height:int,mime:string,bytes:int}>
	 */
	public static function sources( $id ) {
		$id   = (int) $id;
		$mime = (string) get_post_mime_type( $id );
		if ( ! in_array( $mime, self::SOURCE_MIMES, true ) ) {
			return array();
		}
		$file = get_attached_file( $id );
		$meta = wp_get_attachment_metadata( $id );
		$url  = wp_get_attachment_url( $id );
		if ( ! $file || ! $url || ! is_array( $meta ) ) {
			return array();
		}
		$file = wp_normalize_path( $file );
		$out  = array();
		$seen = array();
		$add  = static function ( $size, $path, $item_url, $w, $h, $m ) use ( &$out, &$seen ) {
			if ( isset( $seen[ $path ] ) || ! in_array( $m, self::SOURCE_MIMES, true ) || ! preg_match( '/\.(jpe?g|png)$/i', $path ) || ! is_file( $path ) ) {
				return;
			}
			$seen[ $path ] = true;
			$out[ $size ]  = array(
				'size'   => (string) $size,
				'path'   => $path,
				'url'    => $item_url,
				'width'  => (int) $w,
				'height' => (int) $h,
				'mime'   => $m,
				'bytes'  => (int) filesize( $path ),
			);
		};

		$w = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
		$h = isset( $meta['height'] ) ? (int) $meta['height'] : 0;
		if ( ( ! $w || ! $h ) && is_file( $file ) ) {
			$dims = wp_getimagesize( $file );
			$w    = $dims ? (int) $dims[0] : 0;
			$h    = $dims ? (int) $dims[1] : 0;
		}
		$add( 'full', $file, $url, $w, $h, $mime );

		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			$dir      = dirname( $file );
			$basename = wp_basename( $url );
			foreach ( $meta['sizes'] as $name => $s ) {
				if ( ! is_array( $s ) || empty( $s['file'] ) || ! is_string( $s['file'] ) || wp_basename( $s['file'] ) !== $s['file'] ) {
					continue; // A size file is a bare name next to the main file; anything else is ignored.
				}
				$add(
					(string) $name,
					$dir . '/' . $s['file'],
					str_replace( $basename, $s['file'], $url ),
					isset( $s['width'] ) ? $s['width'] : 0,
					isset( $s['height'] ) ? $s['height'] : 0,
					isset( $s['mime-type'] ) ? (string) $s['mime-type'] : $mime
				);
			}
		}
		return $out;
	}

	/** APNG: an acTL chunk before the first IDAT. Such files are skipped (the copies would not be animated). */
	public static function is_animated_png( $path ) {
		$head = @file_get_contents( $path, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- local read of the header.
		if ( ! is_string( $head ) || "\x89PNG" !== substr( $head, 0, 4 ) ) {
			return false;
		}
		$actl = strpos( $head, 'acTL' );
		$idat = strpos( $head, 'IDAT' );
		return false !== $actl && ( false === $idat || $actl < $idat );
	}

	/* ------------------------------------------------------------- validation */

	/**
	 * Checks bytes that claim to be a WebP or AVIF of a known size.
	 *
	 * - Magic bytes: "RIFF" + size + "WEBP" (RIFF size must match the length), or an "ftyp" box with avif/avis.
	 * - Markup (polyglot files): the magic check already rules out a file that starts with "<". Anywhere in the
	 *   file, "<?php", "<script", "<html", "<!doctype", "<iframe" or "<svg" rejects it. Short markers ("<", "<?=",
	 *   "<%") are not checked: compressed image data contains them by chance in many files. The sidecar name is
	 *   always ours (.webp/.avif), so nothing can run it as PHP; this check is defence in depth.
	 * - Dimensions, read from the bitstream (VP8/VP8L/VP8X or the AVIF "ispe" box) and, where PHP can, from
	 *   getimagesizefromstring(), must equal the expected width and height.
	 *
	 * @param string $bytes    File content.
	 * @param string $format   webp or avif.
	 * @param int    $width    Expected width.
	 * @param int    $height   Expected height.
	 * @param int    $max      Upper size limit in bytes (0 = none).
	 * @return true|WP_Error
	 */
	public static function validate_bytes( $bytes, $format, $width, $height, $max = 0 ) {
		$bytes = (string) $bytes;
		$len   = strlen( $bytes );
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			return new WP_Error( 'nt_format', __( 'Unknown format.', 'nitida-images' ) );
		}
		if ( $len < 32 ) {
			return new WP_Error( 'nt_too_small', __( 'The file is empty or too small.', 'nitida-images' ) );
		}
		if ( $max > 0 && $len > $max ) {
			return new WP_Error( 'nt_too_large', __( 'The file is larger than the upload limit.', 'nitida-images' ) );
		}
		if ( ! self::magic_ok( $bytes, $format ) ) {
			return new WP_Error( 'nt_magic', __( 'The file is not a valid image of this format.', 'nitida-images' ) );
		}
		if ( self::has_markup( $bytes ) ) {
			return new WP_Error( 'nt_markup', __( 'The file contains markup and was rejected.', 'nitida-images' ) );
		}
		$dims = self::dimensions( $bytes, $format );
		if ( ! $dims ) {
			return new WP_Error( 'nt_dimensions', __( 'The image size could not be read.', 'nitida-images' ) );
		}
		// PHP reads WebP headers since 7.1 and AVIF since 8.1; where it can, it must agree with our own parser.
		$php_knows = 'webp' === $format || PHP_VERSION_ID >= 80100;
		$php       = function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $bytes ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $php_knows && ( ! is_array( $php ) || empty( $php[0] ) ) ) {
			return new WP_Error( 'nt_magic', __( 'The file is not a valid image of this format.', 'nitida-images' ) );
		}
		if ( is_array( $php ) && ! empty( $php[0] ) && ( (int) $php[0] !== $dims[0] || (int) $php[1] !== $dims[1] ) ) {
			return new WP_Error( 'nt_dimensions', __( 'The image size does not match.', 'nitida-images' ) );
		}
		if ( $dims[0] !== (int) $width || $dims[1] !== (int) $height ) {
			return new WP_Error( 'nt_dimensions', __( 'The image size does not match the original.', 'nitida-images' ) );
		}
		return true;
	}

	private static function magic_ok( $bytes, $format ) {
		if ( 'webp' === $format ) {
			if ( 'RIFF' !== substr( $bytes, 0, 4 ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
				return false;
			}
			$riff = unpack( 'V', substr( $bytes, 4, 4 ) );
			return (int) $riff[1] + 8 === strlen( $bytes );
		}
		// AVIF: ftyp box first; major brand or a compatible brand is avif/avis.
		if ( 'ftyp' !== substr( $bytes, 4, 4 ) ) {
			return false;
		}
		$box = unpack( 'N', substr( $bytes, 0, 4 ) );
		$box = (int) $box[1];
		if ( $box < 16 || $box > 4096 || $box > strlen( $bytes ) ) {
			return false;
		}
		for ( $i = 8; $i + 4 <= $box; $i += 4 ) {
			if ( 12 === $i ) {
				continue; // Minor version.
			}
			$brand = substr( $bytes, $i, 4 );
			if ( 'avif' === $brand || 'avis' === $brand ) {
				return true;
			}
		}
		return false;
	}

	private static function has_markup( $bytes ) {
		return (bool) preg_match( '/<\?php|<script[\s>]|<html[\s>]|<!doctype\s|<iframe[\s>]|<svg[\s>]/i', $bytes );
	}

	/**
	 * Width and height from the bitstream.
	 *
	 * @return array{0:int,1:int}|null
	 */
	public static function dimensions( $bytes, $format ) {
		if ( 'webp' === $format ) {
			$chunk = substr( $bytes, 12, 4 );
			if ( 'VP8 ' === $chunk && strlen( $bytes ) >= 30 && "\x9d\x01\x2a" === substr( $bytes, 23, 3 ) ) {
				$d = unpack( 'v2', substr( $bytes, 26, 4 ) );
				return array( $d[1] & 0x3fff, $d[2] & 0x3fff );
			}
			if ( 'VP8L' === $chunk && strlen( $bytes ) >= 25 && "\x2f" === $bytes[20] ) {
				$b = array_values( unpack( 'C4', substr( $bytes, 21, 4 ) ) );
				return array( 1 + ( $b[0] | ( ( $b[1] & 0x3f ) << 8 ) ), 1 + ( ( $b[1] >> 6 ) | ( $b[2] << 2 ) | ( ( $b[3] & 0x0f ) << 10 ) ) );
			}
			if ( 'VP8X' === $chunk && strlen( $bytes ) >= 30 ) {
				$w = unpack( 'V', substr( $bytes, 24, 3 ) . "\0" );
				$h = unpack( 'V', substr( $bytes, 27, 3 ) . "\0" );
				return array( $w[1] + 1, $h[1] + 1 );
			}
			return null;
		}
		// AVIF: the largest "ispe" (image spatial extents) in the header; a grid or alpha item has its own.
		$head = substr( $bytes, 0, 262144 );
		$best = null;
		$pos  = 0;
		while ( false !== ( $pos = strpos( $head, 'ispe', $pos ) ) ) {
			if ( $pos + 16 > strlen( $head ) ) {
				break;
			}
			$d = unpack( 'N2', substr( $head, $pos + 8, 8 ) );
			if ( $d[1] > 0 && $d[2] > 0 && ( ! $best || $d[1] * $d[2] > $best[0] * $best[1] ) ) {
				$best = array( (int) $d[1], (int) $d[2] );
			}
			$pos += 4;
		}
		return $best;
	}

	/* ---------------------------------------------------------- write, delete */

	/**
	 * Writes bytes to a sidecar path: temporary file in the same folder, then an atomic rename.
	 *
	 * @return true|WP_Error
	 */
	public static function write_atomic( $dest, $bytes ) {
		if ( ! self::is_sidecar_name( $dest ) || ! self::is_safe_path( $dest ) ) {
			return new WP_Error( 'nt_path', __( 'The target path is not allowed.', 'nitida-images' ) );
		}
		$tmp = dirname( $dest ) . '/.' . wp_basename( $dest ) . '.' . wp_generate_password( 8, false, false ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- direct write into uploads, then rename.
		$n = @file_put_contents( $tmp, (string) $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( strlen( (string) $bytes ) !== $n ) {
			self::unlink( $tmp );
			return new WP_Error( 'nt_write', __( 'The file could not be written. Check the free disk space and folder permissions.', 'nitida-images' ) );
		}
		return self::commit( $tmp, $dest );
	}

	/**
	 * Moves a finished temporary file (written by us in the same folder) onto the sidecar path.
	 *
	 * @return true|WP_Error
	 */
	public static function commit( $tmp, $dest ) {
		if ( ! self::is_sidecar_name( $dest ) || ! self::is_safe_path( $dest ) || ! self::is_safe_path( $tmp ) || dirname( wp_normalize_path( $tmp ) ) !== dirname( wp_normalize_path( $dest ) ) ) {
			self::unlink( $tmp );
			return new WP_Error( 'nt_path', __( 'The target path is not allowed.', 'nitida-images' ) );
		}
		$stat = @stat( dirname( $dest ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $stat ) {
			@chmod( $tmp, $stat['mode'] & 0000666 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- same rule as core uploads.
		}
		if ( ! @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
			self::unlink( $tmp );
			return new WP_Error( 'nt_write', __( 'The file could not be saved.', 'nitida-images' ) );
		}
		return true;
	}

	/**
	 * Deletes a sidecar. Refuses anything that is not one of our sidecar names inside uploads.
	 *
	 * @return bool True when the file is gone afterwards.
	 */
	public static function delete( $path ) {
		if ( ! self::is_sidecar_name( $path ) || ! self::is_safe_path( $path ) ) {
			return false;
		}
		if ( file_exists( $path ) ) {
			wp_delete_file( $path );
		}
		return ! file_exists( $path );
	}

	/**
	 * Is this file itself a file of some attachment? An upload named like a sidecar (photo.jpg.webp) is somebody's
	 * own image: it is never adopted, served as a copy or deleted as one. Core may have saved it as
	 * photo.jpg-scaled.webp or photo.jpg-rotated.webp, with the upload name kept as the original image.
	 *
	 * @param string $path Absolute path inside uploads.
	 */
	public static function is_attachment_file( $path ) {
		$base = self::base_dir();
		$path = wp_normalize_path( (string) $path );
		if ( '' === $base || 0 !== strpos( $path, $base ) ) {
			return false;
		}
		return isset( self::sidecar_named_attachments()[ substr( $path, strlen( $base ) ) ] );
	}

	/**
	 * Attachments whose file has a sidecar name, as relative path (the upload name, without -scaled or -rotated)
	 * => attachment ID. One query per request; on a normal site the list is empty.
	 *
	 * @param bool $fresh Query again.
	 * @return array<string,int>
	 */
	public static function sidecar_named_attachments( $fresh = false ) {
		static $cache = null;
		if ( null !== $cache && ! $fresh ) {
			return $cache;
		}
		global $wpdb;
		$cache = array();
		if ( ! isset( $wpdb->postmeta ) ) {
			return $cache;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one small read, cached for the request.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value REGEXP %s LIMIT 1000", '_wp_attached_file', '\\.(jpe?g|png)(-scaled|-rotated)?\\.(webp|avif)$' ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$rel = wp_normalize_path( (string) $row['meta_value'] );
			$cache[ $rel ] = (int) $row['post_id'];
			$cache[ (string) preg_replace( '/-(?:scaled|rotated)(\.(?:webp|avif))$/i', '$1', $rel ) ] = (int) $row['post_id'];
		}
		return $cache;
	}

	/**
	 * Bare file name of the source of a size, from the attachment metadata (no disk access). '' when unknown.
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $size full or an intermediate size name.
	 */
	public static function size_file( $id, $size ) {
		if ( 'full' === $size ) {
			$file = get_attached_file( (int) $id );
			$name = $file ? wp_basename( (string) $file ) : '';
		} else {
			$meta = wp_get_attachment_metadata( (int) $id );
			$name = isset( $meta['sizes'][ $size ]['file'] ) && is_string( $meta['sizes'][ $size ]['file'] ) ? $meta['sizes'][ $size ]['file'] : '';
		}
		return self::is_source_name( $name ) ? $name : '';
	}

	/** Is this a bare JPEG or PNG file name (no folder)? */
	public static function is_source_name( $name ) {
		$name = (string) $name;
		return '' !== $name && wp_basename( $name ) === $name && false === strpos( $name, "\0" ) && (bool) preg_match( '/\.(jpe?g|png)$/i', $name );
	}

	private static function unlink( $path ) {
		if ( $path && file_exists( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- our own temporary file.
		}
	}

	/* ------------------------------------------------------------------ meta */

	/**
	 * The attachment record: sizes => size => format => entry.
	 * Entry: status (done, skipped, error), bytes (sidecar), src (source bytes), reason (skipped/error code),
	 * error (message), engine (browser, server), q (quality), time, file (bare name of the source the copy was made
	 * from: an edit in the image editor renames the source, and the old copy must still be found).
	 *
	 * @return array{sizes:array<string,array<string,array<string,mixed>>>,updated:int}
	 */
	public static function get_meta( $id ) {
		$m = get_post_meta( (int) $id, self::META, true );
		if ( ! is_array( $m ) || ! isset( $m['sizes'] ) || ! is_array( $m['sizes'] ) ) {
			return array( 'sizes' => array(), 'updated' => 0 );
		}
		return array( 'sizes' => $m['sizes'], 'updated' => isset( $m['updated'] ) ? (int) $m['updated'] : 0 );
	}

	/**
	 * Records the result for one size and format.
	 *
	 * @param array<string,mixed> $entry status plus optional bytes, src, reason, error, engine, q.
	 */
	public static function set_result( $id, $size, $format, array $entry ) {
		$m = self::get_meta( $id );
		$entry['time'] = time();
		if ( ! isset( $entry['file'] ) ) {
			$file = self::size_file( $id, (string) $size );
			if ( '' !== $file ) {
				$entry['file'] = $file;
			}
		}
		$m['sizes'][ (string) $size ][ (string) $format ] = $entry;
		$m['updated'] = time();
		update_post_meta( (int) $id, self::META, $m );
		self::flush_stats();
	}

	/** Totals on the admin screen are cached; every record change makes them stale. */
	private static function flush_stats() {
		if ( class_exists( 'Nitida_Images_Stats' ) ) {
			Nitida_Images_Stats::flush();
		}
	}

	public static function clear_meta( $id ) {
		delete_post_meta( (int) $id, self::META );
		self::flush_stats();
	}

	/** Is there a written sidecar for this size and format (according to the record)? */
	public static function has( $id, $size, $format, $meta = null ) {
		$m = null === $meta ? self::get_meta( $id ) : $meta;
		return isset( $m['sizes'][ $size ][ $format ]['status'] ) && 'done' === $m['sizes'][ $size ][ $format ]['status'];
	}

	/**
	 * Did we write the sidecar for this size and format? Only then may it be overwritten or deleted. Another plugin
	 * (EWWW, ShortPixel, Imagify ...) may use the same photo.jpg.webp naming; those files are not ours.
	 */
	public static function owns( $id, $size, $format, $meta = null ) {
		$m = null === $meta ? self::get_meta( $id ) : $meta;
		return self::has( $id, $size, $format, $m ) && empty( $m['sizes'][ $size ][ $format ]['adopted'] );
	}

	/**
	 * Takes over a sidecar another plugin already wrote at our path (photo.jpg.webp), so it is served and not made
	 * again. It is checked like an upload (format, markup, dimensions, smaller than the source) but never written,
	 * moved or deleted: restore only forgets it, because it was there before Nitida Images.
	 *
	 * @param string $label Who made it (for example "ewww"), kept in the record.
	 * @return array{status:string,reason?:string}|WP_Error status done, or skipped with a reason.
	 */
	public static function adopt( $id, $size, $format, $label ) {
		$sources = self::sources( $id );
		if ( ! in_array( $format, self::FORMATS, true ) || ! is_string( $size ) || ! isset( $sources[ $size ] ) ) {
			return new WP_Error( 'nt_size', __( 'This image size does not exist.', 'nitida-images' ) );
		}
		$src  = $sources[ $size ];
		$path = self::sidecar_path( $src['path'], $format );
		if ( self::has( $id, $size, $format ) ) {
			return array( 'status' => 'skipped', 'reason' => 'known' );
		}
		if ( ! is_file( $path ) || ! self::is_safe_path( $path ) ) {
			return array( 'status' => 'skipped', 'reason' => 'missing' );
		}
		if ( self::is_attachment_file( $path ) ) {
			return array( 'status' => 'skipped', 'reason' => 'attachment' ); // Somebody's upload, not a copy.
		}
		$bytes = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file inside uploads.
		$ok    = self::validate_bytes( $bytes, $format, $src['width'], $src['height'], 0 );
		if ( is_wp_error( $ok ) ) {
			return array( 'status' => 'skipped', 'reason' => $ok->get_error_code() );
		}
		if ( strlen( $bytes ) >= $src['bytes'] ) {
			return array( 'status' => 'skipped', 'reason' => 'larger' );
		}
		self::set_result( $id, $size, $format, array( 'status' => 'done', 'bytes' => strlen( $bytes ), 'src' => $src['bytes'], 'engine' => 'adopted', 'adopted' => substr( sanitize_key( $label ), 0, 40 ) ) );
		do_action( 'nitida_images_variant_saved', (int) $id, $size, $format, $path );
		return array( 'status' => 'done' );
	}

	/** May a sidecar be written at $dest: nothing there yet, or a file we wrote ourselves. */
	public static function may_write( $id, $size, $format, $dest ) {
		if ( ! file_exists( $dest ) && ! is_link( $dest ) ) {
			return true;
		}
		return ! is_link( $dest ) && self::owns( $id, $size, $format );
	}

	/**
	 * Work left for an attachment: size => formats without a finished entry. Errors count as unfinished. For the
	 * browser engine, a copy the server could not make (SERVER_LIMITS) is work left too.
	 *
	 * @param int      $id      Attachment ID.
	 * @param string[] $formats Formats wanted (default: settings).
	 * @param string   $engine  server (default) or browser.
	 * @return array<string,string[]>
	 */
	public static function pending( $id, $formats = null, $engine = 'server' ) {
		/**
		 * Whether an attachment should get WebP/AVIF copies at all (exclusion rules). Restore is not affected.
		 *
		 * @param bool $convert True to convert.
		 * @param int  $id      Attachment ID.
		 */
		if ( ! apply_filters( 'nitida_images_should_convert', true, (int) $id ) ) {
			return array();
		}
		$formats = null === $formats ? Nitida_Images_Settings::formats() : $formats;
		$m       = self::get_meta( $id );
		$out     = array();
		foreach ( self::sources( $id ) as $size => $src ) {
			foreach ( $formats as $f ) {
				$e  = isset( $m['sizes'][ $size ][ $f ] ) ? $m['sizes'][ $size ][ $f ] : array();
				$st = isset( $e['status'] ) ? $e['status'] : '';
				$server_only = 'skipped' === $st && 'browser' === $engine && isset( $e['reason'] ) && in_array( $e['reason'], self::SERVER_LIMITS, true );
				if ( ! in_array( $st, self::FINISHED, true ) || $server_only ) {
					$out[ $size ][] = $f;
				}
			}
		}
		return $out;
	}

	/**
	 * Overall state of an attachment: none (not started), done, partial (some left), error (an entry failed),
	 * skipped (nothing to make: unsupported or every copy was larger).
	 */
	public static function status( $id ) {
		$m = self::get_meta( $id );
		if ( ! $m['sizes'] ) {
			return 'none';
		}
		$any_done  = false;
		$any_error = false;
		foreach ( $m['sizes'] as $formats ) {
			foreach ( $formats as $e ) {
				$st         = isset( $e['status'] ) ? $e['status'] : '';
				$any_done   = $any_done || 'done' === $st;
				$any_error  = $any_error || 'error' === $st;
			}
		}
		if ( $any_error ) {
			return 'error';
		}
		if ( self::pending( $id ) ) {
			return 'partial';
		}
		return $any_done ? 'done' : 'skipped';
	}

	/* ---------------------------------------------------------- accept bytes */

	/**
	 * Takes a converted file for one size and format (browser engine upload), checks it and saves it as sidecar.
	 * The path comes from the attachment metadata, never from the request.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $size   Size name or "full".
	 * @param string $format webp or avif.
	 * @param string $bytes  File content.
	 * @param string $engine  browser, server or migrated.
	 * @param int    $quality Quality the copy was encoded with (1-100), as the encoder reports it (an add-on such as
	 *                        smart quality may pick its own); 0 = the preset. Not recorded for migrated copies.
	 * @return array{status:string,bytes?:int,reason?:string}|WP_Error status done or skipped.
	 */
	public static function accept( $id, $size, $format, $bytes, $engine = 'browser', $quality = 0 ) {
		$sources = self::sources( $id );
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			return new WP_Error( 'nt_format', __( 'Unknown format.', 'nitida-images' ), array( 'status' => 400 ) );
		}
		if ( ! is_string( $size ) || ! isset( $sources[ $size ] ) ) {
			return new WP_Error( 'nt_size', __( 'This image size does not exist.', 'nitida-images' ), array( 'status' => 404 ) );
		}
		$src = $sources[ $size ];
		$max = (int) apply_filters( 'nitida_images_max_variant_bytes', (int) wp_max_upload_size() );
		$ok  = self::validate_bytes( $bytes, $format, $src['width'], $src['height'], $max );
		if ( is_wp_error( $ok ) ) {
			self::set_result( $id, $size, $format, array( 'status' => 'error', 'reason' => $ok->get_error_code(), 'error' => $ok->get_error_message(), 'engine' => $engine, 'src' => $src['bytes'] ) );
			$ok->add_data( array( 'status' => 422 ) );
			return $ok;
		}
		$dest = self::sidecar_path( $src['path'], $format );
		$len  = strlen( (string) $bytes );
		if ( ! self::may_write( $id, $size, $format, $dest ) ) {
			self::set_result( $id, $size, $format, array( 'status' => 'skipped', 'reason' => 'exists', 'src' => $src['bytes'], 'engine' => $engine ) );
			return array( 'status' => 'skipped', 'reason' => 'exists' );
		}
		if ( $len >= $src['bytes'] ) {
			if ( self::owns( $id, $size, $format ) ) {
				self::delete( $dest ); // Our older, now obsolete copy would otherwise still be served.
			}
			self::set_result( $id, $size, $format, array( 'status' => 'skipped', 'reason' => 'larger', 'bytes' => $len, 'src' => $src['bytes'], 'engine' => $engine ) );
			return array( 'status' => 'skipped', 'reason' => 'larger' );
		}
		$w = self::write_atomic( $dest, $bytes );
		if ( is_wp_error( $w ) ) {
			self::set_result( $id, $size, $format, array( 'status' => 'error', 'reason' => $w->get_error_code(), 'error' => $w->get_error_message(), 'engine' => $engine, 'src' => $src['bytes'] ) );
			$w->add_data( array( 'status' => 500 ) );
			return $w;
		}
		$result = array( 'status' => 'done', 'bytes' => $len, 'src' => $src['bytes'], 'engine' => $engine );
		if ( 'migrated' !== $engine ) {
			$quality     = (int) $quality;
			$result['q'] = $quality >= 1 && $quality <= 100 ? $quality : Nitida_Images_Settings::quality_for( $format );
		}
		self::set_result( $id, $size, $format, $result );
		do_action( 'nitida_images_variant_saved', (int) $id, $size, $format, $dest );
		return array( 'status' => 'done', 'bytes' => $len );
	}

	/**
	 * Records that a size and format will not get a sidecar (client-side: encoder failed, output larger, ...).
	 *
	 * @param string $status skipped or error.
	 */
	public static function mark( $id, $size, $format, $status, $reason, $message = '', $engine = 'browser' ) {
		$sources = self::sources( $id );
		if ( ! isset( $sources[ $size ] ) || ! in_array( $format, self::FORMATS, true ) || ! in_array( $status, array( 'skipped', 'error' ), true ) ) {
			return false;
		}
		self::set_result(
			$id,
			$size,
			$format,
			array(
				'status' => $status,
				'reason' => substr( sanitize_key( $reason ), 0, 40 ),
				'error'  => substr( sanitize_text_field( (string) $message ), 0, 200 ),
				'engine' => $engine,
				'src'    => $sources[ $size ]['bytes'],
			)
		);
		return true;
	}
}
