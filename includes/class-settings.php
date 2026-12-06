<?php
/**
 * Global settings (option "nitida_images_settings").
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings registry. Read with Nitida_Images_Settings::get( 'key' ); the admin screen saves through update().
 */
final class Nitida_Images_Settings {

	const OPTION = 'nitida_images_settings';

	/**
	 * Quality per preset and format, 0-100. AVIF reaches the same visual quality at a much lower number than WebP
	 * (Faz 0: at 82 the AVIF file was twice the size of the WebP), so each format has its own scale.
	 */
	const QUALITY = array(
		'balanced' => array( 'webp' => 80, 'avif' => 55 ),
		'high'     => array( 'webp' => 88, 'avif' => 68 ),
		'small'    => array( 'webp' => 70, 'avif' => 45 ),
	);

	/** @return array<string,mixed> */
	public static function defaults() {
		return array(
			'formats'             => 'both',     // both, webp, avif.
			'quality'             => 'balanced', // balanced, high, small (see QUALITY).
			'max_size'            => 0,          // Longest side for new uploads in px; 0 = WordPress default (2560). The original is kept by WordPress.
			'strip_meta'          => 1,          // Drop EXIF/XMP from the WebP/AVIF copies. Orientation is applied and the color profile kept.
			'auto_convert'        => 1,          // Convert new uploads in the background (server engine, WP-Cron).
			'engine'              => 'auto',     // Bulk engine: auto (browser when available), browser, server.
			'delivery'            => 'auto',     // auto (rewrite when it passes the self-test, else picture), rewrite, picture, off.
			'delete_on_uninstall' => 0,          // Delete WebP/AVIF copies and all data when the plugin is deleted.
		);
	}

	public static function register() {
		add_filter( 'big_image_size_threshold', array( __CLASS__, 'big_image_threshold' ), 20 );
	}

	/** @return array<string,mixed> */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $saved ) ? array_merge( self::defaults(), $saved ) : self::defaults() );
	}

	/** @return mixed */
	public static function get( $key ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/** @param array<string,mixed> $values */
	public static function update( array $values ) {
		update_option( self::OPTION, self::sanitize( array_merge( self::all(), $values ) ), true );
	}

	/**
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $in ) {
		$out = array();
		$out['formats']  = ( isset( $in['formats'] ) && in_array( $in['formats'], array( 'both', 'webp', 'avif' ), true ) ) ? $in['formats'] : 'both';
		$out['quality']  = ( isset( $in['quality'] ) && is_string( $in['quality'] ) && isset( self::QUALITY[ $in['quality'] ] ) ) ? $in['quality'] : 'balanced';
		$max             = isset( $in['max_size'] ) && is_scalar( $in['max_size'] ) ? (int) $in['max_size'] : 0;
		$out['max_size'] = $max <= 0 ? 0 : max( 640, min( 10000, $max ) );
		$out['strip_meta']   = empty( $in['strip_meta'] ) ? 0 : 1;
		$out['auto_convert'] = empty( $in['auto_convert'] ) ? 0 : 1;
		$out['engine']   = ( isset( $in['engine'] ) && in_array( $in['engine'], array( 'auto', 'browser', 'server' ), true ) ) ? $in['engine'] : 'auto';
		$out['delivery'] = ( isset( $in['delivery'] ) && in_array( $in['delivery'], array( 'auto', 'rewrite', 'picture', 'off' ), true ) ) ? $in['delivery'] : 'auto';
		$out['delete_on_uninstall'] = empty( $in['delete_on_uninstall'] ) ? 0 : 1;
		return $out;
	}

	/**
	 * Formats to produce, in the order they are tried.
	 *
	 * @return string[] Subset of array( 'avif', 'webp' ).
	 */
	public static function formats() {
		$f = (string) self::get( 'formats' );
		if ( 'webp' === $f ) {
			return array( 'webp' );
		}
		if ( 'avif' === $f ) {
			return array( 'avif' );
		}
		return array( 'avif', 'webp' );
	}

	/**
	 * @param string $format webp or avif.
	 * @return int 1-100.
	 */
	public static function quality_for( $format ) {
		$preset = self::QUALITY[ (string) self::get( 'quality' ) ];
		$q      = isset( $preset[ $format ] ) ? $preset[ $format ] : 80;
		return max( 1, min( 100, (int) apply_filters( 'nitida_images_quality', $q, $format ) ) );
	}

	/**
	 * Core's big image threshold: new uploads larger than this get a "-scaled" copy and WordPress keeps the
	 * original file untouched. 0 leaves the core value alone.
	 *
	 * @param int|false $threshold Current value.
	 * @return int|false
	 */
	public static function big_image_threshold( $threshold ) {
		$max = (int) self::get( 'max_size' );
		return $max > 0 ? $max : $threshold;
	}

	/** Capability for the bulk screen and the settings. */
	public static function capability() {
		return (string) apply_filters( 'nitida_images_capability', 'manage_options' );
	}
}
