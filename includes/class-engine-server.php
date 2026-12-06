<?php
/**
 * Server engine: converts JPEG/PNG files to WebP/AVIF with the WordPress image editor (Imagick or GD).
 *
 * The source file is only ever read. Output goes to a temporary file next to it, is checked, and is then moved onto
 * the sidecar path through Nitida_Images_Variants.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converts files with wp_get_image_editor().
 */
final class Nitida_Images_Engine_Server {

	/**
	 * Converts every size and format of an attachment that still has work to do.
	 *
	 * @param int           $id       Attachment ID.
	 * @param string[]|null $formats  Formats wanted (default: settings).
	 * @param float         $deadline microtime() after which no new conversion starts (0 = no limit). At least one
	 *                                conversion is always made, so a run makes progress. Work that is left stays
	 *                                pending and the result gets a "left" count.
	 * @return array{done:int,skipped:int,errors:int,left?:int}
	 */
	public static function convert_attachment( $id, $formats = null, $deadline = 0 ) {
		$id  = (int) $id;
		$out = array(
			'done'    => 0,
			'skipped' => 0,
			'errors'  => 0,
		);
		if ( null === $formats ) {
			$formats = Nitida_Images_Settings::formats();
		} else {
			$formats = array_values( array_intersect( (array) $formats, Nitida_Images_Variants::FORMATS ) );
		}
		$pending = $formats ? Nitida_Images_Variants::pending( $id, $formats ) : array();
		if ( ! $pending ) {
			return $out;
		}
		$sources = Nitida_Images_Variants::sources( $id );
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' ); // Same as the core editors do; the memory check below then sees the real limit.
		}
		$todo = array();
		foreach ( $pending as $size => $size_formats ) {
			if ( isset( $sources[ $size ] ) ) {
				foreach ( $size_formats as $format ) {
					$todo[] = array( $size, $format );
				}
			}
		}
		$made = 0;
		foreach ( $todo as $i => $item ) {
			$size   = $item[0];
			$format = $item[1];
			$src    = $sources[ $size ];
			if ( $made > 0 && $deadline > 0 && microtime( true ) >= $deadline ) {
				// Out of time: the rest stays pending and is picked up by the next run.
				$out['left'] = count( $todo ) - $i;
				break;
			}
			if ( ! Nitida_Images_Environment::server_supports( $format ) ) {
				Nitida_Images_Variants::mark( $id, $size, $format, 'skipped', 'unsupported', '', 'server' );
				$out['skipped']++;
				continue;
			}
			if ( 'image/png' === $src['mime'] && Nitida_Images_Variants::is_animated_png( $src['path'] ) ) {
				Nitida_Images_Variants::mark( $id, $size, $format, 'skipped', 'animated', '', 'server' );
				$out['skipped']++;
				continue;
			}
			if ( self::memory_short( $src, $format ) ) {
				Nitida_Images_Variants::mark( $id, $size, $format, 'skipped', 'memory', __( 'Not enough PHP memory for this image size.', 'nitida-images' ), 'server' );
				$out['skipped']++;
				continue;
			}
			++$made;
			/**
			 * Quality (1-100) for one server conversion.
			 *
			 * @param int    $quality From the settings preset.
			 * @param string $format  webp or avif.
			 * @param array  $src     Source entry from Variants::sources().
			 * @param int    $id      Attachment ID.
			 */
			$q   = max( 1, min( 100, (int) apply_filters( 'nitida_images_server_quality', Nitida_Images_Settings::quality_for( $format ), $format, $src, (int) $id ) ) );
			$res = self::convert_file( $src, $format, $q, $id );
			if ( is_wp_error( $res ) ) {
				$out['errors']++;
			} elseif ( isset( $res['status'] ) && 'done' === $res['status'] ) {
				$out['done']++;
			} else {
				$out['skipped']++;
			}
		}
		return $out;
	}

	/**
	 * Converts one file and saves the result as its sidecar. Every outcome is recorded in the attachment record.
	 *
	 * @param array<string,mixed> $src     One entry of Nitida_Images_Variants::sources().
	 * @param string              $format  webp or avif.
	 * @param int                 $quality 1-100.
	 * @param int                 $id      Attachment ID (the record is only written when it is known).
	 * @return array{status:string,bytes?:int,reason?:string}|WP_Error status done or skipped.
	 */
	public static function convert_file( array $src, $format, $quality, $id = 0 ) {
		$id   = (int) $id;
		$size = isset( $src['size'] ) ? (string) $src['size'] : 'full';
		$path = isset( $src['path'] ) ? (string) $src['path'] : '';
		$dest = Nitida_Images_Variants::sidecar_path( $path, $format );
		if ( '' === $dest ) {
			return new WP_Error( 'nt_format', __( 'Unknown format.', 'nitida-images' ), array( 'status' => 400 ) );
		}
		if ( ! is_file( $path ) || ! Nitida_Images_Variants::is_safe_path( $dest ) ) {
			return self::fail( $id, $src, $format, 'nt_path', __( 'The source file is missing or not allowed.', 'nitida-images' ) );
		}
		// A very large image can exhaust memory in any editor (Imagick keeps its own pixel cache, which is not
		// part of the PHP limit). Decided from the size in the record, before the file is loaded.
		$max_px = (int) apply_filters( 'nitida_images_max_pixels', 50000000 );
		if ( $max_px > 0 && (int) $src['width'] * (int) $src['height'] > $max_px ) {
			if ( $id > 0 ) {
				Nitida_Images_Variants::mark( $id, $size, $format, 'skipped', 'memory', __( 'The image has too many pixels to convert safely.', 'nitida-images' ), 'server' );
			}
			return array(
				'status' => 'skipped',
				'reason' => 'memory',
			);
		}
		// A file that is not ours (another plugin, a hand-made copy) is never overwritten or deleted.
		if ( ! Nitida_Images_Variants::may_write( $id, $size, $format, $dest ) ) {
			return self::exists( $id, $src, $format );
		}
		// GD reads a CMYK JPEG as if it were RGB: the colors come out wrong. Skip it rather than ship a bad copy.
		if ( isset( $src['mime'] ) && 'image/jpeg' === $src['mime'] && self::uses_gd( $format ) && self::channels( $path ) === 4 ) {
			if ( $id > 0 ) {
				Nitida_Images_Variants::mark( $id, $size, $format, 'skipped', 'cmyk', __( 'CMYK JPEG files cannot be converted with GD.', 'nitida-images' ), 'server' );
			}
			return array(
				'status' => 'skipped',
				'reason' => 'cmyk',
			);
		}

		// The temporary name ends in the format extension so the editor does not change it; the hidden name keeps it out of listings.
		$tmp = dirname( wp_normalize_path( $path ) ) . '/.' . wp_basename( $path ) . '.' . wp_generate_password( 8, false, false ) . '.tmp.' . $format;
		if ( ! Nitida_Images_Variants::is_safe_path( $tmp ) ) {
			return self::fail( $id, $src, $format, 'nt_path', __( 'The target path is not allowed.', 'nitida-images' ) );
		}

		// Imagick strips metadata according to this filter. GD never keeps any, so there is nothing to do for it.
		$strip_cb = Nitida_Images_Settings::get( 'strip_meta' ) ? '__return_true' : '__return_false';
		add_filter( 'image_strip_meta', $strip_cb, 99 );
		// WordPress resets the quality to its default when save() converts to another format (get_output_format()
		// calls set_quality() again), so set_quality() alone is ignored for WebP/AVIF. The filter wins there.
		$q       = max( 1, min( 100, (int) $quality ) );
		$mime    = 'image/' . $format;
		$qual_cb = static function ( $default, $for_mime = '' ) use ( $q, $mime ) {
			return $for_mime === $mime ? $q : $default;
		};
		add_filter( 'wp_editor_set_quality', $qual_cb, 99, 2 );
		$saved = null;
		try {
			// The editor that really writes this format (an Imagick without an AVIF delegate would fail).
			$editor = Nitida_Images_Environment::editor_for( $path, $format );
			if ( is_wp_error( $editor ) ) {
				$saved = $editor;
			} else {
				$editor->set_quality( $q );
				$saved = $editor->save( $tmp, 'image/' . $format );
			}
		} catch ( Throwable $e ) {
			$saved = new WP_Error( 'encoder', $e->getMessage() );
		}
		remove_filter( 'image_strip_meta', $strip_cb, 99 );
		remove_filter( 'wp_editor_set_quality', $qual_cb, 99 );

		if ( is_wp_error( $saved ) || ! is_array( $saved ) || empty( $saved['path'] ) ) {
			self::discard( $tmp );
			$msg = is_wp_error( $saved ) ? $saved->get_error_message() : __( 'The image editor did not return a file.', 'nitida-images' );
			return self::fail( $id, $src, $format, 'encoder', $msg );
		}
		$out = wp_normalize_path( (string) $saved['path'] );
		if ( $out !== wp_normalize_path( $tmp ) ) {
			self::discard( $tmp );
			if ( dirname( $out ) !== dirname( wp_normalize_path( $tmp ) ) || false === strpos( wp_basename( $out ), '.tmp.' ) ) {
				// The editor wrote somewhere we did not ask for. Do not touch it; refuse the result.
				return self::fail( $id, $src, $format, 'encoder', __( 'The image editor wrote an unexpected file.', 'nitida-images' ) );
			}
		}

		$bytes = @file_get_contents( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- our own temp file.
		if ( ! is_string( $bytes ) ) {
			self::discard( $out );
			return self::fail( $id, $src, $format, 'encoder', __( 'The converted file could not be read.', 'nitida-images' ) );
		}
		$ok = Nitida_Images_Variants::validate_bytes( $bytes, $format, isset( $src['width'] ) ? (int) $src['width'] : 0, isset( $src['height'] ) ? (int) $src['height'] : 0 );
		if ( is_wp_error( $ok ) ) {
			self::discard( $out );
			return self::fail( $id, $src, $format, $ok->get_error_code(), $ok->get_error_message(), 422 );
		}
		$len = strlen( $bytes );
		unset( $bytes );
		$src_bytes = isset( $src['bytes'] ) ? (int) $src['bytes'] : 0;

		if ( $len >= $src_bytes ) {
			self::discard( $out );
			if ( Nitida_Images_Variants::owns( $id, $size, $format ) ) {
				Nitida_Images_Variants::delete( $dest ); // Our own older copy would otherwise still be served.
			}
			if ( $id > 0 ) {
				Nitida_Images_Variants::set_result(
					$id,
					$size,
					$format,
					array(
						'status' => 'skipped',
						'reason' => 'larger',
						'bytes'  => $len,
						'src'    => $src_bytes,
						'engine' => 'server',
					)
				);
			}
			return array(
				'status' => 'skipped',
				'reason' => 'larger',
			);
		}

		if ( ! Nitida_Images_Variants::may_write( $id, $size, $format, $dest ) ) {
			self::discard( $out ); // Someone put a file there while we were encoding.
			return self::exists( $id, $src, $format );
		}
		$done = Nitida_Images_Variants::commit( $out, $dest );
		if ( is_wp_error( $done ) ) {
			self::discard( $out );
			return self::fail( $id, $src, $format, $done->get_error_code(), $done->get_error_message() );
		}
		if ( $id > 0 ) {
			Nitida_Images_Variants::set_result(
				$id,
				$size,
				$format,
				array(
					'status' => 'done',
					'bytes'  => $len,
					'src'    => $src_bytes,
					'engine' => 'server',
					'q'      => max( 1, min( 100, (int) $quality ) ),
				)
			);
			do_action( 'nitida_images_variant_saved', $id, $size, $format, $dest );
		}
		return array(
			'status' => 'done',
			'bytes'  => $len,
		);
	}

	/* ---------------------------------------------------------------- memory */

	/** PHP memory limit in bytes; 0 when there is none. */
	public static function memory_limit() {
		$v = trim( (string) ini_get( 'memory_limit' ) );
		if ( '' === $v || '-1' === $v ) {
			return 0;
		}
		$n    = (int) $v;
		$unit = strtolower( substr( $v, -1 ) );
		if ( 'g' === $unit ) {
			$n *= 1024 * 1024 * 1024;
		} elseif ( 'm' === $unit ) {
			$n *= 1024 * 1024;
		} elseif ( 'k' === $unit ) {
			$n *= 1024;
		}
		return max( 0, $n );
	}

	/** Has PHP used more than 80 % of its memory limit? Long loops stop here and carry on in the next run. */
	public static function memory_pressure() {
		$limit = self::memory_limit();
		return $limit > 0 && memory_get_usage( true ) > 0.8 * $limit;
	}

	/**
	 * GD holds the decoded image in the PHP heap: about 5 bytes per pixel with the copy it makes while encoding.
	 * Imagick works outside the PHP heap and is not checked.
	 *
	 * @param array<string,mixed> $src    Source entry.
	 * @param string              $format Output format (decides which editor WordPress picks).
	 */
	private static function memory_short( array $src, $format ) {
		$limit = self::memory_limit();
		if ( $limit <= 0 || ! self::uses_gd( $format ) ) {
			return false;
		}
		$need = (int) $src['width'] * (int) $src['height'] * 5 + memory_get_usage();
		return $need > $limit;
	}

	/* ---------------------------------------------------------------- helpers */

	/** Is GD the editor that writes this format (the one editor_for() pins)? */
	private static function uses_gd( $format ) {
		return Nitida_Images_Environment::writes_with_gd( $format );
	}

	/** Number of color channels of an image file (4 = CMYK for a JPEG), 0 when unknown. */
	private static function channels( $path ) {
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged file just gives false.
		return ( is_array( $info ) && isset( $info['channels'] ) ) ? (int) $info['channels'] : 0;
	}

	/** Removes one of our temporary files. Anything else is left alone. */
	private static function discard( $path ) {
		$path = (string) $path;
		if ( '' !== $path && false !== strpos( wp_basename( $path ), '.tmp.' ) && file_exists( $path ) && Nitida_Images_Variants::is_safe_path( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * A sidecar from somebody else is already there: record it and leave it alone.
	 *
	 * @param int                 $id     Attachment ID.
	 * @param array<string,mixed> $src    Source entry.
	 * @param string              $format Format.
	 * @return array{status:string,reason:string}
	 */
	private static function exists( $id, array $src, $format ) {
		if ( $id > 0 ) {
			Nitida_Images_Variants::set_result(
				$id,
				isset( $src['size'] ) ? (string) $src['size'] : 'full',
				$format,
				array(
					'status' => 'skipped',
					'reason' => 'exists',
					'src'    => isset( $src['bytes'] ) ? (int) $src['bytes'] : 0,
					'engine' => 'server',
				)
			);
		}
		return array(
			'status' => 'skipped',
			'reason' => 'exists',
		);
	}

	/**
	 * Records an error for one size and format and returns it as WP_Error.
	 *
	 * @param int                 $id     Attachment ID (0: nothing is recorded).
	 * @param array<string,mixed> $src    Source entry.
	 * @param string              $format Format.
	 * @param string              $code   Reason code.
	 * @param string              $msg    Message.
	 * @param int                 $http   HTTP status for the error data.
	 * @return WP_Error
	 */
	private static function fail( $id, array $src, $format, $code, $msg, $http = 500 ) {
		if ( $id > 0 ) {
			Nitida_Images_Variants::set_result(
				$id,
				isset( $src['size'] ) ? (string) $src['size'] : 'full',
				$format,
				array(
					'status' => 'error',
					'reason' => substr( sanitize_key( (string) $code ), 0, 40 ),
					'error'  => substr( sanitize_text_field( self::hide_paths( (string) $msg ) ), 0, 200 ),
					'engine' => 'server',
					'src'    => isset( $src['bytes'] ) ? (int) $src['bytes'] : 0,
				)
			);
		}
		return new WP_Error( (string) $code, (string) $msg, array( 'status' => $http ) );
	}

	/**
	 * Error text without server paths: every user who may upload sees it in the media list. An absolute path is
	 * cut down to its file name. A path starts at the start of the text or after a space, quote, bracket, "=", ":",
	 * ";", ",", ">" ("file:/srv/...", "<code>/srv/...") or, with two parts or more, after "<" (not a closing tag).
	 * Folder names may hold spaces ("/home/Jane Doe/...", but then no dot, so "/a/x.jpg to /b/y.jpg" stays two
	 * paths); the file name ends at the first space.
	 *
	 * @param string $msg Message from ImageMagick or GD.
	 * @return string
	 */
	public static function hide_paths( $msg ) {
		$dirs = '(?:[\\\\/](?:[^\\\\/\s\'"<>:;|*?]+|[^\\\\/\r\n\t\'"<>:;|*?.]+)(?=[\\\\/]))';
		$file = '[\\\\/]([^\\\\/\s\'"<>:;|*?]+)';
		$msg  = (string) preg_replace( '#(?:^|(?<=[\s\'"`(\[=:;,>]))(?:[A-Za-z]:)?' . $dirs . '*' . $file . '#', '$1', (string) $msg );
		return (string) preg_replace( '#(?<=<)(?:[A-Za-z]:)?' . $dirs . '+' . $file . '#', '$1', $msg );
	}
}
