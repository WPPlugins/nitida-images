<?php
/**
 * Bootstrap: every component registers its own hooks.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires the components together.
 */
final class Nitida_Images_Plugin {

	public static function boot() {
		Nitida_Images_Settings::register();
		Nitida_Images_Queue::register();
		Nitida_Images_Delivery::register();
		Nitida_Images_Restore::register();
		if ( class_exists( 'Nitida_Images_Migrate' ) ) {
			Nitida_Images_Migrate::register(); // Migration assistant (other image plugins' WebP files).
		}
		add_action( 'rest_api_init', array( 'Nitida_Images_Rest', 'register_routes' ) );
		if ( is_admin() ) {
			Nitida_Images_Admin::register();
			Nitida_Images_Upsell::register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Nitida_Images_Cli::register();
		}
	}

	/**
	 * Activation: nothing is converted and no file is written. Delivery is set up when the first image is converted.
	 *
	 * @param bool $network_wide Activated for the whole network.
	 */
	public static function activate( $network_wide = false ) {
		if ( $network_wide ) {
			return;
		}
		add_option( Nitida_Images_Settings::OPTION, Nitida_Images_Settings::defaults(), '', true );
	}

	/**
	 * Deactivation: stop cron and take the rewrite blocks out of the .htaccess files, so the site serves the original
	 * files again. Sidecar files and settings stay until the plugin is deleted.
	 */
	public static function deactivate() {
		Nitida_Images_Queue::unschedule();
		Nitida_Images_Delivery::deactivate();
	}
}
