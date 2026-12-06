<?php
/**
 * Delivery: how the WebP/AVIF sidecars reach the browser.
 *
 * Two ways, chosen automatically:
 * - rewrite: a marked block in the site root .htaccess serves photo.jpg.avif or photo.jpg.webp for photo.jpg when
 *   the browser accepts it and the original still exists; a second block in uploads/.htaccess adds the content types
 *   and the Vary header (no rewrite lines there: they would switch off the root's own rewrite rules for uploads).
 *   The blocks are only kept when a loopback self-test proves they work.
 * - picture: the front end wraps images in <picture> with <source> elements. Needs no server rules, so it also
 *   works on Nginx and behind a CDN that ignores the Accept header.
 *
 * The only HTTP request this class makes is the loopback self-test to this site's own uploads URL.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Delivery mode, .htaccess block, self-test and <picture> output.
 */
final class Nitida_Images_Delivery {

	const OPTION     = 'nitida_images_delivery';
	const LOCK       = 'nitida_images_delivery_lock';
	const LOCK_FILE  = 'nitida_images_htaccess_lock';
	const LOCK_ROOT  = 'nitida_images_root_htaccess_lock';
	const MARK_BEGIN = '# BEGIN Nitida Images';
	const VERSION    = 'nitida_images_rules_version';
	const UPGRADE    = 'nitida_images_upgrade_rules';
	const MARK_END   = '# END Nitida Images';

	/** Temporary attribute on <img> tags inside a user-authored <picture>, so wp_content_img_tag leaves them alone. */
	const SKIP_ATTR = 'data-nitida-skip';

	/** A whole <img> tag with balanced quotes. A tag that core cut at a ">" inside an attribute fails this. */
	const TAG_RE = '/^<img(?:\s++[^\s"\'<>\/=]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'=<>`]++))?+)*+\s*+\/?>$/D';

	/** One attribute inside a validated tag: name, then a double-quoted, single-quoted or bare value. */
	const ATTR_RE = '/\s([^\s"\'<>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/';

	/** @var bool Guards against a second setup() while one runs in this request. */
	private static $busy = false;

	/** @var array<string,bool> src values of images inside user-authored pictures, for the current the_content run. */
	private static $protected_srcs = array();

	/* ------------------------------------------------------------------ hooks */

	/**
	 * The delivery setting, filterable: an add-on that serves images from a CDN returns "picture", because most CDNs
	 * ignore Vary: Accept and would cache one format for everyone.
	 *
	 * @return string auto, rewrite, picture or off.
	 */
	public static function setting() {
		$s = (string) apply_filters( 'nitida_images_delivery_setting', (string) Nitida_Images_Settings::get( 'delivery' ) );
		return in_array( $s, array( 'auto', 'rewrite', 'picture', 'off' ), true ) ? $s : 'auto';
	}

	public static function register() {
		add_filter( 'sanitize_file_name', array( __CLASS__, 'filter_file_name' ), 20 );
		add_filter( 'wp_content_img_tag', array( __CLASS__, 'filter_content_img' ), 20, 3 );
		add_filter( 'wp_get_attachment_image', array( __CLASS__, 'filter_attachment_image' ), 20, 5 );
		// Core's wp_filter_content_tags runs on the_content at priority 12: mark before it, unmark after it.
		add_filter( 'the_content', array( __CLASS__, 'protect_pictures' ), 11 );
		add_filter( 'the_content', array( __CLASS__, 'release_pictures' ), 13 );
		add_action( 'nitida_images_variant_saved', array( __CLASS__, 'on_variant_saved' ), 10, 4 );
		add_action( 'update_option_' . Nitida_Images_Settings::OPTION, array( __CLASS__, 'on_settings_updated' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_refresh' ) );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( self::UPGRADE, array( __CLASS__, 'run_upgrade' ) );
	}

	/**
	 * After an update (an automatic one too) the rules of the old version may still be in place: 0.1.0 put its
	 * rewrite lines in uploads/.htaccess, which switches the site root's rewrite rules off for uploads. The first
	 * request of any kind after the update notices the new version and starts a cron event that moves them (the
	 * self-test is a loopback request: too slow for a visitor's page). The admin path in maybe_refresh() does the
	 * same for a manager. Cheap: one autoloaded option.
	 */
	public static function maybe_upgrade() {
		if ( NITIDA_IMAGES_VERSION === get_option( self::VERSION ) ) {
			return;
		}
		update_option( self::VERSION, NITIDA_IMAGES_VERSION, true );
		if ( self::needs_move( self::read_state() ) && ! wp_next_scheduled( self::UPGRADE ) ) {
			wp_schedule_single_event( time(), self::UPGRADE );
		}
	}

	/** Cron: moves rules set up by an older version (see maybe_upgrade()). */
	public static function run_upgrade() {
		if ( self::needs_move( self::read_state() ) ) {
			self::setup( true );
		}
	}

	/**
	 * Rewrite set up by 0.1.0, with the rewrite lines in uploads/.htaccess, and still wanted.
	 *
	 * @param array<string,mixed> $state State.
	 */
	private static function needs_move( array $state ) {
		return 'rewrite' === $state['active'] && 'root' !== $state['where'] && ! $state['deactivated'] && 'picture' !== self::setting() && 'off' !== self::setting();
	}

	/**
	 * An upload may not take a copy's name. "photo.jpg.avif" uploaded by an Author would be served to every visitor
	 * that accepts AVIF in place of someone else's photo.jpg. Such a name becomes "photo-jpg.avif". Runs after
	 * core's own clean-up (which trims trailing dots, so this filter and not the upload prefilter).
	 *
	 * @param mixed $name File name.
	 * @return mixed
	 */
	public static function filter_file_name( $name ) {
		return is_string( $name ) ? (string) preg_replace( '/\.(jpe?g|png)(\.(?:webp|avif))$/iD', '-$1$2', $name ) : $name;
	}

	/** The first saved sidecar sets delivery up. Later ones do nothing. */
	public static function on_variant_saved() {
		if ( ! self::read_state()['tested'] ) {
			self::setup();
		}
	}

	/**
	 * @param mixed $old Old option value.
	 * @param mixed $new New option value.
	 */
	public static function on_settings_updated( $old = null, $new = null ) {
		$was = ( is_array( $old ) && isset( $old['delivery'] ) ) ? $old['delivery'] : 'auto';
		$now = ( is_array( $new ) && isset( $new['delivery'] ) ) ? $new['delivery'] : 'auto';
		if ( $was !== $now ) {
			self::setup( true );
		}
	}

	/**
	 * Admin only, cheap: puts the rules back after the plugin was deactivated and activated again, and reacts to the
	 * first sight of a Cloudflare header (the loopback self-test never passes through Cloudflare).
	 */
	public static function maybe_refresh() {
		// admin_init also fires for anonymous admin-ajax.php and admin-post.php requests: never act for them. Anyone
		// could send a Cloudflare-looking header and flip the site to picture mode.
		if ( ! current_user_can( Nitida_Images_Settings::capability() ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$state = self::read_state();
		if ( $state['deactivated'] ) {
			self::setup( true );
			return;
		}
		// Set up by 0.1.0, with the rewrite lines in uploads/.htaccess: move them to the site root.
		if ( self::needs_move( $state ) ) {
			self::setup( true );
			return;
		}
		if ( ! $state['cf'] && self::cloudflare_header() ) {
			$state = self::save_state( array( 'cf' => true ) );
			if ( $state['tested'] && 'rewrite' === $state['active'] && 'auto' === self::setting() ) {
				self::setup( true );
			}
		}
	}

	/* ------------------------------------------------------------------ state */

	/**
	 * @return array<string,mixed> active (rewrite|picture|off), ok, error, tested, created_htaccess, plus reason
	 *                             (server|cloudflare|selftest|write|''), setting, cf, deactivated, and the effective mode.
	 */
	public static function state() {
		$state         = self::read_state();
		$state['mode'] = self::mode();
		return $state;
	}

	/** @return array<string,mixed> */
	private static function read_state() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$state = array_merge(
			array(
				'active'           => 'off',
				'ok'               => false,
				'error'            => '',
				'tested'           => 0,
				'created_htaccess' => false,
				'reason'           => '',
				'setting'          => '',
				'cf'               => false,
				'deactivated'      => false,
				'created_root'     => false,
				'where'            => '',
			),
			$saved
		);
		$state['active']           = in_array( $state['active'], array( 'rewrite', 'picture', 'off' ), true ) ? $state['active'] : 'off';
		$state['ok']               = ! empty( $state['ok'] );
		$state['error']            = is_string( $state['error'] ) ? $state['error'] : '';
		$state['tested']           = (int) $state['tested'];
		$state['created_htaccess'] = ! empty( $state['created_htaccess'] );
		$state['reason']           = is_string( $state['reason'] ) ? $state['reason'] : '';
		$state['setting']          = is_string( $state['setting'] ) ? $state['setting'] : '';
		$state['cf']               = ! empty( $state['cf'] );
		$state['deactivated']      = ! empty( $state['deactivated'] );
		$state['created_root']     = ! empty( $state['created_root'] );
		$state['where']            = 'root' === $state['where'] ? 'root' : '';
		return $state;
	}

	/**
	 * @param array<string,mixed> $patch Keys to change.
	 * @return array<string,mixed> The new state.
	 */
	private static function save_state( array $patch ) {
		$state = array_merge( self::read_state(), $patch );
		update_option( self::OPTION, $state, true );
		return $state;
	}

	/**
	 * Effective delivery mode: rewrite, picture or off. "picture" in the settings always means picture; "off" always
	 * means off; otherwise what setup() decided.
	 */
	public static function mode() {
		$setting = self::setting();
		if ( 'off' === $setting || 'picture' === $setting ) {
			return $setting;
		}
		return self::read_state()['active'];
	}

	/* ------------------------------------------------------------------ setup */

	/**
	 * Decides the delivery mode and puts the server side in place.
	 *
	 * @param bool $force Run again even when the current setting was already set up.
	 * @return array<string,mixed> The state.
	 */
	public static function setup( $force = false ) {
		$state   = self::read_state();
		$setting = self::setting();
		if ( self::$busy ) {
			return self::state();
		}
		if ( ! $force && $state['tested'] && $state['setting'] === $setting && ! $state['deactivated'] ) {
			return self::state();
		}
		if ( ! self::take_lock() ) {
			return self::state();
		}
		self::$busy = true;
		try {
			self::run_setup( $setting, $force );
		} finally {
			Nitida_Images_Queue::unlock( self::LOCK );
			self::$busy = false;
		}
		return self::state();
	}

	/**
	 * Setup lock: the queue's atomic row lock (plain SQL, past the option cache, owned by a token). A lock left by
	 * a crashed request is taken over after a minute.
	 */
	private static function take_lock() {
		return Nitida_Images_Queue::lock( self::LOCK, MINUTE_IN_SECONDS );
	}

	/**
	 * @param string $setting Delivery setting: auto, rewrite, picture or off.
	 * @param bool   $force   A forced run looks at this request's Cloudflare header afresh.
	 */
	private static function run_setup( $setting, $force ) {
		$state = self::read_state();
		$cf    = $force ? self::cloudflare_header() : ( self::cloudflare_header() || $state['cf'] );
		$patch = array(
			'setting'     => $setting,
			'tested'      => time(),
			'deactivated' => false,
			'cf'          => $cf,
			'ok'          => true,
			'error'       => '',
			'reason'      => '',
			'where'       => '',
		);

		// Without a server name (WP-CLI, a system cron running wp-cron.php) "auto" does not give up on rewrite: the
		// block is written and the self-test, a real request to the web server, decides.
		$no_htaccess = Nitida_Images_Environment::server_known() && ! Nitida_Images_Environment::reads_htaccess();
		if ( 'off' === $setting || 'picture' === $setting || ( 'auto' === $setting && ( $no_htaccess || $cf ) ) ) {
			$patch['active'] = 'off' === $setting ? 'off' : 'picture';
			if ( 'auto' === $setting ) {
				$patch['reason'] = $cf ? 'cloudflare' : 'server';
			}
			if ( ! self::strip_file() ) {
				$patch['ok']     = false;
				$patch['error']  = __( 'The Nitida Images rules could not be removed from the .htaccess files. Check the file permissions.', 'nitida-images' );
				$patch['reason'] = 'write';
			}
			self::save_state( $patch );
			return;
		}

		// Uploads served from another host (offload or CDN plugin): the self-test would be a request to a third
		// party and the rules would not be in the path of those URLs anyway.
		if ( ! self::uploads_on_site() ) {
			$patch['active'] = 'picture';
			$patch['reason'] = 'offloaded';
			if ( ! self::strip_file() ) {
				$patch['ok']    = false;
				$patch['error'] = __( 'The Nitida Images rules could not be removed from the .htaccess files. Check the file permissions.', 'nitida-images' );
			}
			self::save_state( $patch );
			return;
		}

		// Rewrite (auto on a server that reads .htaccess, or chosen by the user): write the block, then prove it works.
		$problem = self::write_rules();
		$reason  = 'write';
		if ( ! is_wp_error( $problem ) ) {
			$problem = self::self_test();
			$reason  = 'selftest';
		}
		if ( is_wp_error( $problem ) ) {
			$message = $problem->get_error_message();
			if ( ! self::strip_file() ) {
				$message .= ' ' . __( 'The rules could not be removed again; please delete the Nitida Images blocks from the .htaccess files at the site root and in uploads.', 'nitida-images' );
			}
			$patch['active'] = 'picture';
			$patch['ok']     = false;
			$patch['error']  = $message;
			$patch['reason'] = $reason;
			self::save_state( $patch );
			return;
		}
		$patch['active'] = 'rewrite';
		$patch['where']  = 'root';
		self::save_state( $patch );
	}

	/**
	 * Takes the blocks out of the .htaccess files and forgets the delivery state, so the next saved sidecar sets
	 * everything up again. Used when every sidecar was removed.
	 *
	 * @return bool True when no block is left.
	 */
	public static function remove_rules() {
		$ok = self::strip_file();
		if ( $ok ) {
			self::save_state(
				array(
					'active'           => 'off',
					'ok'               => false,
					'error'            => '',
					'tested'           => 0,
					'created_htaccess' => false,
					'created_root'     => false,
					'reason'           => '',
					'setting'          => '',
					'deactivated'      => false,
					'where'            => '',
				)
			);
		}
		return $ok;
	}

	/**
	 * Plugin deactivation: the site serves the originals again. State is kept; when the plugin is activated again
	 * and rewrite was in use, the first admin request sets it up again.
	 *
	 * Network deactivation: WordPress calls this once for the main site only, so the blocks of other sites stay.
	 * That is harmless (the copies they point to still exist and stay correct); each site's own uninstall or
	 * "restore all" removes its block.
	 *
	 * @return bool True when no block is left.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::UPGRADE );
		$ok    = self::strip_file();
		$state = self::read_state();
		if ( 'rewrite' === $state['active'] ) {
			self::save_state( array( 'deactivated' => true ) );
		}
		return $ok;
	}

	/** Is the uploads URL on this site's own host (home or site URL)? Offloaded uploads are not. */
	private static function uploads_on_site() {
		$dir  = wp_upload_dir( null, false );
		$host = ! empty( $dir['baseurl'] ) ? strtolower( (string) wp_parse_url( $dir['baseurl'], PHP_URL_HOST ) ) : '';
		if ( '' === $host ) {
			return false;
		}
		foreach ( array( home_url(), site_url() ) as $own ) {
			if ( strtolower( (string) wp_parse_url( $own, PHP_URL_HOST ) ) === $host ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Is a Cloudflare request header present on this request? Only counted for a user who manages the plugin: an
	 * Author's upload or an anonymous wp-cron hit could send it to switch the site to picture mode for good.
	 */
	private static function cloudflare_header() {
		if ( ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			return false;
		}
		return ! empty( $_SERVER['HTTP_CF_RAY'] ) || ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] );
	}

	/* ------------------------------------------------------------- rules text */

	/**
	 * The block for uploads/.htaccess, markers included, ending with a newline: the Vary header and the types only.
	 *
	 * No mod_rewrite here. In Apache a "RewriteEngine On" in a folder's .htaccess replaces the rewrite rules of the
	 * folders above it for everything below, so a rewrite block in uploads would switch off root rules such as "no
	 * PHP in uploads". The rewrite lines go into the site root (root_block()). The Vary header goes on the originals
	 * and on the copies, so a rewritten response has it too (a rewrite is an internal redirect, and the copy's name
	 * no longer ends in .jpg).
	 */
	public static function rules() {
		$lines = array(
			self::MARK_BEGIN,
			'# Content types and Vary header for the .webp/.avif copies. Managed by Nitida Images.',
			'<IfModule mod_headers.c>',
			'<FilesMatch "\.(?:jpe?g|png)(?:\.(?:webp|avif))?$">',
			'Header merge Vary Accept',
			'</FilesMatch>',
			'</IfModule>',
			'<IfModule mod_mime.c>',
			'AddType image/webp .webp',
			'AddType image/avif .avif',
			'</IfModule>',
			self::MARK_END,
		);
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Rewrite lines for the site root .htaccess. A JPEG or PNG below one of the prefixes is answered with its
	 * .avif or .webp copy when the browser accepts the type, the original exists (a deleted image stays deleted) and
	 * the copy exists. AVIF is tried first. The T flag sets the content type of the copy.
	 *
	 * @param string[] $prefixes Regex-escaped folder paths relative to the site root, each ending in "/".
	 * @param string[] $skip     Regex-escaped paths relative to the site root that are left alone.
	 * @return string[] Lines (none when there is no prefix).
	 */
	public static function rewrite_lines( array $prefixes, array $skip = array() ) {
		$prefixes = array_values( array_filter( array_map( 'strval', $prefixes ), 'strlen' ) );
		if ( ! $prefixes ) {
			return array();
		}
		$where = 1 === count( $prefixes ) ? $prefixes[0] : '(?:' . implode( '|', $prefixes ) . ')';
		$lines = array( '<IfModule mod_rewrite.c>', 'RewriteEngine On' );
		foreach ( array( 'avif', 'webp' ) as $f ) {
			$lines[] = 'RewriteCond %{HTTP_ACCEPT} image/' . $f;
			$lines[] = 'RewriteCond %{REQUEST_FILENAME} -f';
			$lines[] = 'RewriteCond %{REQUEST_FILENAME}.' . $f . ' -f';
			foreach ( $skip as $s ) {
				$lines[] = 'RewriteCond $1 !^' . $s;
			}
			$lines[] = 'RewriteRule ^(' . $where . '.+\.(?:jpe?g|png))$ $1.' . $f . ' [NC,T=image/' . $f . ',L]';
		}
		$lines[] = '</IfModule>';
		return $lines;
	}

	/**
	 * This site's block for the site root .htaccess, markers included, or '' when the uploads URL is not below the
	 * site root URL (then rewrite cannot work and picture mode takes over).
	 *
	 * On the main site of a network the per-site folders (uploads/sites/N/) are left out: each site decides for
	 * itself, in its own block.
	 */
	public static function root_block() {
		$dir    = wp_upload_dir( null, false );
		$prefix = empty( $dir['baseurl'] ) ? '' : self::served_prefix( (string) $dir['baseurl'], isset( $dir['basedir'] ) ? (string) $dir['basedir'] : '' );
		if ( '' === $prefix ) {
			return '';
		}
		$skip = array();
		if ( is_multisite() && is_main_site() ) {
			$skip[] = preg_quote( $prefix, '#' ) . 'sites/[0-9]+/';
		}
		list( $begin, $end ) = self::root_markers();
		$lines = array_merge(
			array( $begin, '# Serve the .webp/.avif copy of a JPEG or PNG in uploads when the browser accepts it. Managed by Nitida Images.' ),
			self::rewrite_lines( array( preg_quote( $prefix, '#' ) ), $skip ),
			array( $end )
		);
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Markers of this site's block in the site root .htaccess. A network shares one file, so every site but the main
	 * one gets its own pair ("# BEGIN Nitida Images (site 3)"): a marker must be a whole line, so the pairs never
	 * match each other.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function root_markers() {
		$suffix = ( is_multisite() && ! is_main_site() ) ? ' (site ' . (int) get_current_blog_id() . ')' : '';
		return array( self::MARK_BEGIN . $suffix, self::MARK_END . $suffix );
	}

	/** URL of the site root: the network's on a multisite (all sites share its .htaccess). */
	private static function root_url() {
		return is_multisite() ? network_home_url( '/' ) : home_url( '/' );
	}

	/** Path part of a URL with a trailing slash ("/" for none). */
	private static function url_path( $url ) {
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		return '/' . ltrim( trailingslashit( $path ), '/' );
	}

	/**
	 * Path of a URL relative to the site root URL, ending in "/" (for example "wp-content/uploads/"), or '' when it
	 * is not below the site root or holds anything but plain path characters (it goes into a regex).
	 *
	 * @param string $url Folder URL.
	 */
	public static function relative_url_path( $url ) {
		$path = self::url_path( $url );
		$home = self::url_path( self::root_url() );
		if ( 0 !== strpos( $path, $home ) ) {
			return '';
		}
		$rel = (string) substr( $path, strlen( $home ) );
		if ( '' === $rel || ! preg_match( '#^(?:[A-Za-z0-9_~-][A-Za-z0-9_.~-]*/)+$#D', $rel ) ) {
			return '';
		}
		foreach ( explode( '/', rtrim( $rel, '/' ) ) as $segment ) {
			if ( '..' === $segment ) {
				return '';
			}
		}
		return $rel;
	}

	/**
	 * Prefix of a folder for the root rules: its URL path relative to the site root, or its file path when the URL
	 * path only adds a leading part. That is a site of a subfolder network: its uploads URL is
	 * "site2/wp-content/uploads/sites/2/", the files are in "wp-content/uploads/sites/2/". WordPress's own rule
	 * rewrites the first to the second and Apache runs the root rules again on the result, where a rule on the file
	 * path matches and finds the files (a rule on the URL path never would). '' when it cannot be served.
	 *
	 * @param string $url Folder URL.
	 * @param string $dir Folder path.
	 */
	public static function served_prefix( $url, $dir ) {
		$rel  = self::relative_url_path( $url );
		$root = '' === $rel ? '' : self::root_dir();
		$real = ( '' === $root || '' === (string) $dir ) ? false : realpath( (string) $dir );
		if ( false === $real ) {
			return $rel;
		}
		$real = trailingslashit( wp_normalize_path( $real ) );
		if ( 0 !== strpos( $real, $root ) ) {
			return $rel;
		}
		$fs = (string) substr( $real, strlen( $root ) );
		if ( '' === $fs || $fs === $rel || strlen( $rel ) <= strlen( $fs ) || substr( $rel, -strlen( $fs ) ) !== $fs ) {
			return $rel;
		}
		if ( ! preg_match( '#^(?:[A-Za-z0-9_~-][A-Za-z0-9_.~-]*/)+$#D', $fs ) || in_array( '..', explode( '/', rtrim( $fs, '/' ) ), true ) ) {
			return $rel;
		}
		return $fs;
	}

	/**
	 * Real folder of the site root .htaccess (the one WordPress writes its own rules to), with a trailing slash, or ''.
	 * WordPress in a subfolder of the site root (site URL /wp/, home URL /) has it one level up from ABSPATH.
	 */
	public static function root_dir() {
		$abs = realpath( ABSPATH );
		if ( false === $abs ) {
			return '';
		}
		$abs  = trailingslashit( wp_normalize_path( $abs ) );
		$home = self::url_path( self::root_url() );
		$site = self::url_path( is_multisite() ? network_site_url( '/' ) : site_url( '/' ) );
		if ( $home === $site ) {
			$dir = $abs;
		} elseif ( 0 === strpos( $site, $home ) ) {
			$sub = (string) substr( $site, strlen( $home ) );
			if ( '/' . $sub !== substr( $abs, -strlen( $sub ) - 1 ) ) {
				return '';
			}
			$dir = (string) substr( $abs, 0, -strlen( $sub ) );
		} else {
			return '';
		}
		/**
		 * Folder of the site root .htaccess that holds the rewrite rules.
		 *
		 * @param string $dir Real path with a trailing slash.
		 */
		$dir  = (string) apply_filters( 'nitida_images_root_dir', $dir );
		$real = '' === $dir ? false : realpath( $dir );
		return $real && is_dir( $real ) ? trailingslashit( wp_normalize_path( $real ) ) : '';
	}

	/**
	 * Nginx configuration for the same job. Shown on the admin screen; nothing here is written to disk.
	 *
	 * @return string
	 */
	public static function nginx_snippet() {
		$dir  = wp_upload_dir( null, false );
		$path = ! empty( $dir['baseurl'] ) ? (string) wp_parse_url( $dir['baseurl'], PHP_URL_PATH ) : '';
		$path = untrailingslashit( $path );
		// Only plain path characters go into the regex; anything unusual falls back to the WordPress default.
		if ( '' === $path || ! preg_match( '#^/[A-Za-z0-9/_.~-]+$#', $path ) ) {
			$path = '/wp-content/uploads';
		}
		$regex = str_replace( '.', '\.', $path );

		return implode(
			"\n",
			array(
				'# Nitida Images: serve the .webp or .avif copy next to a JPEG or PNG when the browser accepts it.',
				'# 1. Put the two map blocks in the http { } context (for example a file in conf.d).',
				'map $http_accept $nitida_avif {',
				'	default        ".nitida-none";',
				'	"~*image/avif" ".avif";',
				'}',
				'map $http_accept $nitida_webp {',
				'	default        ".nitida-none";',
				'	"~*image/webp" ".webp";',
				'}',
				'',
				'# 2. Put the location in your server { } block, before the generic static files rules.',
				'location ~* ^' . $regex . '/.+\.(?:jpe?g|png)$ {',
				'	# A deleted image stays deleted: its copies are never served on their own.',
				'	if (!-f $request_filename) { return 404; }',
				'	add_header Vary Accept;',
				'	# add_header in a location replaces the ones set at server level: repeat yours here if you have any.',
				'	types {',
				'		image/jpeg jpg jpeg;',
				'		image/png  png;',
				'		image/webp webp;',
				'		image/avif avif;',
				'	}',
				'	try_files $uri$nitida_avif $uri$nitida_webp $uri =404;',
				'}',
				'',
			)
		);
	}

	/* ---------------------------------------------------- block text helpers */

	/**
	 * Adds a block to .htaccess content. It goes first so that removing it gives back the original bytes exactly,
	 * whether or not the original ended with a newline. An existing block is replaced where it is.
	 *
	 * @param string      $content Current file content.
	 * @param string|null $block   Block text (default: the uploads block).
	 * @param string|null $begin   BEGIN marker (default: ours).
	 * @param string|null $end     END marker.
	 * @return string
	 */
	public static function insert_block( $content, $block = null, $begin = null, $end = null ) {
		$content = (string) $content;
		$block   = null === $block ? self::rules() : (string) $block;
		$found   = self::find_block( $content, 0, $begin, $end );
		if ( ! $found ) {
			return $block . $content;
		}
		return substr( $content, 0, $found[0] ) . $block . self::strip_block( substr( $content, $found[1] ), $begin, $end );
	}

	/**
	 * Removes every block with these markers (whole lines, markers included). Everything else stays byte for byte.
	 *
	 * @param string      $content Current file content.
	 * @param string|null $begin   BEGIN marker (default: ours).
	 * @param string|null $end     END marker.
	 * @return string
	 */
	public static function strip_block( $content, $begin = null, $end = null ) {
		$content = (string) $content;
		$out     = '';
		$pos     = 0;
		while ( $pos < strlen( $content ) ) {
			$found = self::find_block( $content, $pos, $begin, $end );
			if ( ! $found ) {
				break;
			}
			$out .= substr( $content, $pos, $found[0] - $pos );
			$pos  = $found[1];
		}
		return $out . substr( $content, $pos );
	}

	/**
	 * Does the content hold a complete block?
	 *
	 * @param string      $content File content.
	 * @param string|null $begin   BEGIN marker (default: ours).
	 * @param string|null $end     END marker.
	 */
	public static function has_block( $content, $begin = null, $end = null ) {
		return (bool) self::find_block( (string) $content, 0, $begin, $end );
	}

	/**
	 * Finds the first complete block at or after an offset. Both markers must be whole lines; a BEGIN without an END
	 * is not touched, so a damaged file never loses the rest of its content.
	 *
	 * @param string      $content File content.
	 * @param int         $from    Offset to start at.
	 * @param string|null $begin   BEGIN marker (default: ours).
	 * @param string|null $end     END marker.
	 * @return array{0:int,1:int}|null Start of the BEGIN line and the offset after the END line.
	 */
	private static function find_block( $content, $from, $begin = null, $end = null ) {
		$begin = null === $begin ? self::MARK_BEGIN : (string) $begin;
		$end   = null === $end ? self::MARK_END : (string) $end;
		$pos   = $from;
		while ( false !== ( $start = strpos( $content, $begin, $pos ) ) ) {
			$pos = $start + 1;
			if ( ! self::is_marker_line( $content, $start, strlen( $begin ) ) ) {
				continue;
			}
			$scan = $start + strlen( $begin );
			while ( false !== ( $stop = strpos( $content, $end, $scan ) ) ) {
				$scan = $stop + 1;
				if ( ! self::is_marker_line( $content, $stop, strlen( $end ) ) ) {
					continue;
				}
				$newline = strpos( $content, "\n", $stop );
				return array( $start, false === $newline ? strlen( $content ) : $newline + 1 );
			}
			return null;
		}
		return null;
	}

	/** Is the text at $at a whole line (start of file or after a newline, and followed by a line end)? */
	private static function is_marker_line( $content, $at, $len ) {
		if ( $at > 0 && "\n" !== $content[ $at - 1 ] ) {
			return false;
		}
		$next = substr( $content, $at + $len, 1 );
		return '' === $next || "\n" === $next || "\r" === $next;
	}

	/* -------------------------------------------------------------- the files */

	/** Absolute path of uploads/.htaccess, or '' when uploads cannot be resolved. */
	private static function htaccess_path() {
		$base = Nitida_Images_Variants::base_dir();
		return '' === $base ? '' : $base . '.htaccess';
	}

	/**
	 * Writes this site's rewrite block into the site root .htaccess and the types block into uploads/.htaccess
	 * (creating the files when needed).
	 *
	 * @return true|WP_Error
	 */
	private static function write_rules() {
		return self::locked( self::LOCK_FILE, array( __CLASS__, 'write_rules_unlocked' ) );
	}

	/** @return true|WP_Error */
	private static function write_rules_unlocked() {
		$block = self::root_block();
		if ( '' === $block ) {
			return new WP_Error( 'nt_root', __( 'The .htaccess file at the site root cannot be used for the uploads folder.', 'nitida-images' ) );
		}
		list( $begin, $end ) = self::root_markers();
		$root = self::put_root_block( $block, $begin, $end, self::read_state()['created_root'] );
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		self::save_state( array( 'created_root' => $root['created'] ) );

		$path = self::htaccess_path();
		if ( '' === $path || ! Nitida_Images_Variants::is_safe_path( $path ) ) {
			return new WP_Error( 'nt_path', __( 'The uploads .htaccess file cannot be used: the path is not allowed.', 'nitida-images' ) );
		}
		$exists   = file_exists( $path );
		$existing = '';
		if ( $exists ) {
			$existing = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			if ( ! is_string( $existing ) ) {
				return new WP_Error( 'nt_read', __( 'The uploads .htaccess file could not be read.', 'nitida-images' ) );
			}
		}
		// Replaces the block of 0.1.0, which held the rewrite lines too, where it is.
		$new = self::insert_block( $existing );
		if ( ! $exists || $new !== $existing ) {
			$written = self::put_file( $path, $new );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
		}
		// We own the file when we made it, and keep owning it while only our block is in it.
		$created = ! $exists || ( self::read_state()['created_htaccess'] && self::has_block( $existing ) );
		self::save_state( array( 'created_htaccess' => $created ) );
		return true;
	}

	/**
	 * Takes our blocks out of the site root .htaccess and uploads/.htaccess. A file we created that holds nothing
	 * else is deleted; any other file gets its original bytes back.
	 *
	 * @return bool True when no block is left in either file.
	 */
	private static function strip_file() {
		return (bool) self::locked( self::LOCK_FILE, array( __CLASS__, 'strip_file_unlocked' ) );
	}

	/** @return bool */
	private static function strip_file_unlocked() {
		list( $begin, $end ) = self::root_markers();
		$root_ok = self::strip_root_block( $begin, $end, self::read_state()['created_root'] );
		if ( $root_ok ) {
			self::save_state( array( 'created_root' => false ) );
		}
		return self::strip_uploads_file() && $root_ok;
	}

	/** @return bool True when uploads/.htaccess holds no block of ours. */
	private static function strip_uploads_file() {
		$path = self::htaccess_path();
		if ( '' === $path ) {
			return true;
		}
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return true;
		}
		$old = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		if ( ! is_string( $old ) ) {
			return false;
		}
		if ( ! self::has_block( $old ) ) {
			return true;
		}
		if ( ! Nitida_Images_Variants::is_safe_path( $path ) ) {
			return false;
		}
		$new = self::strip_block( $old );
		if ( '' === trim( $new ) && self::read_state()['created_htaccess'] ) {
			wp_delete_file( $path );
			$ok = ! file_exists( $path );
		} else {
			$ok = ! is_wp_error( self::put_file( $path, $new ) );
		}
		if ( $ok ) {
			self::save_state( array( 'created_htaccess' => false ) );
		}
		return $ok;
	}

	/* --------------------------------------------------- the site root file */

	/** Absolute path of the site root .htaccess, or ''. */
	public static function root_htaccess() {
		$dir = self::root_dir();
		return '' === $dir ? '' : $dir . '.htaccess';
	}

	/**
	 * May we write this path in the site root? Only ".htaccess" itself and our temp file of it ("..htaccess.<8>.tmp"), directly in
	 * the root folder, never through a symbolic link and never onto a folder.
	 *
	 * @param string $path Absolute path.
	 */
	private static function root_path_ok( $path ) {
		$dir  = self::root_dir();
		$path = wp_normalize_path( (string) $path );
		if ( '' === $dir || false !== strpos( $path, "\0" ) || trailingslashit( dirname( $path ) ) !== $dir ) {
			return false;
		}
		$name = wp_basename( $path );
		if ( '.htaccess' !== $name && ! preg_match( '/^\.\.htaccess\.[a-z0-9]{8}\.tmp$/D', $name ) ) {
			return false;
		}
		return ! is_link( $path ) && ! is_dir( $path );
	}

	/**
	 * Puts a marked block first in the site root .htaccess (an existing block with the same markers is replaced
	 * where it is). Shared with Nitida Images Pro, which keeps its own markers and its own "created" flag.
	 *
	 * @param string $block       Block text, markers included, ending with a newline.
	 * @param string $begin       BEGIN marker.
	 * @param string $end         END marker.
	 * @param bool   $was_created The caller created the file earlier.
	 * @return array{created:bool}|WP_Error created: the file holds only what we put there and may be deleted later.
	 */
	public static function put_root_block( $block, $begin, $end, $was_created = false ) {
		return self::locked(
			self::LOCK_ROOT,
			static function () use ( $block, $begin, $end, $was_created ) {
				$path = self::root_htaccess();
				if ( '' === $path || ! self::root_path_ok( $path ) ) {
					return new WP_Error( 'nt_root', __( 'The .htaccess file at the site root cannot be used for the uploads folder.', 'nitida-images' ) );
				}
				$exists   = file_exists( $path );
				$existing = '';
				if ( $exists ) {
					$existing = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
					if ( ! is_string( $existing ) ) {
						return new WP_Error( 'nt_read', __( 'The .htaccess file at the site root could not be read.', 'nitida-images' ) );
					}
				}
				$new = self::insert_block( $existing, (string) $block, $begin, $end );
				if ( ! $exists || $new !== $existing ) {
					$written = self::put_file( $path, $new, true );
					if ( is_wp_error( $written ) ) {
						return $written;
					}
				}
				return array( 'created' => ! $exists || ( $was_created && self::has_block( $existing, $begin, $end ) && '' === trim( self::strip_block( $existing, $begin, $end ) ) ) );
			},
			true
		);
	}

	/**
	 * Takes a marked block out of the site root .htaccess. A file we created that holds nothing else is deleted.
	 *
	 * @param string $begin   BEGIN marker.
	 * @param string $end     END marker.
	 * @param bool   $created The caller created the file.
	 * @return bool True when no such block is left.
	 */
	public static function strip_root_block( $begin, $end, $created = false ) {
		return (bool) self::locked(
			self::LOCK_ROOT,
			static function () use ( $begin, $end, $created ) {
				$path = self::root_htaccess();
				if ( '' === $path || ( ! file_exists( $path ) && ! is_link( $path ) ) ) {
					return true;
				}
				$old = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
				if ( ! is_string( $old ) ) {
					return false;
				}
				if ( ! self::has_block( $old, $begin, $end ) ) {
					return true;
				}
				if ( ! self::root_path_ok( $path ) ) {
					return false;
				}
				$new = self::strip_block( $old, $begin, $end );
				if ( '' === trim( $new ) && $created ) {
					wp_delete_file( $path );
					return ! file_exists( $path );
				}
				return ! is_wp_error( self::put_file( $path, $new, true ) );
			},
			true
		);
	}

	/** Does the site root .htaccess hold a block with these markers? */
	public static function root_has_block( $begin, $end ) {
		$path = self::root_htaccess();
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return false;
		}
		$text = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		return is_string( $text ) && self::has_block( $text, $begin, $end );
	}

	/* --------------------------------------------------------------- writing */

	/**
	 * Runs a .htaccess read-modify-write under a lock, so two requests cannot lose each other's change. The lock
	 * is a row in the options table (atomic, and nothing in the shared temp folder). Waits up to 5 s; then it runs
	 * anyway, because the write itself is atomic. Without the queue class (a caller that loaded only part of the
	 * plugin) it runs without the lock for the same reason.
	 *
	 * @param string   $name    Lock name.
	 * @param callable $fn      Work to do.
	 * @param bool     $network One lock for the whole network: the site root .htaccess is shared by every site.
	 * @return mixed What the callable returns.
	 */
	private static function locked( $name, $fn, $network = false ) {
		$held = false;
		if ( class_exists( 'Nitida_Images_Queue' ) ) {
			for ( $i = 0; $i < 50 && ! $held; $i++ ) {
				$held = Nitida_Images_Queue::lock( $name, 30, $network );
				if ( ! $held ) {
					usleep( 100000 );
				}
			}
		}
		try {
			return call_user_func( $fn );
		} finally {
			if ( $held ) {
				Nitida_Images_Queue::unlock( $name, $network );
			}
		}
	}

	/**
	 * Writes a file: temporary file next to it, then rename. Keeps the permissions of a file that is replaced.
	 *
	 * @param string $dest  Absolute path (inside uploads, or the site root .htaccess).
	 * @param string $bytes Content.
	 * @param bool   $root  The site root .htaccess.
	 * @return true|WP_Error
	 */
	private static function put_file( $dest, $bytes, $root = false ) {
		$tmp = dirname( $dest ) . '/.' . wp_basename( $dest ) . '.' . strtolower( wp_generate_password( 8, false, false ) ) . '.tmp';
		$ok  = $root ? self::root_path_ok( $dest ) && self::root_path_ok( $tmp ) && ! file_exists( $tmp ) : Nitida_Images_Variants::is_safe_path( $dest ) && Nitida_Images_Variants::is_safe_path( $tmp );
		if ( ! $ok ) {
			return new WP_Error( 'nt_path', __( 'The target path is not allowed.', 'nitida-images' ) );
		}
		$bytes = (string) $bytes;
		$n     = @file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- checked path, then rename.
		if ( strlen( $bytes ) !== $n ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'nt_write', __( 'The file could not be written. Check the free disk space and folder permissions.', 'nitida-images' ) );
		}
		$mode = file_exists( $dest ) ? @fileperms( $dest ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $mode ) {
			$stat = @stat( dirname( $dest ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$mode = $stat ? ( $stat['mode'] & 0000666 ) : 0644;
		}
		@chmod( $tmp, $mode & 0000777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- same rule as core uploads.
		if ( ! @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
			wp_delete_file( $tmp );
			return new WP_Error( 'nt_write', __( 'The file could not be saved. Check the folder permissions.', 'nitida-images' ) );
		}
		return true;
	}

	/* -------------------------------------------------------------- self-test */

	/**
	 * Proves the rewrite works: copies a tiny JPEG and its WebP sidecar into uploads under a random name, asks for
	 * the JPEG with "Accept: image/webp" (expects the WebP) and without it (expects the JPEG), then removes the
	 * pair. The only request is to this site's own uploads URL.
	 *
	 * @return true|WP_Error
	 */
	public static function self_test() {
		$base = Nitida_Images_Variants::base_dir();
		$dir  = wp_upload_dir( null, false );
		if ( '' === $base || empty( $dir['baseurl'] ) ) {
			return new WP_Error( 'nt_selftest', __( 'The uploads folder could not be found.', 'nitida-images' ) );
		}
		if ( ! self::uploads_on_site() ) {
			return new WP_Error( 'nt_selftest', __( 'The uploads folder is served from another host, so it cannot be tested from here.', 'nitida-images' ) );
		}
		$jpeg = file_get_contents( NITIDA_IMAGES_DIR . 'assets/test/nt-test.jpg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own file.
		$webp = file_get_contents( NITIDA_IMAGES_DIR . 'assets/test/nt-test.jpg.webp' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own file.
		if ( ! is_string( $jpeg ) || ! is_string( $webp ) ) {
			return new WP_Error( 'nt_selftest', __( 'The test images of the plugin are missing.', 'nitida-images' ) );
		}

		$name   = 'nt-selftest-' . strtolower( wp_generate_password( 10, false, false ) ) . '.jpg';
		$path   = $base . $name;
		$url    = trailingslashit( $dir['baseurl'] ) . $name;
		$result = true;
		try {
			$result = self::put_file( $path, $jpeg );
			if ( true === $result ) {
				$result = Nitida_Images_Variants::write_atomic( $path . '.webp', $webp );
			}
			if ( true === $result ) {
				$result = self::probe( $url, 'image/webp', 'RIFF', 'image/webp' );
			}
			if ( true === $result ) {
				$result = self::probe( $url, '', "\xFF\xD8", 'image/jpeg' );
			}
		} finally {
			Nitida_Images_Variants::delete( $path . '.webp' );
			if ( file_exists( $path ) && Nitida_Images_Variants::is_safe_path( $path ) ) {
				wp_delete_file( $path );
			}
		}
		return $result;
	}

	/**
	 * One loopback request and its checks.
	 *
	 * @param string $url    Test image URL.
	 * @param string $accept Accept header to send ('' = none).
	 * @param string $magic  First bytes the body must have.
	 * @param string $type   Content type the response must have.
	 * @return true|WP_Error
	 */
	private static function probe( $url, $accept, $magic, $type ) {
		$args = array(
			'timeout'     => 10,
			'redirection' => 0, // A redirect could lead off the site; picture mode is the safe answer then.
			'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, same as core loopback requests.
		);
		if ( '' !== $accept ) {
			$args['headers'] = array( 'Accept' => $accept );
		}
		$res = wp_remote_get( $url, $args );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message from the HTTP request. */
			return new WP_Error( 'nt_selftest', sprintf( __( 'The test request to the uploads folder failed: %s', 'nitida-images' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'nt_selftest', sprintf( __( 'The test image answered with HTTP %d.', 'nitida-images' ), $code ) );
		}
		$got = wp_remote_retrieve_header( $res, 'content-type' );
		$got = is_array( $got ) ? (string) reset( $got ) : (string) $got;
		$got = strtolower( trim( (string) strtok( $got, ';' ) ) );
		if ( $type !== $got || 0 !== strpos( (string) wp_remote_retrieve_body( $res ), $magic ) ) {
			return new WP_Error(
				'nt_selftest',
				sprintf(
					/* translators: 1: expected content type, 2: content type the server sent. */
					__( 'Expected %1$s from the uploads folder but the server sent %2$s. The rewrite rules do not take effect here.', 'nitida-images' ),
					$type,
					'' === $got ? '-' : substr( sanitize_text_field( $got ), 0, 60 )
				)
			);
		}
		return true;
	}

	/* ------------------------------------------------------- picture delivery */

	/** Should this request skip picture output (admin screens, feeds)? */
	private static function skip_request() {
		// Picture markup is for pages a visitor sees. Admin screens, REST (the block editor), WP-CLI and cron may
		// save what wp_get_attachment_image() returns into a post; a stored <picture> would outlive a restore.
		$skip = is_admin()
			|| ( function_exists( 'is_feed' ) && is_feed() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() );
		/**
		 * Leave this request without picture markup?
		 *
		 * @param bool $skip True for admin, feeds, REST, WP-CLI and cron.
		 */
		return (bool) apply_filters( 'nitida_images_picture_skip', $skip );
	}

	/**
	 * Marks every <img> inside a user-authored <picture> before core looks at the content. Core's
	 * wp_filter_content_tags sees <img> tags one by one, without their surroundings, and would wrap these again.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function protect_pictures( $content ) {
		if ( ! is_string( $content ) || false === stripos( $content, '<picture' ) || 'picture' !== self::mode() ) {
			return $content;
		}
		$out = '';
		$pos = 0;
		while ( false !== ( $open = stripos( $content, '<picture', $pos ) ) ) {
			$close   = stripos( $content, '</picture', $open );
			$end     = false === $close ? strlen( $content ) : $close;
			$segment = substr( $content, $open, $end - $open );
			// Second line of defence: core adds attributes right after "<img" and other code may rewrite the tag, so
			// the mark can end up elsewhere or be lost. The src is remembered too, and filter_content_img skips it.
			if ( preg_match_all( '/<img(?=\s)[^>]*>/i', $segment, $tags ) ) {
				foreach ( $tags[0] as $tag ) {
					$src = self::src_of( $tag );
					if ( '' !== $src ) {
						self::$protected_srcs[ $src ] = true;
					}
				}
			}
			$out .= substr( $content, $pos, $open - $pos );
			$out .= preg_replace( '/(<img)(?=\s)/i', '$1 ' . self::SKIP_ATTR, $segment );
			$pos  = $end;
		}
		return $out . substr( $content, $pos );
	}

	/** src attribute of an <img> tag, entity-decoded, or ''. Tolerant: also works on a tag we would not rewrite. */
	private static function src_of( $tag ) {
		if ( ! preg_match( '/\ssrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s">]+))/i', $tag, $m ) ) {
			return '';
		}
		$raw = isset( $m[3] ) ? $m[3] : ( isset( $m[2] ) && '' !== $m[2] ? $m[2] : $m[1] );
		return html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** Removes our mark from every <img> in the string, wherever in the tag it sits. */
	private static function unmark( $html ) {
		return preg_replace( '/(<img\b[^>]*?)\s' . preg_quote( self::SKIP_ATTR, '/' ) . '(?=[\s>\/])/i', '$1', $html );
	}

	/**
	 * Takes the marks off again (after core's pass). Runs in every mode, so a mark can never stay in the output.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function release_pictures( $content ) {
		self::$protected_srcs = array();
		if ( ! is_string( $content ) || false === strpos( $content, self::SKIP_ATTR ) ) {
			return $content;
		}
		return self::unmark( $content );
	}

	/**
	 * Filter for wp_content_img_tag.
	 *
	 * @param string $image         The <img> tag.
	 * @param string $context       Filter context; only the_content is handled.
	 * @param int    $attachment_id Attachment ID from the wp-image-N class, 0 when unknown.
	 * @return string
	 */
	public static function filter_content_img( $image, $context = '', $attachment_id = 0 ) {
		if ( ! is_string( $image ) ) {
			return $image;
		}
		if ( false !== strpos( $image, self::SKIP_ATTR ) ) {
			return self::unmark( $image ); // Inside a user's picture: leave it, but never let the mark reach the output.
		}
		if ( (int) $attachment_id <= 0 || ( self::$protected_srcs && isset( self::$protected_srcs[ self::src_of( $image ) ] ) ) ) {
			return $image; // Same src as an image inside a user's picture (the mark may have been lost): skip, never nest.
		}
		$contexts = (array) apply_filters( 'nitida_images_picture_contexts', array( 'the_content' ) );
		if ( ! in_array( $context, $contexts, true ) ) {
			return $image;
		}
		return self::picture( $image, (int) $attachment_id );
	}

	/**
	 * Filter for wp_get_attachment_image (theme images, featured images).
	 *
	 * @param string $html          The <img> tag.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public static function filter_attachment_image( $html, $attachment_id = 0 ) {
		if ( ! is_string( $html ) || (int) $attachment_id <= 0 ) {
			return $html;
		}
		return self::picture( $html, (int) $attachment_id );
	}

	/**
	 * Wraps an <img> in <picture> with an AVIF and a WebP <source>, using only sidecars the attachment record lists
	 * as done. The record is the source of truth: the front end never touches the disk. The <img> is appended as it
	 * came, byte for byte. Returns the input unchanged when nothing applies.
	 *
	 * Trade-off: a file_exists() per candidate on every page view would cost far more than it saves, so a record that
	 * says "done" is trusted. If someone deletes a sidecar by hand, that <source> gives a 404 and the browser does
	 * not fall back to the <img> for it, until the image is converted again or restored.
	 *
	 * @param string $img           One <img> tag.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public static function picture( $img, $attachment_id ) {
		if ( 0 !== strpos( $img, '<img' ) || 'picture' !== self::mode() || self::skip_request() ) {
			return $img;
		}
		$meta = Nitida_Images_Variants::get_meta( $attachment_id );
		if ( empty( $meta['sizes'] ) || ! preg_match( self::TAG_RE, $img ) ) {
			return $img;
		}
		$attrs = self::parse_attributes( $img );
		if ( empty( $attrs['src'] ) ) {
			return $img;
		}
		$files = self::file_sizes( $attachment_id );
		if ( ! $files ) {
			return $img;
		}
		$candidates = isset( $attrs['srcset'] ) ? self::parse_srcset( $attrs['srcset'] ) : array();
		$sizes_attr = isset( $attrs['sizes'] ) ? trim( $attrs['sizes'] ) : '';

		$sources = '';
		foreach ( array( 'avif', 'webp' ) as $format ) {
			$sources .= self::source( $format, $attachment_id, $meta, $files, $attrs['src'], $candidates, $sizes_attr );
		}
		if ( '' === $sources ) {
			return $img;
		}
		$html = '<picture>' . $sources . $img . '</picture>';
		return (string) apply_filters( 'nitida_images_picture_html', $html, $img, $attachment_id );
	}

	/**
	 * One <source> element, or '' when the src itself has no sidecar of this format.
	 *
	 * @param string                       $format     avif or webp.
	 * @param int                          $id         Attachment ID.
	 * @param array                        $meta       Attachment record.
	 * @param array<string,string>         $files      File name => size name.
	 * @param string                       $src        Decoded src attribute.
	 * @param array<int,array{0:string,1:string}> $candidates Decoded srcset candidates (url, descriptor).
	 * @param string                       $sizes_attr Decoded sizes attribute.
	 */
	private static function source( $format, $id, array $meta, array $files, $src, array $candidates, $sizes_attr ) {
		if ( ! self::has_sidecar( $id, $meta, $files, $src, $format ) ) {
			return '';
		}
		$parts    = array();
		$has_wide = false;
		foreach ( $candidates as $c ) {
			if ( self::has_sidecar( $id, $meta, $files, $c[0], $format ) ) {
				$parts[]  = trim( self::sidecar_url( $c[0], $format ) . ' ' . $c[1] );
				$has_wide = $has_wide || 'w' === substr( $c[1], -1 );
			}
		}
		if ( ! $parts ) {
			$parts[] = self::sidecar_url( $src, $format );
		}
		$out = '<source type="' . esc_attr( 'image/' . $format ) . '" srcset="' . esc_attr( implode( ', ', $parts ) ) . '"';
		if ( $has_wide && '' !== $sizes_attr ) {
			$out .= ' sizes="' . esc_attr( $sizes_attr ) . '"';
		}
		return $out . '>';
	}

	/** Does the record list a done sidecar of this format for the file behind this URL? */
	private static function has_sidecar( $id, array $meta, array $files, $url, $format ) {
		$key = self::file_key( $url );
		return isset( $files[ $key ] ) && Nitida_Images_Variants::has( $id, $files[ $key ], $format, $meta );
	}

	/** photo.jpg?x=1 + webp -> photo.jpg.webp?x=1 */
	private static function sidecar_url( $url, $format ) {
		preg_match( '/^([^?#]*)(.*)$/s', $url, $m );
		/**
		 * URL of a sidecar in picture mode (for example to point it at a CDN).
		 *
		 * @param string $sidecar Sidecar URL.
		 * @param string $url     Original image URL.
		 * @param string $format  webp or avif.
		 */
		return (string) apply_filters( 'nitida_images_sidecar_url', $m[1] . '.' . $format . $m[2], $url, $format );
	}

	/** Decoded file name of a URL, without query or fragment. */
	private static function file_key( $url ) {
		$parts = preg_split( '/[?#]/', (string) $url, 2 );
		return rawurldecode( wp_basename( $parts[0] ) );
	}

	/**
	 * File name => size name for an attachment, from its metadata (no disk access). A file shared by several sizes
	 * belongs to the first one, which is the name the converter records it under.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,string>
	 */
	private static function file_sizes( $id ) {
		$meta = wp_get_attachment_metadata( $id );
		$url  = wp_get_attachment_url( $id );
		if ( ! is_array( $meta ) || ! $url ) {
			return array();
		}
		$map = array( self::file_key( $url ) => 'full' );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $name => $s ) {
				if ( is_array( $s ) && ! empty( $s['file'] ) && is_string( $s['file'] ) && ! isset( $map[ $s['file'] ] ) ) {
					$map[ $s['file'] ] = (string) $name;
				}
			}
		}
		return $map;
	}

	/**
	 * src, srcset and sizes of a validated <img> tag, entity-decoded. The first occurrence of an attribute wins.
	 *
	 * @param string $tag A tag that passed TAG_RE.
	 * @return array<string,string>
	 */
	private static function parse_attributes( $tag ) {
		$out = array();
		if ( ! preg_match_all( self::ATTR_RE, substr( $tag, 4 ), $found, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $found as $f ) {
			$name = strtolower( $f[1] );
			if ( isset( $out[ $name ] ) || ! in_array( $name, array( 'src', 'srcset', 'sizes' ), true ) ) {
				continue;
			}
			$raw           = isset( $f[4] ) ? $f[4] : ( isset( $f[3] ) ? $f[3] : ( isset( $f[2] ) ? $f[2] : '' ) );
			$out[ $name ]  = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $out;
	}

	/**
	 * Splits a srcset into url and descriptor pairs. A candidate with a descriptor we do not know is dropped.
	 *
	 * @param string $srcset Decoded srcset.
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function parse_srcset( $srcset ) {
		$out = array();
		$len = strlen( $srcset );
		$i   = 0;
		while ( $i < $len ) {
			$i += strspn( $srcset, " \t\r\n\f,", $i );
			if ( $i >= $len ) {
				break;
			}
			$n    = strcspn( $srcset, " \t\r\n\f", $i );
			$url  = substr( $srcset, $i, $n );
			$i   += $n;
			$desc = '';
			if ( ',' === substr( $url, -1 ) ) {
				$url = rtrim( $url, ',' );
			} else {
				$n    = strcspn( $srcset, ',', $i );
				$desc = trim( substr( $srcset, $i, $n ) );
				$i   += $n;
			}
			if ( '' !== $url && ( '' === $desc || preg_match( '/^\d+(?:\.\d+)?[wx]$/', $desc ) ) ) {
				$out[] = array( $url, $desc );
			}
		}
		return $out;
	}
}
