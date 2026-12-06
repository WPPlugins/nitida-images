<?php
/**
 * What this site can do: server encoders, web server type, browser engine availability, isolation headers.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Environment checks. Everything is local: no request leaves the site.
 */
final class Nitida_Images_Environment {

	/** Core script module that holds wasm-vips (WordPress 7.1+). */
	const VIPS_MODULE = '@wordpress/vips/worker';

	/** @var array<string,bool> */
	private static $supports = array();

	/**
	 * Can the server engine (wp_get_image_editor) write this format?
	 *
	 * @param string $format webp or avif.
	 */
	public static function server_supports( $format ) {
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
			return false;
		}
		if ( ! isset( self::$supports[ $format ] ) ) {
			self::$supports[ $format ] = (bool) wp_image_editor_supports( array( 'mime_type' => 'image/' . $format ) ) && false !== self::encoder_for( $format );
		}
		return self::$supports[ $format ];
	}

	/**
	 * The image editor class that really writes this format, found by encoding a tiny test image once.
	 *
	 * An editor can report a format it cannot write: ImageMagick lists AVIF without an encode delegate on some
	 * hosts ("no encode delegate for this image format"). WordPress trusts the list, so every AVIF would fail while
	 * GD could write it. The result is kept in an option until WordPress, PHP or the editors change.
	 *
	 * @param string $format webp or avif.
	 * @return string|null|false Class name; null when no editor class can be probed here (tests, unusual setups:
	 *                           trust WordPress); false when none writes the format.
	 */
	public static function encoder_for( $format ) {
		// Core's own list of editor classes, read the way WordPress reads it.
		$classes = array_values( array_filter( (array) apply_filters( 'wp_image_editors', array( 'WP_Image_Editor_Imagick', 'WP_Image_Editor_GD' ) ), 'is_string' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- a WordPress core filter, not ours.
		if ( ! class_exists( 'WP_Image_Editor', false ) && function_exists( 'wp_image_editor_supports' ) ) {
			wp_image_editor_supports( array( 'mime_type' => 'image/jpeg' ) ); // Core loads its editor classes here.
		}
		// Only real editors (core's, or subclasses) can be probed; anything else is trusted as WordPress reports it.
		$classes = array_values(
			array_filter(
				$classes,
				static function ( $c ) {
					return class_exists( $c ) && is_subclass_of( $c, 'WP_Image_Editor' );
				}
			)
		);
		if ( ! $classes || ! is_readable( NITIDA_IMAGES_DIR . 'assets/test/nt-test.jpg' ) ) {
			return null;
		}
		global $wp_version;
		$key   = md5( implode( '|', array( $wp_version, PHP_VERSION, implode( ',', $classes ), class_exists( 'Imagick' ) ? Imagick::getVersion()['versionString'] : '', function_exists( 'gd_info' ) ? implode( ',', array_keys( array_filter( gd_info() ) ) ) : '' ) ) );
		$saved = get_option( 'nitida_images_encoders', array() );
		if ( is_array( $saved ) && isset( $saved['key'], $saved[ $format ] ) && $saved['key'] === $key ) {
			$cached = (string) $saved[ $format ];
			if ( '' !== $cached && in_array( $cached, $classes, true ) ) {
				return $cached;
			}
			// A failed probe can be passing trouble (full temp folder, a busy ImageMagick): try again after a day.
			if ( '' === $cached && isset( $saved[ $format . '_at' ] ) && time() - (int) $saved[ $format . '_at' ] < DAY_IN_SECONDS ) {
				return false;
			}
		}
		$found = '';
		$src   = NITIDA_IMAGES_DIR . 'assets/test/nt-test.jpg';
		foreach ( $classes as $class ) {
			if ( ! is_callable( array( $class, 'test' ) ) || ! call_user_func( array( $class, 'test' ), array( 'mime_type' => 'image/' . $format ) ) || ! call_user_func( array( $class, 'supports_mime_type' ), 'image/' . $format ) ) {
				continue;
			}
			$ok = self::probe( $class, $src, $format );
			if ( null === $ok ) {
				return null; // No safe temporary file here: trust WordPress and do not remember anything.
			}
			if ( $ok ) {
				$found = $class;
				break;
			}
		}
		$saved                    = is_array( $saved ) && isset( $saved['key'] ) && $saved['key'] === $key ? $saved : array( 'key' => $key );
		$saved[ $format ]         = $found;
		$saved[ $format . '_at' ] = time();
		update_option( 'nitida_images_encoders', $saved, false );
		return '' === $found ? false : $found;
	}

	/**
	 * Encodes the test image with one editor class into an owner-only temporary file and removes it again.
	 *
	 * @param string $class  Editor class.
	 * @param string $src    Test image.
	 * @param string $format webp or avif.
	 * @return bool|null True when a file came out, null when no safe temporary file could be made.
	 */
	private static function probe( $class, $src, $format ) {
		$base = @tempnam( get_temp_dir(), 'nt-probe-' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tempnam,WordPress.PHP.NoSilencedErrors.Discouraged -- unique, owner-only name; the editor needs a name that ends in the format.
		if ( ! $base ) {
			return null;
		}
		$tmp = $base . '.' . $format;
		// Someone else's file or link at the name we write to: do not touch it.
		if ( file_exists( $tmp ) || is_link( $tmp ) ) {
			wp_delete_file( $base );
			return null;
		}
		$cleanup = static function () use ( $base, $tmp ) {
			foreach ( array( $tmp, $base ) as $f ) {
				if ( is_file( $f ) && ! is_link( $f ) ) {
					wp_delete_file( $f );
				}
			}
		};
		register_shutdown_function( $cleanup ); // Also after a fatal error inside the encoder.
		$ok = false;
		try {
			$editor = new $class( $src );
			$loaded = $editor->load();
			$saved  = is_wp_error( $loaded ) ? $loaded : $editor->save( $tmp, 'image/' . $format );
			$ok     = ! is_wp_error( $saved ) && is_array( $saved ) && ! empty( $saved['path'] ) && wp_normalize_path( $saved['path'] ) === wp_normalize_path( $tmp ) && is_file( $tmp ) && filesize( $tmp ) > 12;
		} catch ( Throwable $e ) {
			$ok = false;
		} finally {
			$cleanup();
		}
		return $ok;
	}

	/**
	 * Is GD the editor that writes this format here? Follows encoder_for() (the editor the plugin pins), so the GD
	 * memory and CMYK checks also apply when ImageMagick is listed first but cannot write the format.
	 *
	 * @param string $format webp or avif.
	 */
	public static function writes_with_gd( $format ) {
		$class = self::encoder_for( $format );
		if ( ! is_string( $class ) ) {
			$class = function_exists( '_wp_image_editor_choose' ) ? _wp_image_editor_choose( array( 'mime_type' => 'image/' . $format ) ) : '';
		}
		$class = (string) $class;
		return '' !== $class && ( 'WP_Image_Editor_GD' === $class || is_subclass_of( $class, 'WP_Image_Editor_GD' ) || ( false === stripos( $class, 'imagick' ) && false !== stripos( $class, 'gd' ) ) );
	}

	/**
	 * wp_get_image_editor() for writing $format, pinned to the editor that really writes it (see encoder_for()).
	 * Add-ons that encode on their own use this too.
	 *
	 * @param string $path   Source file.
	 * @param string $format webp or avif.
	 * @return WP_Image_Editor|WP_Error
	 */
	public static function editor_for( $path, $format ) {
		$encoder = self::encoder_for( $format );
		$only    = static function ( $editors ) use ( $encoder ) {
			return is_string( $encoder ) ? array( $encoder ) : $editors;
		};
		add_filter( 'wp_image_editors', $only, 99 );
		try {
			return wp_get_image_editor( $path, array( 'mime_type' => 'image/' . $format ) );
		} finally {
			remove_filter( 'wp_image_editors', $only, 99 );
		}
	}

	/**
	 * Name of the editor WordPress would use for WebP output: imagick, gd or '' (none).
	 */
	public static function server_editor() {
		$class = function_exists( '_wp_image_editor_choose' ) ? _wp_image_editor_choose( array( 'mime_type' => 'image/webp' ) ) : false;
		if ( ! $class ) {
			return '';
		}
		return false !== stripos( (string) $class, 'imagick' ) ? 'imagick' : ( false !== stripos( (string) $class, 'gd' ) ? 'gd' : strtolower( (string) $class ) );
	}

	/**
	 * Web server family: apache, litespeed, nginx or other. LiteSpeed and Apache both read .htaccess.
	 */
	public static function server_software() {
		$sw = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		if ( false !== strpos( $sw, 'litespeed' ) ) {
			return 'litespeed';
		}
		if ( false !== strpos( $sw, 'nginx' ) || false !== strpos( $sw, 'openresty' ) ) {
			return 'nginx';
		}
		if ( false !== strpos( $sw, 'apache' ) ) {
			return 'apache';
		}
		return 'other';
	}

	/**
	 * Does this request say which web server runs the site? WP-CLI and "php wp-cron.php" from a system cron have no
	 * SERVER_SOFTWARE: there the self-test decides, not the server name.
	 */
	public static function server_known() {
		return isset( $_SERVER['SERVER_SOFTWARE'] ) && '' !== trim( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) );
	}

	/** Does the web server read .htaccess files? */
	public static function reads_htaccess() {
		return in_array( self::server_software(), array( 'apache', 'litespeed' ), true );
	}

	/** WordPress 7.1+ with the vips script module on disk. */
	public static function has_vips_module() {
		global $wp_version;
		if ( version_compare( (string) $wp_version, '7.1-alpha', '<' ) ) {
			return false;
		}
		return file_exists( ABSPATH . WPINC . '/js/dist/script-modules/vips/worker.min.js' );
	}

	/** SharedArrayBuffer needs a secure context: HTTPS, localhost or *.localhost (same rule as core). */
	public static function secure_context() {
		if ( function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
			return wp_is_client_side_media_processing_enabled();
		}
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) strtok( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ), ':' ) ) : '';
		return is_ssl() || 'localhost' === $host || ( strlen( $host ) > 10 && '.localhost' === substr( $host, -10 ) );
	}

	/**
	 * Can the browser engine be offered on this request? The page still checks crossOriginIsolated before using it.
	 */
	public static function browser_engine_available() {
		return (bool) apply_filters( 'nitida_images_browser_engine', self::has_vips_module() && self::secure_context() );
	}

	/** Major Chromium version from the User-Agent, or 0. */
	public static function chromium_version() {
		if ( function_exists( 'wp_get_chromium_major_version' ) ) {
			return (int) wp_get_chromium_major_version();
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return preg_match( '#Chrome/(\d+)#', $ua, $m ) ? (int) $m[1] : 0;
	}

	/**
	 * Isolation mode for our screen: 'dip' (Document-Isolation-Policy, Chromium 137+, what core uses) or 'corp'
	 * (COOP same-origin + COEP require-corp; Safari has no COEP credentialless, Faz 0).
	 */
	public static function isolation_mode() {
		return self::chromium_version() >= 137 ? 'dip' : 'corp';
	}

	/**
	 * Sends the isolation headers. Call only from our own screen's load-{hook}.
	 */
	public static function send_isolation_headers() {
		if ( headers_sent() || ! self::browser_engine_available() ) {
			return;
		}
		if ( 'dip' === self::isolation_mode() ) {
			header( 'Document-Isolation-Policy: isolate-and-credentialless' );
			return;
		}
		header( 'Cross-Origin-Opener-Policy: same-origin' );
		header( 'Cross-Origin-Embedder-Policy: require-corp' );
	}

	/**
	 * Free disk space in the uploads folder in bytes, or -1 when the host does not tell.
	 */
	public static function free_disk() {
		$dir = wp_upload_dir( null, false );
		if ( ! function_exists( 'disk_free_space' ) || empty( $dir['basedir'] ) ) {
			return -1;
		}
		$free = @disk_free_space( $dir['basedir'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- disabled on some hosts.
		return false === $free ? -1 : (int) $free;
	}

	/** @return array<string,mixed> Summary for the admin screen and the status endpoint. */
	public static function summary() {
		global $wp_version;
		return array(
			'wp'        => (string) $wp_version,
			'php'       => PHP_VERSION,
			'editor'    => self::server_editor(),
			'webp'      => self::server_supports( 'webp' ),
			'avif'      => self::server_supports( 'avif' ),
			'server'    => self::server_software(),
			'htaccess'  => self::reads_htaccess(),
			'browser'   => self::browser_engine_available(),
			'vips'      => self::has_vips_module(),
			'secure'    => self::secure_context(),
			'isolation' => self::isolation_mode(),
			'disk_free' => self::free_disk(),
		);
	}
}
