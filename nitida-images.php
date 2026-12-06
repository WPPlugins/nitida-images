<?php
/**
 * Plugin Name:       Nitida Images
 * Plugin URI:        https://getnitida.com/images/
 * Description:       Converts your JPEG and PNG images to WebP and AVIF, in your browser or on your server. No cloud, no credits, originals are never touched.
 * Version:           0.1.2
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Nitida
 * Author URI:        https://getnitida.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nitida-images
 * Domain Path:       /languages
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

define( 'NITIDA_IMAGES_VERSION', '0.1.2' );
define( 'NITIDA_IMAGES_FILE', __FILE__ );
define( 'NITIDA_IMAGES_DIR', plugin_dir_path( __FILE__ ) );
define( 'NITIDA_IMAGES_URL', plugin_dir_url( __FILE__ ) );

/*
 * Class autoloader: Nitida_Images_Engine_Server -> includes/class-engine-server.php.
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'Nitida_Images_' ) ) {
			return;
		}
		$file = NITIDA_IMAGES_DIR . 'includes/class-' . str_replace( '_', '-', strtolower( substr( $class, 14 ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'Nitida_Images_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Nitida_Images_Plugin', 'deactivate' ) );
Nitida_Images_Plugin::boot();

// Bundled translations (languages/). WordPress 6.7 and newer find them by the Domain Path header; 6.5 and 6.6
// need this call. Translations from translate.wordpress.org in wp-content/languages still take precedence.
add_action(
	'init',
	static function () {
		if ( version_compare( get_bloginfo( 'version' ), '6.7', '<' ) ) {
			load_plugin_textdomain( 'nitida-images', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- needed for bundled translations before WordPress 6.7.
		}
	}
);
