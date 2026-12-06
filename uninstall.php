<?php
/**
 * Runs when the plugin is deleted. Settings, options, transients, cron and user meta are always removed.
 * The WebP/AVIF copies we wrote and their records are removed only when "Delete all data when the plugin is deleted" is on.
 * Originals are never touched.
 *
 * @package NitidaImages
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The plugin is not loaded during uninstall: define what the classes need, then load only those.
if ( ! defined( 'NITIDA_IMAGES_VERSION' ) ) {
	define( 'NITIDA_IMAGES_VERSION', '0.1.2' );
}
if ( ! defined( 'NITIDA_IMAGES_FILE' ) ) {
	define( 'NITIDA_IMAGES_FILE', __DIR__ . '/nitida-images.php' );
}
if ( ! defined( 'NITIDA_IMAGES_DIR' ) ) {
	define( 'NITIDA_IMAGES_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'NITIDA_IMAGES_URL' ) ) {
	define( 'NITIDA_IMAGES_URL', plugin_dir_url( __FILE__ ) );
}
foreach ( array( 'variants', 'settings', 'stats', 'restore', 'environment', 'queue', 'delivery' ) as $nitida_images_class ) {
	$nitida_images_file = NITIDA_IMAGES_DIR . 'includes/class-' . $nitida_images_class . '.php';
	if ( is_readable( $nitida_images_file ) ) {
		require_once $nitida_images_file;
	}
}
unset( $nitida_images_class, $nitida_images_file );

if ( ! function_exists( 'nitida_images_uninstall_site' ) ) {
	/**
	 * Cleans one site. Each site has its own settings, so "delete on uninstall" is read per site.
	 *
	 * @param float $seconds Time allowed for deleting files on this site.
	 */
	function nitida_images_uninstall_site( $seconds ) {
		global $wpdb;
		$deadline = microtime( true ) + $seconds;

		$settings = get_option( 'nitida_images_settings', array() );
		$purge    = is_array( $settings ) && ! empty( $settings['delete_on_uninstall'] );

		// Take our blocks out of the .htaccess files (site root and uploads) first, so the site never serves a rule without its files.
		if ( class_exists( 'Nitida_Images_Delivery' ) ) {
			Nitida_Images_Delivery::remove_rules();
		}

		// Sidecars we wrote, through the record. A file without a record may belong to another plugin: never touched.
		// The record of an attachment goes with its files; when time runs out the rest keeps its record.
		if ( $purge && class_exists( 'Nitida_Images_Restore' ) ) {
			$last = 0;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall walks the records once; there is nothing to cache.
				$ids = (array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT 100",
						'_nitida_images',
						$last
					)
				);
				foreach ( $ids as $id ) {
					if ( microtime( true ) > $deadline ) {
						break 2;
					}
					$last = (int) $id;
					Nitida_Images_Restore::restore_attachment_detail( $last );
				}
			} while ( 100 === count( $ids ) );
		}

		// Temp files of a crashed run, and the self-test pair.
		if ( class_exists( 'Nitida_Images_Restore' ) ) {
			Nitida_Images_Restore::sweep_leftovers( max( $deadline, microtime( true ) + 5 ) );
		}

		wp_clear_scheduled_hook( 'nitida_images_process' );
		wp_clear_scheduled_hook( 'nitida_images_upgrade_rules' );

		// Options and transients named "nitida_images_*". The Pro add-on's "nitida_images_pro_*" is not ours to remove.
		$like = $wpdb->esc_like( 'nitida_images_' ) . '%';
		$pro  = $wpdb->esc_like( 'nitida_images_pro_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $like, $pro ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( array( '_transient_', '_transient_timeout_' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $wpdb->esc_like( $prefix . 'nitida_images_' ) . '%', $wpdb->esc_like( $prefix . 'nitida_images_pro_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( array( 'nitida_images_settings', 'nitida_images_queue', 'nitida_images_bulk', 'nitida_images_lock', 'nitida_images_delivery', 'nitida_images_restore_cursor', 'nitida_images_rules_version' ) as $option ) {
			delete_option( $option ); // Also clears the object cache.
		}
		delete_transient( 'nitida_images_stats' );

		// User meta (dismissed notices and hints).
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s AND meta_key NOT LIKE %s", $like, $pro ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

$nitida_images_seconds = (float) apply_filters( 'nitida_images_uninstall_time_limit', 25 );
if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $nitida_images_site ) {
		switch_to_blog( (int) $nitida_images_site );
		nitida_images_uninstall_site( $nitida_images_seconds );
		restore_current_blog();
	}
} else {
	nitida_images_uninstall_site( $nitida_images_seconds );
}
