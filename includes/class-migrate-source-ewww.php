<?php
/**
 * Migration source: EWWW Image Optimizer.
 *
 * Layout, from the plugin's public source (github.com/nosilver4u/ewww-image-optimizer, version 8.x):
 * - WebP copies sit next to the image. Naming mode "append" (the default, option ewww_image_optimizer_webp_naming_mode)
 *   gives photo.jpg.webp, mode "replace" gives photo.webp.
 *   https://github.com/nosilver4u/ewww-image-optimizer/blob/master/common.php  (ewww_image_optimizer_webp_rewrite_verify)
 * - It makes WebP only. AVIF appears in the source only as a quality setting for WordPress core's own AVIF.
 * - Local backups of originals (option ewww_image_optimizer_backup_files = local) go to wp-content/ewww/image-backup/
 *   (uploads/ become image-backup/uploads/).
 *   https://github.com/nosilver4u/ewww-image-optimizer/blob/master/classes/class-backup.php
 * - Delivery: a block marked EWWWIO in the .htaccess at the site root (insert_with_markers), or picture tags / JS
 *   rewriting (options ewww_image_optimizer_picture_webp, ewww_image_optimizer_webp_for_cdn).
 *   https://github.com/nosilver4u/ewww-image-optimizer/blob/master/common.php  (ewww_image_optimizer_htaccess_path)
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * EWWW Image Optimizer.
 */
final class Nitida_Images_Migrate_Source_Ewww extends Nitida_Images_Migrate_Source {

	public function slug() {
		return 'ewww';
	}

	public function label() {
		return 'EWWW Image Optimizer';
	}

	public function plugin_files() {
		return array( 'ewww-image-optimizer/ewww-image-optimizer.php', 'ewww-image-optimizer-cloud/ewww-image-optimizer-cloud.php' );
	}

	public function formats() {
		return array( 'webp' );
	}

	public function options() {
		return array( 'ewww_image_optimizer_version', 'ewww_image_optimizer_webp' );
	}

	public function folders() {
		return array( self::content_dir() . 'ewww' );
	}

	public function markers() {
		return array( 'EWWWIO' );
	}

	public function candidates( $source_path, $format ) {
		if ( 'webp' !== $format ) {
			return array();
		}
		$append  = $source_path . '.webp';
		$base    = self::without_extension( $source_path );
		$replace = '' !== $base ? $base . '.webp' : '';
		$list    = 'replace' === $this->option_value( 'ewww_image_optimizer_webp_naming_mode', 'append' ) ? array( $replace, $append ) : array( $append, $replace );
		return array_values( array_filter( $list ) );
	}

	public function backup_locations() {
		$dirs = array( self::content_dir() . 'ewww/image-backup' );
		if ( '' !== self::uploads_dir() ) {
			$dirs[] = self::uploads_dir() . 'ewww/image-backup'; // EWWW moves its folder into uploads when wp-content is read-only.
		}
		$out = array();
		foreach ( $dirs as $dir ) {
			$out[] = array( 'dir' => $dir, 'pattern' => '' );
		}
		return $out;
	}

	public function picture_delivery() {
		if ( $this->option_value( 'ewww_image_optimizer_picture_webp', '' ) || $this->option_value( 'ewww_image_optimizer_webp_for_cdn', '' ) ) {
			return __( 'picture tags or JavaScript in your pages', 'nitida-images' );
		}
		return '';
	}

	public function notes() {
		return array(
			__( 'EWWW Image Optimizer keeps its WebP files next to your images. With its default naming that is photo.jpg.webp, the same name Nitida Images uses, so the file is adopted as it is. With the "replace" naming it is photo.webp, which is copied to the Nitida Images name. EWWW makes WebP only.', 'nitida-images' ),
			__( 'When "Backup originals" is set to local, EWWW keeps copies of your originals in wp-content/ewww/image-backup/. Nitida Images does not use or remove them.', 'nitida-images' ),
			__( 'EWWW can leave rewrite rules marked EWWWIO in the .htaccess file at your site root, and it can add picture tags or JavaScript to your pages.', 'nitida-images' ),
		);
	}
}
