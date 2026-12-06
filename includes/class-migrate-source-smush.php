<?php
/**
 * Migration source: Smush (Smush Pro, "Local WebP").
 *
 * Layout, from the plugin's public source (plugins.svn.wordpress.org/wp-smushit) and its documentation:
 * - Local WebP files are not next to the image. They live in a folder beside uploads, wp-content/smush-webp/, which
 *   replicates the folder structure of uploads, and keep the full file name: smush-webp/2026/05/photo.jpg.webp.
 *   https://plugins.svn.wordpress.org/wp-smushit/tags/3.18.0/core/webp/class-webp-dir.php  (prepare_webp_path)
 *   https://plugins.svn.wordpress.org/wp-smushit/tags/3.18.0/core/webp/class-webp-apache.php  (rewrite target $1.webp)
 *   https://wpmudev.com/docs/wpmu-dev-plugins/smush/#local-webp
 *   Smush makes WebP locally; its AVIF is made by its CDN, so no AVIF file is looked for.
 * - Backups of originals ("Backup original images") sit next to the original: photo.bak.jpg, or photo-1.bak.jpg when
 *   the name is taken.
 *   https://plugins.svn.wordpress.org/wp-smushit/tags/4.3.7/core/backups/class-backups.php  (generate_unique_bak_file_path)
 * - Delivery: block "SMUSH-WEBP" in the .htaccess at the site root (uploads on multisite), or its Direct Conversion
 *   page rewriting.
 *   https://plugins.svn.wordpress.org/wp-smushit/tags/3.18.0/core/webp/class-webp-apache.php  (marker_suffix)
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Smush.
 */
final class Nitida_Images_Migrate_Source_Smush extends Nitida_Images_Migrate_Source {

	public function slug() {
		return 'smush';
	}

	public function label() {
		return 'Smush';
	}

	public function plugin_files() {
		return array( 'wp-smushit/wp-smush.php', 'wp-smush-pro/wp-smush.php' );
	}

	public function formats() {
		return array( 'webp' );
	}

	public function options() {
		return array( 'wp-smush-settings', 'wp-smush-webp_hide_wizard' );
	}

	public function folders() {
		return '' === $this->webp_dir() ? array() : array( $this->webp_dir() );
	}

	public function markers() {
		return array( 'SMUSH-WEBP' );
	}

	/** wp-content/smush-webp (without a trailing slash). */
	private function webp_dir() {
		return '' === self::uploads_parent() ? '' : self::uploads_parent() . 'smush-webp';
	}

	public function candidates( $source_path, $format ) {
		if ( 'webp' !== $format ) {
			return array();
		}
		$rel = self::relative( $source_path, self::uploads_dir() );
		return ( '' === $rel || '' === $this->webp_dir() ) ? array() : array( $this->webp_dir() . '/' . $rel . '.webp' );
	}

	public function backup_locations() {
		// Backups sit beside the originals, so the whole uploads folder is looked at for the .bak names.
		return '' === self::uploads_dir() ? array() : array( array( 'dir' => untrailingslashit( self::uploads_dir() ), 'pattern' => '/\.bak\.(jpe?g|png)$/i' ) );
	}

	public function picture_delivery() {
		// Direct Conversion has no option we can read safely; the WebP folder next to an active plugin is the sign.
		return ( '' !== $this->webp_dir() && is_dir( $this->webp_dir() ) ) ? __( 'page rewriting (Direct Conversion)', 'nitida-images' ) : '';
	}

	public function notes() {
		return array(
			__( 'Smush keeps its local WebP files in wp-content/smush-webp/, which repeats the folder structure of uploads (smush-webp/2026/05/photo.jpg.webp). Nitida Images copies each file to its own name next to the image and leaves the Smush folder alone. Smush makes AVIF only through its CDN.', 'nitida-images' ),
			__( 'When "Backup original images" is on, Smush keeps your originals next to the optimized files as photo.bak.jpg. Nitida Images does not use or remove them.', 'nitida-images' ),
			__( 'Smush can leave rewrite rules marked SMUSH-WEBP in your .htaccess file, or rewrite your pages with its Direct Conversion.', 'nitida-images' ),
		);
	}
}
