<?php
/**
 * Migration source: Imagify.
 *
 * Layout, from the plugin's public source (github.com/wp-media/imagify-plugin, version 2.x):
 * - WebP and AVIF copies sit next to the image and keep its full name: photo.jpg.webp, photo.jpg.avif.
 *   https://github.com/wp-media/imagify-plugin/blob/develop/inc/functions/formatting.php  (imagify_path_to_nextgen)
 *   https://imagify.io/documentation/enable-webp-images-works
 * - Backups of originals (setting "backup") go to uploads/backup/, which mirrors the uploads folder (filter
 *   imagify_backup_directory can move it).
 *   https://github.com/wp-media/imagify-plugin/blob/develop/inc/functions/attachments.php  (get_imagify_backup_dir_path)
 * - Delivery "rewrite": blocks "Imagify: rewrite rules for webp" and "... for avif" (and a file type block) in the
 *   .htaccess at the site root. Delivery "picture": settings display_nextgen + display_nextgen_method in the option
 *   imagify_settings.
 *   https://github.com/wp-media/imagify-plugin/blob/develop/classes/Webp/RewriteRules/Apache.php
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Imagify.
 */
final class Nitida_Images_Migrate_Source_Imagify extends Nitida_Images_Migrate_Source {

	public function slug() {
		return 'imagify';
	}

	public function label() {
		return 'Imagify';
	}

	public function plugin_files() {
		return array( 'imagify/imagify.php' );
	}

	public function options() {
		return array( 'imagify_settings' );
	}

	public function markers() {
		return array( 'Imagify: rewrite rules for webp', 'Imagify: rewrite rules for avif' );
	}

	public function candidates( $source_path, $format ) {
		return in_array( $format, array( 'webp', 'avif' ), true ) ? array( $source_path . '.' . $format ) : array();
	}

	public function backup_locations() {
		if ( '' === self::uploads_dir() ) {
			return array();
		}
		$dir = self::uploads_dir() . 'backup';
		/** This filter is Imagify's own; it only has an effect while Imagify is loaded. */
		$dir = apply_filters( 'imagify_backup_directory', $dir ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- another plugin's hook, read to find its folder.
		return array( array( 'dir' => untrailingslashit( wp_normalize_path( (string) $dir ) ), 'pattern' => '' ) );
	}

	public function picture_delivery() {
		$s = $this->option_value( 'imagify_settings', array() );
		if ( ! is_array( $s ) ) {
			return '';
		}
		$on     = ! empty( $s['display_nextgen'] ) || ! empty( $s['display_webp'] );
		$method = isset( $s['display_nextgen_method'] ) ? $s['display_nextgen_method'] : ( isset( $s['display_webp_method'] ) ? $s['display_webp_method'] : '' );
		return ( $on && 'picture' === $method ) ? __( 'picture tags in your pages', 'nitida-images' ) : '';
	}

	public function notes() {
		return array(
			__( 'Imagify keeps its WebP and AVIF files next to your images with the same names Nitida Images uses (photo.jpg.webp, photo.jpg.avif), so they are adopted as they are, without copying.', 'nitida-images' ),
			__( 'When "Backup original images" is on, Imagify keeps copies of your originals in wp-content/uploads/backup/. Nitida Images does not use or remove them.', 'nitida-images' ),
			__( 'Imagify can leave rewrite rules (marked "Imagify: rewrite rules for webp" and "for avif") in the .htaccess file at your site root, or add picture tags to your pages.', 'nitida-images' ),
		);
	}
}
