<?php
/**
 * Migration source: Converter for Media (formerly WebP Converter for Media).
 *
 * Layout, from the plugin's public source (plugins.svn.wordpress.org/webp-converter-for-media, 6.x):
 * - Output goes to a mirror folder, wp-content/uploads-webpc/ (filter webpc_dir_path), which repeats the path below
 *   wp-content and keeps the full file name: uploads-webpc/uploads/2026/05/photo.jpg.webp and photo.jpg.avif.
 *   https://plugins.svn.wordpress.org/webp-converter-for-media/trunk/src/Conversion/OutputPathGenerator.php
 * - It never touches or backs up the originals.
 * - Delivery: blocks "Converter for Media" (older versions "WebP Converter") in the .htaccess files of wp-content,
 *   uploads and uploads-webpc, or a PHP pass-through loader (setting loader_type in the option webpc_settings).
 *   https://plugins.svn.wordpress.org/webp-converter-for-media/trunk/src/Loader/HtaccessLoader.php
 *   https://plugins.svn.wordpress.org/webp-converter-for-media/trunk/src/Settings/SettingsManager.php  (webpc_settings)
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Converter for Media.
 */
final class Nitida_Images_Migrate_Source_Converter_For_Media extends Nitida_Images_Migrate_Source {

	public function slug() {
		return 'converter-for-media';
	}

	public function label() {
		return 'Converter for Media';
	}

	public function plugin_files() {
		return array( 'webp-converter-for-media/webp-converter-for-media.php' );
	}

	public function options() {
		return array( 'webpc_settings' );
	}

	public function folders() {
		return '' === $this->output_dir() ? array() : array( $this->output_dir() );
	}

	public function markers() {
		return array( 'Converter for Media', 'WebP Converter' );
	}

	/** The mirror folder (without a trailing slash); the plugin's own filter wins while the plugin is loaded. */
	private function output_dir() {
		$dir = (string) apply_filters( 'webpc_dir_path', '', 'webp' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- another plugin's hook, read to find its folder.
		$dir = '' !== $dir ? $dir : ( '' !== self::uploads_parent() ? self::uploads_parent() . 'uploads-webpc' : '' );
		return untrailingslashit( wp_normalize_path( $dir ) );
	}

	public function candidates( $source_path, $format ) {
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
			return array();
		}
		$rel = self::relative( $source_path, self::uploads_parent() );
		return ( '' === $rel || '' === $this->output_dir() ) ? array() : array( $this->output_dir() . '/' . $rel . '.' . $format );
	}

	public function picture_delivery() {
		$s = $this->option_value( 'webpc_settings', array() );
		return ( is_array( $s ) && isset( $s['loader_type'] ) && 'passthru' === $s['loader_type'] ) ? __( 'pass-through delivery', 'nitida-images' ) : '';
	}

	public function notes() {
		return array(
			__( 'Converter for Media keeps its WebP and AVIF files in wp-content/uploads-webpc/, which repeats the folder structure (uploads-webpc/uploads/2026/05/photo.jpg.webp). Nitida Images copies each file to its own name next to the image and leaves that folder alone.', 'nitida-images' ),
			__( 'Converter for Media does not change your originals and keeps no backups.', 'nitida-images' ),
			__( 'It leaves rewrite rules marked "Converter for Media" in the .htaccess files of wp-content and uploads, or delivers the files through PHP.', 'nitida-images' ),
		);
	}
}
