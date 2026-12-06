<?php
/**
 * Admin: the Media > Nitida Images screen, its assets, the settings form and the Media Library column.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen. Hooks are registered by register(); the pure helpers are static so tests can call them.
 */
final class Nitida_Images_Admin {

	const SLUG        = 'nitida-images';
	const SAVE_ACTION = 'nitida_images_save';
	const BULK_MODULE = 'nitida-images-bulk';
	const MEDIA_MODULE = 'nitida-images-media';
	const REST_NS     = 'nitida-images/v1';

	/** @var string Screen hook suffix of our page (filled by add_menu()). */
	private static $hook = '';

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( __CLASS__, 'handle_save' ) );
		add_filter( 'manage_media_columns', array( __CLASS__, 'media_columns' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'media_column' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( NITIDA_IMAGES_FILE ), array( __CLASS__, 'action_links' ), 10 );
	}

	/** Address of our screen. */
	public static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'upload.php' ) );
	}

	/* ---------------------------------------------------------------------
	 * Pure helpers (unit tested)
	 * ------------------------------------------------------------------ */

	/**
	 * Is this request our screen (upload.php?page=nitida-images)? Works before the screen object exists.
	 *
	 * @param string $pagenow Current admin file.
	 * @param string $page    Value of the "page" query argument.
	 */
	public static function matches_screen( $pagenow, $page ) {
		return 'upload.php' === $pagenow && self::SLUG === $page;
	}

	public static function is_our_screen() {
		global $pagenow;
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing check.
		return self::matches_screen( (string) $pagenow, $page );
	}

	/**
	 * Isolation headers are sent only on our own screen, only when the browser engine can run and only when the
	 * engine setting does not force the server engine. They break cross-origin embeds (the admin bar avatar), so
	 * no other screen gets them.
	 *
	 * @param bool   $our_screen        Is this our screen.
	 * @param string $engine            Engine setting: auto, browser or server.
	 * @param bool   $browser_available Environment::browser_engine_available().
	 */
	public static function should_isolate( $our_screen, $engine, $browser_available ) {
		return (bool) $our_screen && 'server' !== $engine && (bool) $browser_available;
	}

	/** Script module data for the page needs the `script_module_data_{id}` filter, added in WordPress 6.7. */
	public static function data_filter_supported( $wp_version ) {
		return version_compare( (string) $wp_version, '6.7', '>=' );
	}

	/**
	 * Settings from a form post. Unchecked checkboxes are absent from the post, so they are set to 0 here;
	 * Settings::update() merges with the saved values and would otherwise keep the old "on".
	 *
	 * @param array $post Unslashed or raw $_POST.
	 * @return array<string,mixed>
	 */
	public static function settings_from_post( array $post ) {
		$in = array();
		foreach ( array( 'formats', 'quality', 'engine', 'delivery' ) as $key ) {
			if ( isset( $post[ $key ] ) && is_scalar( $post[ $key ] ) ) {
				$in[ $key ] = sanitize_text_field( wp_unslash( (string) $post[ $key ] ) );
			}
		}
		$in['max_size'] = isset( $post['max_size'] ) && is_scalar( $post['max_size'] ) ? max( 0, (int) $post['max_size'] ) : 0;
		foreach ( array( 'strip_meta', 'auto_convert', 'delete_on_uninstall' ) as $key ) {
			$in[ $key ] = empty( $post[ $key ] ) ? 0 : 1;
		}
		return $in;
	}

	/**
	 * Saves the settings form. Capability first, then the nonce.
	 *
	 * @param array $post The request body.
	 * @return true|WP_Error
	 */
	public static function process_save( array $post ) {
		if ( ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			return new WP_Error( 'nitida_images_forbidden', __( 'You are not allowed to change these settings.', 'nitida-images' ), array( 'status' => 403 ) );
		}
		$nonce = isset( $post['_wpnonce'] ) && is_scalar( $post['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $post['_wpnonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::SAVE_ACTION ) ) {
			return new WP_Error( 'nitida_images_nonce', __( 'The link you followed has expired. Go back and try again.', 'nitida-images' ), array( 'status' => 403 ) );
		}
		Nitida_Images_Settings::update( self::settings_from_post( $post ) );
		return true;
	}

	/**
	 * Adds our column before "Date" (or at the end).
	 *
	 * @param array<string,string> $columns Media list columns.
	 * @return array<string,string>
	 */
	public static function insert_column( array $columns, $label ) {
		$out = array();
		foreach ( $columns as $key => $title ) {
			if ( 'date' === $key ) {
				$out['nitida_images'] = $label;
			}
			$out[ $key ] = $title;
		}
		if ( ! isset( $out['nitida_images'] ) ) {
			$out['nitida_images'] = $label;
		}
		return $out;
	}

	/**
	 * Share of bytes saved by the best copy of each size (the smaller of WebP and AVIF), or null.
	 *
	 * @param array $meta Variants::get_meta() result.
	 * @return int|null Percent, 0-100.
	 */
	public static function saved_percent( array $meta ) {
		$before = 0;
		$after  = 0;
		foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $formats ) {
			$best = 0;
			$src  = 0;
			foreach ( is_array( $formats ) ? $formats : array() as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['status'], $entry['bytes'], $entry['src'] ) || 'done' !== $entry['status'] || (int) $entry['src'] < 1 ) {
					continue;
				}
				$src  = (int) $entry['src'];
				$best = 0 === $best ? (int) $entry['bytes'] : min( $best, (int) $entry['bytes'] );
			}
			if ( $src > 0 && $best > 0 ) {
				$before += $src;
				$after  += $best;
			}
		}
		if ( $before < 1 ) {
			return null;
		}
		return (int) max( 0, min( 100, round( ( 1 - $after / $before ) * 100 ) ) );
	}

	/** First error message of an attachment record, or ''. */
	public static function first_error( array $meta ) {
		foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $formats ) {
			foreach ( is_array( $formats ) ? $formats : array() as $entry ) {
				if ( is_array( $entry ) && isset( $entry['status'] ) && 'error' === $entry['status'] ) {
					$msg = isset( $entry['error'] ) ? Nitida_Images_Engine_Server::hide_paths( (string) $entry['error'] ) : '';
					return '' !== $msg ? $msg : ( isset( $entry['reason'] ) ? (string) $entry['reason'] : '' );
				}
			}
		}
		return '';
	}

	/* ---------------------------------------------------------------------
	 * Menu, assets, headers
	 * ------------------------------------------------------------------ */

	public static function add_menu() {
		$hook = add_media_page(
			__( 'Nitida Images', 'nitida-images' ),
			__( 'Nitida Images', 'nitida-images' ),
			Nitida_Images_Settings::capability(),
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
		if ( $hook ) {
			self::$hook = $hook;
			add_action( 'load-' . $hook, array( __CLASS__, 'on_load' ) );
		}
	}

	/**
	 * Our screen's load-{hook}: the only place that sends isolation headers. The browser engine needs
	 * cross-origin isolation (SharedArrayBuffer); the page checks crossOriginIsolated again before using it.
	 */
	public static function on_load( $sender = null ) {
		if ( ! self::is_our_screen() ) {
			return;
		}
		$engine = (string) Nitida_Images_Settings::get( 'engine' );
		if ( 'server' === $engine ) {
			return;
		}
		if ( self::should_isolate( true, $engine, Nitida_Images_Environment::browser_engine_available() ) ) {
			// $sender is a test seam (headers cannot be read back in the CLI); WordPress passes no argument.
			if ( $sender instanceof Closure ) {
				$sender();
				return;
			}
			Nitida_Images_Environment::send_isolation_headers();
		}
	}

	/**
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( '' !== self::$hook && self::$hook === $hook_suffix ) {
			wp_enqueue_style( 'nitida-images-admin', NITIDA_IMAGES_URL . 'assets/admin/admin.css', array(), NITIDA_IMAGES_VERSION );
			$deps = array();
			if ( self::browser_enabled() ) {
				// Dynamic: it goes into the import map but is only fetched when a worker imports it.
				$deps[] = array(
					'id'     => Nitida_Images_Environment::VIPS_MODULE,
					'import' => 'dynamic',
				);
			}
			wp_enqueue_script_module( self::BULK_MODULE, NITIDA_IMAGES_URL . 'assets/admin/bulk.js', $deps, NITIDA_IMAGES_VERSION );
			self::module_data( self::BULK_MODULE, array( __CLASS__, 'bulk_data' ), NITIDA_IMAGES_URL . 'assets/admin/bulk.js' );
			return;
		}
		if ( 'upload.php' === $hook_suffix && current_user_can( 'upload_files' ) ) {
			wp_enqueue_style( 'nitida-images-admin', NITIDA_IMAGES_URL . 'assets/admin/admin.css', array(), NITIDA_IMAGES_VERSION );
			wp_enqueue_script_module( self::MEDIA_MODULE, NITIDA_IMAGES_URL . 'assets/admin/media.js', array(), NITIDA_IMAGES_VERSION );
			self::module_data( self::MEDIA_MODULE, array( __CLASS__, 'media_data' ), NITIDA_IMAGES_URL . 'assets/admin/media.js' );
		}
	}

	/**
	 * Hands data to a script module. WordPress 6.7+ prints it through `script_module_data_{id}`; on 6.5 and 6.6
	 * the same JSON element is printed in the footer, which is what the modules read. WordPress 6.5 and 6.6 also
	 * print enqueued script modules only on the front end (wp_head / wp_footer), so there the module tag is printed
	 * here too. These versions never get the browser engine, so no import map is needed. A module URL that is
	 * printed twice is still evaluated once.
	 *
	 * @param string   $id       Module ID.
	 * @param callable $callback Returns the data array.
	 */
	public static function module_data( $id, $callback, $src = '' ) {
		global $wp_version;
		if ( self::data_filter_supported( $wp_version ) ) {
			add_filter(
				'script_module_data_' . $id,
				static function ( $data ) use ( $callback ) {
					return array_merge( is_array( $data ) ? $data : array(), call_user_func( $callback ) );
				}
			);
			return;
		}
		add_action(
			'admin_print_footer_scripts',
			static function () use ( $id, $callback, $src ) {
				echo '<script type="application/json" id="wp-script-module-data-' . esc_attr( $id ) . '">' . wp_json_encode( call_user_func( $callback ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . '</script>';
				if ( '' !== $src ) {
					wp_print_script_tag(
						array(
							'type' => 'module',
							'src'  => add_query_arg( 'ver', NITIDA_IMAGES_VERSION, $src ),
							'id'   => $id . '-js-module',
						)
					);
				}
			}
		);
	}

	/** Is the browser engine offered on this screen? */
	private static function browser_enabled() {
		return 'server' !== (string) Nitida_Images_Settings::get( 'engine' ) && Nitida_Images_Environment::browser_engine_available();
	}

	/** Why the browser engine is not offered, as text ('' when it is). */
	public static function browser_why() {
		if ( 'server' === (string) Nitida_Images_Settings::get( 'engine' ) ) {
			return __( 'The engine setting is "Server".', 'nitida-images' );
		}
		if ( ! Nitida_Images_Environment::has_vips_module() ) {
			return __( 'The browser engine needs WordPress 7.1 or later.', 'nitida-images' );
		}
		if ( ! Nitida_Images_Environment::secure_context() ) {
			return __( 'The browser engine needs HTTPS.', 'nitida-images' );
		}
		return Nitida_Images_Environment::browser_engine_available() ? '' : __( 'The browser engine is switched off on this site.', 'nitida-images' );
	}

	/** @return array<string,mixed> Data of the bulk module. */
	public static function bulk_data() {
		$data = array(
			'rest'       => esc_url_raw( rest_url( self::REST_NS ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'workerUrl'  => esc_url_raw( NITIDA_IMAGES_URL . 'assets/admin/worker.js?ver=' . rawurlencode( NITIDA_IMAGES_VERSION ) ),
			'ajaxUrl'    => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
			'engine'     => (string) Nitida_Images_Settings::get( 'engine' ),
			'browser'    => self::browser_enabled(),
			'browserWhy' => self::browser_why(),
			'vipsModule' => Nitida_Images_Environment::VIPS_MODULE,
			'strings'    => self::bulk_strings(),
		);
		if ( ! Nitida_Images_Upsell::is_pro() ) {
			$data['dismiss'] = array(
				'action' => Nitida_Images_Upsell::ACTION,
				'nonce'  => wp_create_nonce( Nitida_Images_Upsell::ACTION ),
			);
		}
		/**
		 * Whether a running bulk is driven in the background (by an add-on's cron), so the screen does not ask the
		 * user to press Continue.
		 *
		 * @param bool $background Default false: the free plugin converts while this screen is open.
		 */
		$data['background'] = (bool) apply_filters( 'nitida_images_background', false );
		/**
		 * Data of the bulk screen module (an add-on may point workerUrl to its own worker that speaks the same
		 * messages, or add strings).
		 *
		 * @param array $data Data.
		 */
		return (array) apply_filters( 'nitida_images_bulk_data', $data );
	}

	/** @return array<string,mixed> Data of the media module. */
	public static function media_data() {
		return array(
			'rest'   => esc_url_raw( rest_url( self::REST_NS ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'labels' => array_merge(
				self::status_labels(),
				array(
					'working'   => __( 'Working...', 'nitida-images' ),
					'converted' => __( 'Conversion finished.', 'nitida-images' ),
					'queued'    => __( 'Queued: the background run converts it shortly.', 'nitida-images' ),
					'restored'  => __( 'Copies removed.', 'nitida-images' ),
					/* translators: %s: error message */
					'failed'    => __( 'Failed: %s', 'nitida-images' ),
					/* translators: %s: percent saved */
					'saved'     => sprintf( __( '-%s%%', 'nitida-images' ), '%s' ), // The script puts the number in.
				)
			),
		);
	}

	/** @return array<string,string> */
	private static function status_labels() {
		return array(
			'none'    => __( 'Not converted', 'nitida-images' ),
			'done'    => __( 'Optimized', 'nitida-images' ),
			'partial' => __( 'Partly done', 'nitida-images' ),
			'error'   => __( 'Error', 'nitida-images' ),
			'skipped' => __( 'Skipped', 'nitida-images' ),
		);
	}

	/**
	 * Every string of the bulk screen script. Script modules have no wp_set_script_translations, so they are
	 * translated here. No plural forms: counts are shown as label and value.
	 *
	 * @return array<string,mixed>
	 */
	public static function bulk_strings() {
		return array(
			'start'               => __( 'Start', 'nitida-images' ),
			'startAgain'          => __( 'Run again', 'nitida-images' ),
			'pause'               => __( 'Pause', 'nitida-images' ),
			'pausing'             => __( 'Pausing after the current images...', 'nitida-images' ),
			'resume'              => __( 'Resume', 'nitida-images' ),
			'continue'            => __( 'Continue', 'nitida-images' ),
			'ready'               => __( 'Ready.', 'nitida-images' ),
			'paused'              => __( 'Paused. Press Resume to continue.', 'nitida-images' ),
			'done'                => __( 'Finished.', 'nitida-images' ),
			'continueHere'        => __( 'Continue in this browser (faster)', 'nitida-images' ),
			'background'          => __( 'Converting in the background on your server. You can close this tab.', 'nitida-images' ),
			'stalled'             => __( 'A conversion is marked as running, but nothing on this screen is driving it (the tab was closed or reloaded). Press Continue to carry on.', 'nitida-images' ),
			'loading'             => __( 'Loading the browser engine. The first run downloads about 3.7 MB, later runs use your browser cache.', 'nitida-images' ),
			/* translators: %d: number of parallel workers */
			'runningBrowser'      => __( 'Converting in your browser with %d parallel workers.', 'nitida-images' ),
			'runningServer'       => __( 'Converting on your server.', 'nitida-images' ),
			/* translators: %d: percent, a multiple of 10 */
			'percent'             => __( 'Progress: %d percent.', 'nitida-images' ),
			/* translators: %s: reason */
			'fallback'            => __( 'The browser engine could not run (%s). Switched to the server engine. Keep this tab open.', 'nitida-images' ),
			/* translators: %s: reason */
			'browserOff'          => __( 'The browser engine is not available (%s). Using the server engine.', 'nitida-images' ),
			'connection'          => __( 'The connection to the site was lost. Press Continue to try again.', 'nitida-images' ),
			/* translators: %d: number of workers */
			'engineBrowser'       => __( 'Browser engine: converts in this browser with up to %d parallel workers. Your images do not leave your site.', 'nitida-images' ),
			/* translators: %s: reason the browser engine is off */
			'engineServer'        => __( 'Server engine: converts on your server while this screen stays open. (%s)', 'nitida-images' ),
			'engineBrowserFailed' => __( 'Server engine: the browser engine failed on this screen, so the server is used until you reload.', 'nitida-images' ),
			/* translators: %d: number of workers */
			'envBrowserOk'        => __( 'Ready, up to %d parallel workers', 'nitida-images' ),
			'whyUnavailable'      => __( 'The browser engine is not available on this site.', 'nitida-images' ),
			'whyIsolated'         => __( 'This page is not cross-origin isolated, so the browser cannot share memory with the converter. A security plugin or your host may remove the needed headers.', 'nitida-images' ),
			'whyNoWorker'         => __( 'This browser cannot run web workers.', 'nitida-images' ),
			'noModule'            => __( 'The WordPress image module was not found.', 'nitida-images' ),
			'encoderBroken'       => __( 'the converter keeps failing', 'nitida-images' ),
			'unknownError'        => __( 'unknown error', 'nitida-images' ),
			'timeout'             => __( 'The conversion took too long.', 'nitida-images' ),
			'workerStopped'       => __( 'The converter stopped.', 'nitida-images' ),
			/* translators: %d: HTTP status */
			'fetchFailed'         => __( 'Could not read the image (HTTP %d).', 'nitida-images' ),
			/* translators: 1: attachment ID, 2: title, 3: message */
			'errorItem'           => __( '#%1$s %2$s: %3$s', 'nitida-images' ),
			'reasons'             => array(
				'larger'      => __( 'the copy was not smaller', 'nitida-images' ),
				'animated'    => __( 'animated image', 'nitida-images' ),
				'unsupported' => __( 'format not supported', 'nitida-images' ),
				'memory'      => __( 'not enough memory', 'nitida-images' ),
				'encoder'     => __( 'conversion failed', 'nitida-images' ),
			),
			'restore'             => __( 'Remove all WebP and AVIF copies', 'nitida-images' ),
			'restoreConfirm'      => __( 'Click again to remove all copies', 'nitida-images' ),
			/* translators: %d: number of files removed so far */
			'restoring'           => __( 'Removing copies... Removed so far: %d', 'nitida-images' ),
			/* translators: %d: number of files removed */
			'restoreDone'         => __( 'Done. Copies removed: %d. Your original images were not touched.', 'nitida-images' ),
			/* translators: %d: number of images whose copies could not be removed */
			'restorePartial'      => __( 'Some copies could not be removed (%d images). Check the folder permissions and try again.', 'nitida-images' ),
			/* translators: %s: error message */
			'restoreFailed'       => __( 'Stopped: %s', 'nitida-images' ),
			'testing'             => __( 'Testing...', 'nitida-images' ),
			'tested'              => __( 'Test finished.', 'nitida-images' ),
			'delivery'            => self::delivery_labels(),
		);
	}

	/** @return array<string,string> */
	private static function delivery_labels() {
		return array(
			'rewrite' => __( 'Rewrite rules: the web server sends the WebP or AVIF copy to browsers that accept it.', 'nitida-images' ),
			'picture' => __( 'Picture tags: the page offers the WebP or AVIF copy to browsers that accept it.', 'nitida-images' ),
			'off'     => __( 'Off: visitors get your original images.', 'nitida-images' ),
		);
	}

	/**
	 * "Settings" link in the Plugins list.
	 *
	 * @param string[] $links Action links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			return $links;
		}
		return array_merge( array( 'nitida_images_settings' => '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'nitida-images' ) . '</a>' ), $links );
	}

	/* ---------------------------------------------------------------------
	 * Settings form (admin-post)
	 * ------------------------------------------------------------------ */

	public static function handle_save() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in process_save().
		$result = self::process_save( is_array( $_POST ) ? $_POST : array() );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 403 ) );
		}
		wp_safe_redirect( self::page_url( array( 'nt_saved' => 1 ) ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Media Library column
	 * ------------------------------------------------------------------ */

	public static function media_columns( $columns ) {
		if ( ! current_user_can( 'upload_files' ) || ! is_array( $columns ) ) {
			return $columns;
		}
		return self::insert_column( $columns, __( 'Nitida', 'nitida-images' ) );
	}

	/**
	 * @param string $column  Column key.
	 * @param int    $post_id Attachment ID.
	 */
	public static function media_column( $column, $post_id ) {
		if ( 'nitida_images' !== $column ) {
			return;
		}
		$id = (int) $post_id;
		if ( ! in_array( (string) get_post_mime_type( $id ), Nitida_Images_Variants::SOURCE_MIMES, true ) ) {
			echo '<span aria-hidden="true">&ndash;</span><span class="screen-reader-text">' . esc_html__( 'Not a JPEG or PNG image', 'nitida-images' ) . '</span>';
			return;
		}
		$status = Nitida_Images_Variants::status( $id );
		$meta   = Nitida_Images_Variants::get_meta( $id );
		$labels = self::status_labels();
		$saved  = 'none' === $status ? null : self::saved_percent( $meta );
		$can    = current_user_can( 'edit_post', $id );
		$error  = 'error' === $status ? self::first_error( $meta ) : '';

		echo '<div class="nt-cell" data-nt-id="' . esc_attr( (string) $id ) . '" data-nt-status="' . esc_attr( $status ) . '">';
		echo '<span class="nt-badge nt-badge-' . esc_attr( $status ) . '">' . esc_html( isset( $labels[ $status ] ) ? $labels[ $status ] : $status ) . '</span>';
		/* translators: %s: percent saved */
		echo '<span class="nt-saved">' . ( $saved ? esc_html( sprintf( __( '-%s%%', 'nitida-images' ), $saved ) ) : '' ) . '</span>';
		if ( $can ) {
			echo '<span class="nt-links">';
			echo '<button type="button" class="button-link" data-nt-action="convert"' . ( in_array( $status, array( 'none', 'partial', 'error' ), true ) ? '' : ' hidden' ) . '>' . esc_html__( 'Convert', 'nitida-images' ) . '</button>';
			echo '<button type="button" class="button-link" data-nt-action="restore"' . ( 'none' === $status ? ' hidden' : '' ) . '>' . esc_html__( 'Restore', 'nitida-images' ) . '</button>';
			echo '</span>';
		}
		echo '<span class="nt-error"' . ( '' === $error ? ' hidden' : '' ) . '>' . esc_html( $error ) . '</span>';
		echo '<span class="screen-reader-text" role="status" aria-live="polite" data-nt-live></span>';
		echo '</div>';
	}

	/* ---------------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------------ */

	/** Calls a static method of a class another workstream owns, if it exists. */
	private static function optional( $class, $method, $default ) {
		if ( class_exists( $class ) && method_exists( $class, $method ) ) {
			return call_user_func( array( $class, $method ) );
		}
		return $default;
	}

	private static function yes_no( $on ) {
		return $on ? __( 'Yes', 'nitida-images' ) : __( 'No', 'nitida-images' );
	}

	/** Prints a <select> row of the settings table. */
	private static function select_row( $name, $label, array $options, $current, $help = '' ) {
		echo '<tr><th scope="row"><label for="nt-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<select name="' . esc_attr( $name ) . '" id="nt-' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . ( (string) $value === (string) $current ? ' selected' : '' ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select>';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/** Prints a checkbox row of the settings table. */
	private static function check_row( $name, $label, $checked, $help = '' ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label for="nt-' . esc_attr( $name ) . '"><input type="checkbox" name="' . esc_attr( $name ) . '" id="nt-' . esc_attr( $name ) . '" value="1"' . ( $checked ? ' checked' : '' ) . '> ';
		echo esc_html( $help ) . '</label></td></tr>';
	}

	public static function render_page() {
		if ( ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to open this page.', 'nitida-images' ), '', array( 'response' => 403 ) );
		}
		$s        = Nitida_Images_Settings::all();
		$delivery = self::optional( 'Nitida_Images_Delivery', 'state', array() );
		$delivery = is_array( $delivery ) ? $delivery : array();
		$active   = isset( $delivery['active'] ) ? (string) $delivery['active'] : '';
		$dlabels  = self::delivery_labels();
		$server   = Nitida_Images_Environment::server_software();
		$editor   = Nitida_Images_Environment::server_editor();
		$why      = self::browser_why();
		$servers  = array(
			'apache'    => 'Apache',
			'litespeed' => 'LiteSpeed',
			'nginx'     => 'Nginx',
			'other'     => __( 'Other', 'nitida-images' ),
		);
		$snippet  = 'nginx' === $server ? self::optional( 'Nitida_Images_Delivery', 'nginx_snippet', '' ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display flag after a redirect.
		$saved    = isset( $_GET['nt_saved'] );
		?>
		<div class="wrap nt-wrap">
			<h1><?php echo esc_html__( 'Nitida Images', 'nitida-images' ); ?></h1>
			<hr class="wp-header-end">

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Settings saved.', 'nitida-images' ); ?></p></div>
			<?php endif; ?>

			<noscript>
				<div class="notice notice-warning"><p><?php echo esc_html__( 'JavaScript is needed for the bulk conversion on this screen.', 'nitida-images' ); ?></p></div>
			</noscript>

			<section class="nt-card" aria-labelledby="nt-h-status">
				<h2 id="nt-h-status"><?php echo esc_html__( 'Status', 'nitida-images' ); ?></h2>
				<table class="nt-table">
					<tbody>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Library', 'nitida-images' ); ?></th>
						<td>
							<?php echo esc_html__( 'JPEG and PNG images:', 'nitida-images' ); ?> <strong id="nt-lib-images">-</strong><br>
							<?php echo esc_html__( 'Optimized:', 'nitida-images' ); ?> <strong id="nt-lib-optimized">-</strong><br>
							<?php echo esc_html__( 'Space saved:', 'nitida-images' ); ?> <strong id="nt-lib-saved">-</strong>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Server engine', 'nitida-images' ); ?></th>
						<td>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: Yes or No, 2: Yes or No */
									__( 'WebP: %1$s. AVIF: %2$s.', 'nitida-images' ),
									self::yes_no( Nitida_Images_Environment::server_supports( 'webp' ) ),
									self::yes_no( Nitida_Images_Environment::server_supports( 'avif' ) )
								)
							);
							if ( '' !== $editor ) {
								echo ' ' . esc_html( sprintf( /* translators: %s: image library name */ __( 'Image library: %s.', 'nitida-images' ), 'gd' === $editor ? 'GD' : ucfirst( $editor ) ) );
							}
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Browser engine', 'nitida-images' ); ?></th>
						<td id="nt-env-browser"><?php echo esc_html( '' === $why ? __( 'Checking your browser...', 'nitida-images' ) : $why ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Delivery', 'nitida-images' ); ?></th>
						<td>
							<span id="nt-delivery-text"><?php echo esc_html( isset( $dlabels[ $active ] ) ? $dlabels[ $active ] : __( 'Not set up yet. It is set up when the first image has been converted.', 'nitida-images' ) ); ?></span>
							<?php if ( ! empty( $delivery['error'] ) ) : ?>
								<br><span class="nt-muted"><?php echo esc_html( (string) $delivery['error'] ); ?></span>
							<?php endif; ?>
							<?php $named = count( array_unique( Nitida_Images_Variants::sidecar_named_attachments() ) ); ?>
							<?php if ( $named ) : ?>
								<br><span class="nt-error">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: number of uploads */
										__( 'Uploads with a file name like photo.jpg.webp: %s. A visitor can get such a file in place of the photo it is named after. Rename or delete them in the media library.', 'nitida-images' ),
										number_format_i18n( $named )
									)
								);
								?>
								</span>
							<?php endif; ?>
							<br>
							<button type="button" class="button button-small" id="nt-delivery-test"><?php echo esc_html__( 'Test delivery again', 'nitida-images' ); ?></button>
							<span id="nt-delivery-status" role="status" aria-live="polite" class="nt-muted"></span>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Web server', 'nitida-images' ); ?></th>
						<td>
							<?php echo esc_html( isset( $servers[ $server ] ) ? $servers[ $server ] : $server ); ?>
							<?php if ( is_string( $snippet ) && '' !== $snippet ) : ?>
								<details class="nt-details">
									<summary><?php echo esc_html__( 'Nginx configuration', 'nitida-images' ); ?></summary>
									<p><?php echo esc_html__( 'Nginx does not read .htaccess. Add this to your site configuration to serve the WebP and AVIF copies:', 'nitida-images' ); ?></p>
									<pre class="nt-pre"><?php echo esc_html( $snippet ); ?></pre>
								</details>
							<?php endif; ?>
						</td>
					</tr>
					</tbody>
				</table>
			</section>

			<?php Nitida_Images_Upsell::render_hints(); ?>

			<section class="nt-card" id="nt-bulk" aria-labelledby="nt-h-bulk" data-state="idle">
				<h2 id="nt-h-bulk"><?php echo esc_html__( 'Convert your library', 'nitida-images' ); ?></h2>
				<p class="nt-muted" id="nt-engine-note"></p>
				<p class="description"><?php echo esc_html__( 'Creates WebP and AVIF copies next to your images. Your original files are never changed or removed.', 'nitida-images' ); ?></p>
				<div class="nt-actions">
					<button type="button" class="button button-primary" id="nt-start"><?php echo esc_html__( 'Start', 'nitida-images' ); ?></button>
					<button type="button" class="button" id="nt-pause" hidden><?php echo esc_html__( 'Pause', 'nitida-images' ); ?></button>
					<button type="button" class="button button-primary" id="nt-resume" hidden><?php echo esc_html__( 'Resume', 'nitida-images' ); ?></button>
				</div>
				<div class="nt-loading" id="nt-loading" hidden><span class="spinner is-active" aria-hidden="true"></span></div>
				<progress class="nt-progress" id="nt-progress" max="100" value="0" aria-label="<?php echo esc_attr__( 'Bulk conversion progress', 'nitida-images' ); ?>"></progress>
				<p class="nt-bulk-status"><span id="nt-status" role="status" aria-live="polite"></span> <span id="nt-percent" class="nt-muted"></span></p>
				<p class="nt-keepopen" id="nt-keepopen" hidden><?php echo esc_html__( 'Keep this tab open. Closing it stops the conversion. You can continue later.', 'nitida-images' ); ?></p>
				<dl class="nt-stats">
					<div class="nt-stat"><dt><?php echo esc_html__( 'Processed', 'nitida-images' ); ?></dt><dd id="nt-n-processed">0 / 0</dd></div>
					<div class="nt-stat"><dt><?php echo esc_html__( 'Skipped', 'nitida-images' ); ?></dt><dd id="nt-n-skipped">0</dd></div>
					<div class="nt-stat"><dt><?php echo esc_html__( 'Errors', 'nitida-images' ); ?></dt><dd id="nt-n-errors">0</dd></div>
					<div class="nt-stat"><dt><?php echo esc_html__( 'Space saved', 'nitida-images' ); ?></dt><dd id="nt-n-saved">0 KB</dd></div>
				</dl>
				<div id="nt-errors-box" hidden>
					<h3><?php echo esc_html__( 'Recent problems', 'nitida-images' ); ?></h3>
					<ul class="nt-errors" id="nt-errors"></ul>
				</div>
			</section>

			<section class="nt-card nt-form" aria-labelledby="nt-h-settings">
				<h2 id="nt-h-settings"><?php echo esc_html__( 'Settings', 'nitida-images' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
					<?php wp_nonce_field( self::SAVE_ACTION ); ?>
					<table class="form-table" role="presentation">
						<tbody>
						<?php
						self::select_row(
							'formats',
							__( 'Formats', 'nitida-images' ),
							array(
								'both' => __( 'AVIF and WebP', 'nitida-images' ),
								'webp' => __( 'WebP only', 'nitida-images' ),
								'avif' => __( 'AVIF only', 'nitida-images' ),
							),
							$s['formats'],
							__( 'AVIF is smaller but slower to make. Browsers that cannot show AVIF get WebP, then your original.', 'nitida-images' )
						);
						self::select_row(
							'quality',
							__( 'Quality', 'nitida-images' ),
							array(
								'balanced' => __( 'Balanced', 'nitida-images' ),
								'high'     => __( 'High quality', 'nitida-images' ),
								'small'    => __( 'Smallest files', 'nitida-images' ),
							),
							$s['quality']
						);
						?>
						<tr>
							<th scope="row"><label for="nt-max_size"><?php echo esc_html__( 'Longest side for new uploads', 'nitida-images' ); ?></label></th>
							<td>
								<input type="number" min="0" max="10000" step="1" class="small-text" name="max_size" id="nt-max_size" value="<?php echo esc_attr( (string) $s['max_size'] ); ?>"> px
								<p class="description"><?php echo esc_html__( '0 keeps the WordPress default (2560 px). WordPress keeps the full-size original.', 'nitida-images' ); ?></p>
							</td>
						</tr>
						<?php
						self::check_row( 'strip_meta', __( 'Metadata', 'nitida-images' ), ! empty( $s['strip_meta'] ), __( 'Remove camera data (EXIF) from the WebP and AVIF copies. The color profile stays.', 'nitida-images' ) );
						self::check_row( 'auto_convert', __( 'New uploads', 'nitida-images' ), ! empty( $s['auto_convert'] ), __( 'Convert new uploads in the background.', 'nitida-images' ) );
						self::select_row(
							'engine',
							__( 'Bulk engine', 'nitida-images' ),
							array(
								'auto'    => __( 'Automatic (browser when possible)', 'nitida-images' ),
								'browser' => __( 'Browser', 'nitida-images' ),
								'server'  => __( 'Server', 'nitida-images' ),
							),
							$s['engine'],
							__( 'The browser engine converts in this browser tab and needs WordPress 7.1 and HTTPS. The server engine runs while this screen is open.', 'nitida-images' )
						);
						self::select_row(
							'delivery',
							__( 'Delivery', 'nitida-images' ),
							array(
								'auto'    => __( 'Automatic', 'nitida-images' ),
								'rewrite' => __( 'Rewrite rules (Apache, LiteSpeed)', 'nitida-images' ),
								'picture' => __( 'Picture tags', 'nitida-images' ),
								'off'     => __( 'Off', 'nitida-images' ),
							),
							$s['delivery'],
							__( 'How visitors get the WebP and AVIF copies. Automatic tests rewrite rules first and falls back to picture tags.', 'nitida-images' )
						);
						self::check_row( 'delete_on_uninstall', __( 'Uninstall', 'nitida-images' ), ! empty( $s['delete_on_uninstall'] ), __( 'Delete all WebP and AVIF copies and the plugin data when the plugin is deleted.', 'nitida-images' ) );
						?>
						</tbody>
					</table>
					<?php submit_button( __( 'Save settings', 'nitida-images' ) ); ?>
				</form>
			</section>

			<?php
			/**
			 * Extra cards on the Nitida Images screen, between Settings and Restore (used by add-ons).
			 */
			do_action( 'nitida_images_admin_sections' );
			?>

			<section class="nt-card" aria-labelledby="nt-h-restore">
				<h2 id="nt-h-restore"><?php echo esc_html__( 'Restore', 'nitida-images' ); ?></h2>
				<p><?php echo esc_html__( 'Removes every WebP and AVIF copy this plugin made. Your original images stay exactly as they are, and your site goes back to serving them.', 'nitida-images' ); ?></p>
				<div class="nt-actions">
					<button type="button" class="button" id="nt-restore"><?php echo esc_html__( 'Remove all WebP and AVIF copies', 'nitida-images' ); ?></button>
					<button type="button" class="button" id="nt-restore-cancel" hidden><?php echo esc_html__( 'Cancel', 'nitida-images' ); ?></button>
				</div>
				<p id="nt-restore-status" role="status" aria-live="polite" class="nt-muted"></p>
			</section>
		</div>
		<?php
	}
}
