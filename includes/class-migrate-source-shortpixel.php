<?php
/**
 * Migration source: ShortPixel Image Optimizer.
 *
 * Layout, from the plugin's public source (github.com/short-pixel-optimizer/shortpixel-image-optimiser, 6.x):
 * - WebP and AVIF sit next to the image and REPLACE the extension by default: photo.webp, photo.avif. Defining the
 *   constants SHORTPIXEL_USE_DOUBLE_WEBP_EXTENSION / SHORTPIXEL_USE_DOUBLE_AVIF_EXTENSION gives photo.jpg.webp. The
 *   plugin looks for both names when reading.
 *   https://github.com/short-pixel-optimizer/shortpixel-image-optimiser/blob/master/class/Model/Image/ImageModel.php  (getImageType)
 *   https://github.com/short-pixel-optimizer/shortpixel-image-optimiser/blob/master/class/Model/EnvironmentModel.php  (useDoubleWebpExtension)
 * - Backups of originals: uploads/ShortpixelBackups/, mirroring the path below uploads (SHORTPIXEL_BACKUP_FOLDER).
 *   https://github.com/short-pixel-optimizer/shortpixel-image-optimiser/blob/master/wp-shortpixel.php
 * - Delivery: block "ShortPixelWebp" in the .htaccess of the site root (also uploads and wp-content), chosen by the
 *   setting deliverWebp (1 rewrite, 2 picture tags, 3 pass-through) in the option spio_settings.
 *   https://github.com/short-pixel-optimizer/shortpixel-image-optimiser/blob/master/class/Helper/UtilHelper.php  (alterHtaccess)
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * ShortPixel Image Optimizer.
 */
final class Nitida_Images_Migrate_Source_Shortpixel extends Nitida_Images_Migrate_Source {

	public function slug() {
		return 'shortpixel';
	}

	public function label() {
		return 'ShortPixel Image Optimizer';
	}

	public function plugin_files() {
		return array( 'shortpixel-image-optimiser/wp-shortpixel.php' );
	}

	public function options() {
		return array( 'spio_settings' );
	}

	public function folders() {
		return '' === self::uploads_dir() ? array() : array( self::uploads_dir() . 'ShortpixelBackups' );
	}

	public function markers() {
		return array( 'ShortPixelWebp' );
	}

	public function candidates( $source_path, $format ) {
		if ( ! in_array( $format, array( 'webp', 'avif' ), true ) ) {
			return array();
		}
		$const   = 'webp' === $format ? 'SHORTPIXEL_USE_DOUBLE_WEBP_EXTENSION' : 'SHORTPIXEL_USE_DOUBLE_AVIF_EXTENSION';
		$double  = $source_path . '.' . $format;
		$base    = self::without_extension( $source_path );
		$single  = '' !== $base ? $base . '.' . $format : '';
		$prefers = defined( $const ) && constant( $const );
		return array_values( array_filter( $prefers ? array( $double, $single ) : array( $single, $double ) ) );
	}

	public function backup_locations() {
		return '' === self::uploads_dir() ? array() : array( array( 'dir' => self::uploads_dir() . 'ShortpixelBackups', 'pattern' => '' ) );
	}

	public function picture_delivery() {
		$s = $this->option_value( 'spio_settings', array() );
		if ( is_array( $s ) && ! empty( $s['deliverWebp'] ) && 2 === (int) $s['deliverWebp'] ) {
			return __( 'picture tags in your pages', 'nitida-images' );
		}
		if ( is_array( $s ) && ! empty( $s['deliverWebp'] ) && 3 === (int) $s['deliverWebp'] ) {
			return __( 'pass-through delivery', 'nitida-images' );
		}
		return '';
	}

	public function notes() {
		return array(
			__( 'ShortPixel keeps its WebP and AVIF files next to your images. By default it replaces the ending (photo.webp, photo.avif), so the files are copied to the Nitida Images names. With its "double extension" constant it uses photo.jpg.webp, which is adopted as it is.', 'nitida-images' ),
			__( 'ShortPixel keeps backups of your originals in wp-content/uploads/ShortpixelBackups/. Nitida Images does not use or remove them.', 'nitida-images' ),
			__( 'ShortPixel can leave rewrite rules marked ShortPixelWebp in your .htaccess files, or deliver through picture tags.', 'nitida-images' ),
		);
	}
}
