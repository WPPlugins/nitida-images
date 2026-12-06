<?php
/**
 * Pro hints. Everything here is a description with a link: no locked feature, no tracking, no review nag, no
 * dashboard ad and no request to another site.
 *
 * Rules (approved by the product owner):
 * - Shown only on the Nitida Images screen (and the "Pro" link in the Plugins list), only to users who may use it.
 * - At most one contextual hint at a time. One extra dismissible notice. Each can be dismissed, stored per user.
 * - Nothing at all when NITIDA_IMAGES_PRO_VERSION is defined.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hint selection, dismissing and rendering. The selection is a pure function so it can be unit tested.
 */
final class Nitida_Images_Upsell {

	/** User meta: list of dismissed keys. */
	const DISMISSED = 'nitida_images_upsell_dismissed';
	const ACTION    = 'nitida_images_dismiss';
	const BASE_URL  = 'https://getnitida.com/images/';

	/** Every key that can be dismissed. "notice" is the one admin notice, the rest are inline hints. */
	const KEYS = array( 'notice', 'bulk_server', 'woocommerce', 'cloudflare', 'large_library', 'multisite', 'theme_images' );

	/** Static hints, most relevant first. "bulk_server" is separate: it replaces them while a server bulk runs. */
	const HINT_ORDER = array( 'woocommerce', 'cloudflare', 'large_library', 'multisite', 'theme_images' );

	const LARGE_LIBRARY = 5000;

	public static function register() {
		if ( self::is_pro() ) {
			return;
		}
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'ajax_dismiss' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( NITIDA_IMAGES_FILE ), array( __CLASS__, 'action_links' ), 20 );
	}

	/* ---------------------------------------------------------------------
	 * Pure helpers (unit tested)
	 * ------------------------------------------------------------------ */

	/**
	 * Which inline hint to show: at most one, never when Pro is active, never a dismissed one.
	 *
	 * @param array $ctx pro (bool), dismissed (string[]), bulk_server (a server bulk is running), woocommerce,
	 *                   cloudflare, multisite (bools), images (int, JPEG/PNG in the library), theme_images (bool).
	 * @return string A key of self::KEYS or ''.
	 */
	public static function select_hint( array $ctx ) {
		$ctx = array_merge(
			array(
				'pro'          => false,
				'dismissed'    => array(),
				'bulk_server'  => false,
				'woocommerce'  => false,
				'cloudflare'   => false,
				'multisite'    => false,
				'images'       => 0,
				'theme_images' => false,
			),
			$ctx
		);
		if ( $ctx['pro'] ) {
			return '';
		}
		$dismissed = is_array( $ctx['dismissed'] ) ? $ctx['dismissed'] : array();
		$applies   = array(
			'bulk_server'   => (bool) $ctx['bulk_server'],
			'woocommerce'   => (bool) $ctx['woocommerce'],
			'cloudflare'    => (bool) $ctx['cloudflare'],
			'large_library' => (int) $ctx['images'] > self::LARGE_LIBRARY,
			'multisite'     => (bool) $ctx['multisite'],
			'theme_images'  => (bool) $ctx['theme_images'],
		);
		foreach ( array_merge( array( 'bulk_server' ), self::HINT_ORDER ) as $key ) {
			if ( $applies[ $key ] && ! in_array( $key, $dismissed, true ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Whether the single admin notice shows: only once the plugin has done something useful, so a new user
	 * is not greeted by an ad.
	 *
	 * @param array $ctx pro (bool), dismissed (string[]), optimized (int attachments with a converted copy).
	 */
	public static function show_notice( array $ctx ) {
		$ctx = array_merge(
			array(
				'pro'       => false,
				'dismissed' => array(),
				'optimized' => 0,
			),
			$ctx
		);
		if ( $ctx['pro'] || (int) $ctx['optimized'] < 1 ) {
			return false;
		}
		return ! in_array( 'notice', is_array( $ctx['dismissed'] ) ? $ctx['dismissed'] : array(), true );
	}

	/** Link to the Pro page, tagged with the place it was shown. */
	public static function url( $key ) {
		return self::BASE_URL . '?utm_source=nitida-images&utm_medium=plugin&utm_content=' . rawurlencode( (string) $key );
	}

	/** Title and text of every hint (translated). */
	public static function texts() {
		return array(
			'notice'        => array(
				__( 'Convert without keeping a tab open', 'nitida-images' ),
				__( 'Nitida Images Pro keeps converting in the background, and can also convert the images in your theme folder.', 'nitida-images' ),
			),
			'bulk_server'   => array(
				__( 'Closing this tab stops the conversion', 'nitida-images' ),
				__( 'The server engine only works while this screen is open. Pro keeps going in the background.', 'nitida-images' ),
			),
			'woocommerce'   => array(
				__( 'A store has many images', 'nitida-images' ),
				__( 'Product galleries add up quickly. Pro converts them in the background, so you do not need to keep this screen open.', 'nitida-images' ),
			),
			'cloudflare'    => array(
				__( 'Your site seems to be behind Cloudflare', 'nitida-images' ),
				__( 'See how Pro works on sites that sit behind a CDN or a cache.', 'nitida-images' ),
			),
			'large_library' => array(
				__( 'A large library takes a while', 'nitida-images' ),
				__( 'Converting thousands of images is easier when it runs in the background. Pro does that, so you can close this tab.', 'nitida-images' ),
			),
			'multisite'     => array(
				__( 'Running a network of sites', 'nitida-images' ),
				__( 'See what Pro offers when you manage more than one site.', 'nitida-images' ),
			),
			'theme_images'  => array(
				__( 'Images in your theme folder', 'nitida-images' ),
				__( 'We found images in your theme. They are not in the Media Library, so this free version leaves them alone. Pro can convert them too.', 'nitida-images' ),
			),
		);
	}

	/* ---------------------------------------------------------------------
	 * State
	 * ------------------------------------------------------------------ */

	public static function is_pro() {
		return defined( 'NITIDA_IMAGES_PRO_VERSION' );
	}

	/** @return string[] Keys this user dismissed. */
	public static function dismissed() {
		$d = get_user_meta( get_current_user_id(), self::DISMISSED, true );
		return is_array( $d ) ? array_values( array_filter( $d, 'is_string' ) ) : array();
	}

	/**
	 * Stores a dismissal for the current user.
	 *
	 * @param string $key One of self::KEYS.
	 * @return bool False for an unknown key.
	 */
	public static function dismiss( $key ) {
		if ( ! in_array( $key, self::KEYS, true ) ) {
			return false;
		}
		$d = self::dismissed();
		if ( ! in_array( $key, $d, true ) ) {
			$d[] = $key;
			update_user_meta( get_current_user_id(), self::DISMISSED, $d );
		}
		return true;
	}

	/**
	 * What the page knows about this site. Cheap checks only, and only called on our own screen.
	 *
	 * @return array See select_hint().
	 */
	public static function context() {
		$optimized = 0;
		$images    = 0;
		if ( class_exists( 'Nitida_Images_Stats' ) && method_exists( 'Nitida_Images_Stats', 'summary' ) ) {
			$s         = Nitida_Images_Stats::summary();
			$optimized = is_array( $s ) && isset( $s['optimized'] ) ? (int) $s['optimized'] : 0;
			$images    = is_array( $s ) && isset( $s['images'] ) ? (int) $s['images'] : 0;
		}
		return array(
			'pro'          => self::is_pro(),
			'dismissed'    => self::dismissed(),
			'bulk_server'  => false, // Known only to the page script; see render_hints().
			'woocommerce'  => class_exists( 'WooCommerce' ),
			'cloudflare'   => ! empty( $_SERVER['HTTP_CF_RAY'] ) || ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ),
			'multisite'    => is_multisite(),
			'images'       => $images,
			'optimized'    => $optimized,
			'theme_images' => self::theme_has_images(),
		);
	}

	/**
	 * Does the active theme ship a few JPEG/PNG files in its usual image folders? Bounded (a handful of folders,
	 * no recursion) and cached for a day.
	 */
	public static function theme_has_images() {
		$cached = get_transient( 'nitida_images_theme_images' );
		if ( false !== $cached ) {
			return '1' === (string) $cached;
		}
		$count = 0;
		$dirs  = array( get_stylesheet_directory(), get_template_directory() );
		foreach ( array_unique( $dirs ) as $dir ) {
			foreach ( array( '', '/images', '/img', '/assets/images', '/assets/img' ) as $sub ) {
				$path = $dir . $sub;
				if ( ! is_dir( $path ) ) {
					continue;
				}
				$names = scandir( $path );
				foreach ( is_array( $names ) ? $names : array() as $name ) {
					$count += preg_match( '/\.(jpe?g|png)$/i', $name ) ? 1 : 0;
				}
			}
		}
		$has = $count >= 3;
		set_transient( 'nitida_images_theme_images', $has ? '1' : '0', DAY_IN_SECONDS );
		return $has;
	}

	/* ---------------------------------------------------------------------
	 * Output
	 * ------------------------------------------------------------------ */

	/**
	 * One hint box. Dismissing is handled by bulk.js (data-nt-dismiss).
	 *
	 * @param string $key    Hint key.
	 * @param string $id     Element id ('' for none).
	 * @param bool   $hidden Print it hidden (the page script shows it when it applies).
	 */
	public static function render_hint( $key, $id = '', $hidden = false ) {
		$texts = self::texts();
		if ( ! isset( $texts[ $key ] ) ) {
			return;
		}
		echo '<aside class="nt-hint"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' data-nt-hint-key="' . esc_attr( $key ) . '"' . ( $hidden ? ' hidden' : '' ) . ' aria-label="' . esc_attr( $texts[ $key ][0] ) . '">';
		echo '<div class="nt-hint-body"><strong>' . esc_html( $texts[ $key ][0] ) . '</strong>' . esc_html( $texts[ $key ][1] ) . '</div>';
		echo '<div class="nt-hint-actions"><a class="button" href="' . esc_url( self::url( $key ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'See Pro', 'nitida-images' ) . '</a>';
		echo '<button type="button" class="button-link" data-nt-dismiss>' . esc_html__( 'Dismiss', 'nitida-images' ) . '</button></div></aside>';
	}

	/**
	 * Prints the hints of the Nitida Images screen: the static one that applies (if any) and the server bulk
	 * hint, hidden. bulk.js shows the second one and hides the first while a server bulk runs, so only one is
	 * ever visible.
	 */
	public static function render_hints() {
		if ( self::is_pro() ) {
			return;
		}
		$ctx    = self::context();
		$static = self::select_hint( $ctx );
		if ( '' !== $static ) {
			self::render_hint( $static, 'nt-hint-static' );
		}
		if ( ! in_array( 'bulk_server', $ctx['dismissed'], true ) ) {
			self::render_hint( 'bulk_server', 'nt-hint-bulk', true );
		}
	}

	/** The one admin notice, on our screen only. */
	public static function render_notice() {
		if ( self::is_pro() || ! Nitida_Images_Admin::is_our_screen() || ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			return;
		}
		$ctx = self::context();
		if ( ! self::show_notice( $ctx ) ) {
			return;
		}
		$texts = self::texts();
		echo '<div class="notice notice-info nt-notice" data-nt-hint-key="notice"><p><strong>' . esc_html( $texts['notice'][0] ) . '</strong> ' . esc_html( $texts['notice'][1] ) . '</p>';
		echo '<p class="nt-hint-actions"><a class="button" href="' . esc_url( self::url( 'notice' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'See Pro', 'nitida-images' ) . '</a> ';
		echo '<button type="button" class="button-link" data-nt-dismiss>' . esc_html__( 'Dismiss', 'nitida-images' ) . '</button></p></div>';
	}

	/**
	 * "Pro" link in the Plugins list (the "Settings" link comes from Nitida_Images_Admin).
	 *
	 * @param string[] $links Action links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( self::is_pro() || ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			return $links;
		}
		$links['nitida_images_pro'] = '<a href="' . esc_url( self::url( 'plugin_list' ) ) . '" target="_blank" rel="noopener" style="font-weight:600">' . esc_html__( 'Pro', 'nitida-images' ) . '</a>';
		return $links;
	}

	/** admin-ajax: remember a dismissal. */
	public static function ajax_dismiss() {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			wp_send_json_error( null, 403 );
		}
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		if ( ! self::dismiss( $key ) ) {
			wp_send_json_error( null, 400 );
		}
		wp_send_json_success();
	}
}
