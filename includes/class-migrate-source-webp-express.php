<?php
/**
 * Migration source: WebP Express.
 *
 * Layout, from the plugin's public source (github.com/rosell-dk/webp-express, 0.25.x):
 * - The setting "destination folder" decides. "Mingled" (uploads only) puts the file next to the image, and
 *   "destination extension" decides the name: "append" gives photo.jpg.webp, "set" gives photo.webp.
 *   "Separate" puts it below wp-content/webp-express/webp-images/, either by document-root structure
 *   (webp-images/doc-root/wp-content/uploads/2026/05/photo.jpg.webp) or by image root
 *   (webp-images/uploads/2026/05/photo.jpg.webp). All four are looked for.
 *   https://github.com/rosell-dk/webp-express/blob/master/lib/classes/ConvertHelperIndependent.php  (getDestination)
 * - It makes WebP only and keeps no backups of originals.
 * - Delivery: a block "WebP Express" in .htaccess files (site root, wp-content, uploads), written with
 *   insert_with_markers.
 *   https://github.com/rosell-dk/webp-express/blob/master/lib/classes/HTAccess.php
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * WebP Express.
 */
final class Nitida_Images_Migrate_Source_Webp_Express extends Nitida_Images_Migrate_Source {

	public function slug() {
		return 'webp-express';
	}

	public function label() {
		return 'WebP Express';
	}

	public function plugin_files() {
		return array( 'webp-express/webp-express.php' );
	}

	public function formats() {
		return array( 'webp' );
	}

	public function folders() {
		return array( self::content_dir() . 'webp-express' );
	}

	public function markers() {
		return array( 'WebP Express' );
	}

	public function candidates( $source_path, $format ) {
		if ( 'webp' !== $format ) {
			return array();
		}
		$out  = array( $source_path . '.webp' ); // Mingled, append.
		$root = self::content_dir() . 'webp-express/webp-images/';
		$doc  = isset( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( (string) wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : false; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only used to build a path that is checked on disk.
		if ( $doc ) {
			$rel = self::relative( $source_path, $doc );
			if ( '' !== $rel ) {
				$out[] = $root . 'doc-root/' . $rel . '.webp'; // Separate, document-root structure.
			}
		}
		$rel = self::relative( $source_path, self::uploads_dir() );
		if ( '' !== $rel ) {
			$out[] = $root . 'uploads/' . $rel . '.webp'; // Separate, image-root structure.
		}
		$base = self::without_extension( $source_path );
		if ( '' !== $base ) {
			$out[] = $base . '.webp'; // Mingled, set.
		}
		return $out;
	}

	public function notes() {
		return array(
			__( 'WebP Express keeps its WebP files either next to your images (photo.jpg.webp, or photo.webp) or in wp-content/webp-express/webp-images/, depending on its destination setting. Files at the Nitida Images name are adopted, the others are copied. WebP Express makes WebP only.', 'nitida-images' ),
			__( 'WebP Express does not change your originals and keeps no backups.', 'nitida-images' ),
			__( 'It leaves rewrite rules marked "WebP Express" in your .htaccess files while it is active or when it was deleted without deactivating.', 'nitida-images' ),
		);
	}
}
