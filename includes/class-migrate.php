<?php
/**
 * Migration assistant: keeps the WebP/AVIF files other image plugins already made instead of converting again.
 *
 * - A file at our own path (photo.jpg.webp) is adopted with Variants::adopt(): not written, not moved.
 * - A file somewhere else (a mirror folder, or photo.webp) is read and saved as our own sidecar with
 *   Variants::accept( ..., 'migrated' ). The other plugin's file stays where it is.
 * - Nothing of another plugin is ever deleted, moved or changed: not its files, backups, options or rules.
 *
 * Work is done in batches with a time budget. The cursor and counters of the scan and of the run live in the option
 * "nitida_images_migrate", so a closed tab continues where it stopped. The scan is read only.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates the sources, the REST routes and the card on the Nitida Images screen.
 */
final class Nitida_Images_Migrate {

	const OPTION    = 'nitida_images_migrate';
	const REST_NS   = 'nitida-images/v1';
	const MODULE    = 'nitida-images-migrate';
	const HOOK      = 'media_page_nitida-images';
	const BATCH     = 20;
	const BUDGET    = 8;
	const LOCK_TTL  = 120;
	const MAX_ERRORS = 20;

	/** Slug => class of every source. */
	const SOURCES = array(
		'ewww'                => 'Nitida_Images_Migrate_Source_Ewww',
		'imagify'             => 'Nitida_Images_Migrate_Source_Imagify',
		'shortpixel'          => 'Nitida_Images_Migrate_Source_Shortpixel',
		'smush'               => 'Nitida_Images_Migrate_Source_Smush',
		'converter-for-media' => 'Nitida_Images_Migrate_Source_Converter_For_Media',
		'webp-express'        => 'Nitida_Images_Migrate_Source_Webp_Express',
	);

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		if ( is_admin() ) {
			add_action( 'nitida_images_admin_sections', array( __CLASS__, 'render_card' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		}
	}

	/* ------------------------------------------------------------------ REST */

	public static function register_routes() {
		foreach ( array( 'scan' => 'rest_scan', 'run' => 'rest_run' ) as $route => $callback ) {
			register_rest_route(
				self::REST_NS,
				'/migrate/' . $route,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, $callback ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
					'args'                => array(
						'reset' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				)
			);
		}
	}

	/** Same capability as the bulk screen. Core checks the REST nonce before this runs. */
	public static function can_manage() {
		return current_user_can( Nitida_Images_Settings::capability() );
	}

	/** @param WP_REST_Request $request Request: reset. */
	public static function rest_scan( $request ) {
		return rest_ensure_response( self::client_state( self::scan_step( self::truthy( $request->get_param( 'reset' ) ) ) ) );
	}

	/** @param WP_REST_Request $request Request: reset. */
	public static function rest_run( $request ) {
		return rest_ensure_response( self::client_state( self::run_step( self::truthy( $request->get_param( 'reset' ) ) ) ) );
	}

	private static function truthy( $value ) {
		return true === $value || 1 === $value || '1' === $value || 'true' === $value;
	}

	/* --------------------------------------------------------------- sources */

	/**
	 * Every known source, by slug.
	 *
	 * @return array<string,Nitida_Images_Migrate_Source>
	 */
	public static function sources() {
		$out = array();
		foreach ( self::SOURCES as $slug => $class ) {
			$out[ $slug ] = new $class();
		}
		return $out;
	}

	/**
	 * Sources whose plugin is active or installed, or that left files, options or rules behind. Cheap.
	 *
	 * @return array<string,Nitida_Images_Migrate_Source>
	 */
	public static function detected() {
		$out = array();
		foreach ( self::sources() as $slug => $source ) {
			if ( $source->detected() ) {
				$out[ $slug ] = $source;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ plan */

	/**
	 * What would be done for one attachment: one item per size and format that has no record yet and for which a
	 * file exists. Reads the filesystem, writes nothing.
	 *
	 * Item: action (adopt: the file is at our path, copy: it is elsewhere, skip: not usable), size, format, slug,
	 * from (copy only), reason (skip only), src (the source entry of Variants::sources()).
	 *
	 * @param int                                       $id      Attachment ID.
	 * @param array<string,Nitida_Images_Migrate_Source> $sources Detected sources.
	 * @param string[]                                  $formats Formats we make.
	 * @return array<int,array<string,mixed>>
	 */
	public static function plan_attachment( $id, array $sources, array $formats ) {
		$plan = array();
		if ( ! apply_filters( 'nitida_images_should_convert', true, (int) $id ) ) {
			return $plan; // Excluded attachments get no copies, not even adopted ones.
		}
		$meta = Nitida_Images_Variants::get_meta( $id );
		foreach ( Nitida_Images_Variants::sources( $id ) as $size => $src ) {
			foreach ( $formats as $format ) {
				if ( Nitida_Images_Variants::has( $id, $size, $format, $meta ) ) {
					continue;
				}
				$ours = Nitida_Images_Variants::sidecar_path( $src['path'], $format );
				if ( is_file( $ours ) ) {
					$item = array( 'action' => 'adopt', 'size' => $size, 'format' => $format, 'slug' => self::claimant( $ours, $src['path'], $format, $sources ), 'src' => $src, 'file' => $ours );
				} else {
					$item = null;
					foreach ( $sources as $source ) {
						$from = $source->sidecar_for( $src['path'], $format );
						if ( '' !== $from && $from !== $ours ) {
							$item = array( 'action' => 'copy', 'size' => $size, 'format' => $format, 'slug' => $source->slug(), 'from' => $from, 'src' => $src, 'file' => $from );
							break;
						}
					}
					if ( ! $item ) {
						continue;
					}
				}
				// An upload named like a copy (photo.jpg.webp) is somebody's own image, never a copy to take over.
				if ( 'adopt' === $item['action'] && Nitida_Images_Variants::is_attachment_file( $item['file'] ) ) {
					$item['action'] = 'skip';
					$item['reason'] = 'attachment';
				} elseif ( (int) filesize( $item['file'] ) >= (int) $src['bytes'] ) {
					// Same rule as Variants::adopt() and accept(): a copy that is not smaller is not worth keeping.
					$item['action'] = 'skip';
					$item['reason'] = 'larger';
				}
				$plan[] = $item;
			}
		}
		return $plan;
	}

	/** The detected source that uses our file name for this file, or "other" (a file nobody claims). */
	private static function claimant( $ours, $source_path, $format, array $sources ) {
		foreach ( $sources as $source ) {
			if ( in_array( $ours, $source->candidates( $source_path, $format ), true ) ) {
				return $source->slug();
			}
		}
		return 'other';
	}

	/**
	 * Carries out one plan item.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param array<string,mixed>  $item Item from plan_attachment().
	 * @return array{status:string,reason?:string,error?:string} status adopted, copied, skipped or error.
	 */
	public static function execute_item( $id, array $item ) {
		if ( 'skip' === $item['action'] ) {
			return array( 'status' => 'skipped', 'reason' => isset( $item['reason'] ) ? (string) $item['reason'] : 'larger' );
		}
		if ( 'adopt' === $item['action'] ) {
			$r = Nitida_Images_Variants::adopt( $id, $item['size'], $item['format'], $item['slug'] );
			if ( is_wp_error( $r ) ) {
				return array( 'status' => 'error', 'error' => $r->get_error_message() );
			}
			return 'done' === $r['status'] ? array( 'status' => 'adopted' ) : array( 'status' => 'skipped', 'reason' => isset( $r['reason'] ) ? (string) $r['reason'] : 'unknown' );
		}
		return self::copy_item( $id, $item );
	}

	/** Reads their file, checks it like an upload and saves it under our name. Their file is only read. */
	private static function copy_item( $id, array $item ) {
		$src  = $item['src'];
		$from = (string) $item['from'];
		$class = isset( self::SOURCES[ $item['slug'] ] ) ? self::SOURCES[ $item['slug'] ] : '';
		$own   = '' !== $class ? array( new $class() ) : array();
		if ( ! self::safe_to_read( $from, self::allowed_roots( $own ) ) ) {
			return array( 'status' => 'skipped', 'reason' => 'unsafe' );
		}
		$max = (int) apply_filters( 'nitida_images_max_variant_bytes', (int) wp_max_upload_size() );
		if ( $max > 0 && (int) filesize( $from ) > $max ) {
			return array( 'status' => 'skipped', 'reason' => 'nt_too_large' );
		}
		$bytes = file_get_contents( $from ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- read-only look at another plugin's file; checked by safe_to_read().
		if ( ! is_string( $bytes ) ) {
			return array( 'status' => 'skipped', 'reason' => 'unreadable' );
		}
		// Check before accept(): accept() writes an error record for a bad file, which would stop our own conversion later.
		$ok = Nitida_Images_Variants::validate_bytes( $bytes, $item['format'], $src['width'], $src['height'], $max );
		if ( is_wp_error( $ok ) ) {
			return array( 'status' => 'skipped', 'reason' => $ok->get_error_code() );
		}
		if ( strlen( $bytes ) >= (int) $src['bytes'] ) {
			return array( 'status' => 'skipped', 'reason' => 'larger' );
		}
		$r = Nitida_Images_Variants::accept( $id, $item['size'], $item['format'], $bytes, 'migrated' );
		if ( is_wp_error( $r ) ) {
			return array( 'status' => 'error', 'error' => $r->get_error_message() );
		}
		return 'done' === $r['status'] ? array( 'status' => 'copied' ) : array( 'status' => 'skipped', 'reason' => isset( $r['reason'] ) ? (string) $r['reason'] : 'unknown' );
	}

	/**
	 * May we read this foreign file: an image name, a regular file (not a link), and after resolving links still
	 * inside an allowed folder. Allowed: uploads, and the folders of the sources (by default every detected source,
	 * so wp-content/smush-webp, uploads-webpc, webp-express ...), never the whole of wp-content.
	 *
	 * @param string        $path  File.
	 * @param string[]|null $roots Allowed folders; null = uploads plus the folders of the detected sources.
	 */
	public static function safe_to_read( $path, $roots = null ) {
		$path = wp_normalize_path( (string) $path );
		if ( '' === $path || false !== strpos( $path, "\0" ) || ! preg_match( '/\.(webp|avif)$/i', $path ) ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		if ( is_link( $path ) || ! is_file( $path ) ) {
			return false;
		}
		$real = realpath( $path );
		if ( false === $real ) {
			return false;
		}
		$real = trailingslashit( wp_normalize_path( $real ) );
		if ( null === $roots ) {
			$roots = self::allowed_roots( self::detected() );
		}
		foreach ( $roots as $root ) {
			$root = '' !== (string) $root ? realpath( (string) $root ) : false;
			if ( false !== $root && 0 === strpos( $real, trailingslashit( wp_normalize_path( $root ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Uploads plus the folders of the given sources.
	 *
	 * @param array<string,Nitida_Images_Migrate_Source> $sources Sources.
	 * @return string[]
	 */
	private static function allowed_roots( array $sources ) {
		$roots = array( Nitida_Images_Variants::base_dir() );
		foreach ( $sources as $source ) {
			foreach ( $source->folders() as $dir ) {
				$roots[] = $dir;
			}
		}
		return $roots;
	}

	/* ----------------------------------------------------------------- state */

	/** @return array<string,mixed> */
	private static function load() {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	private static function save( array $state ) {
		update_option( self::OPTION, $state, false );
	}

	/** Seconds of work per request (filter nitida_images_migrate_time_budget). */
	public static function budget() {
		return max( 0.0, (float) apply_filters( 'nitida_images_migrate_time_budget', self::BUDGET ) );
	}

	/** @return array<string,mixed> */
	private static function fresh( $kind ) {
		$s = array(
			'status'    => 'running',
			'cursor'    => 0,
			'total'     => (int) Nitida_Images_Queue::count_total(),
			'processed' => 0,
			'skipped'   => 0,
			'started'   => time(),
			'updated'   => time(),
		);
		if ( 'scan' === $kind ) {
			$s['counts'] = array();
			$s['info']   = array();
		} else {
			$s['adopted'] = 0;
			$s['copied']  = 0;
			$s['errors']  = 0;
			$s['reasons'] = array();
			$s['log']     = array();
		}
		return $s;
	}

	/**
	 * One batch of the read-only scan: counts, per source, the files that could be adopted or copied. A new scan
	 * (reset, or none yet) also looks at backups once. A finished scan is returned as it is until reset.
	 *
	 * @param bool $reset Start again from the first attachment.
	 * @return array<string,mixed> The scan part of the state.
	 */
	public static function scan_step( $reset = false ) {
		return self::step( 'scan', (bool) $reset );
	}

	/**
	 * One batch of the migration itself. The cursor is kept in the option, so a closed tab can continue.
	 *
	 * @param bool $reset Start again from the first attachment.
	 * @return array<string,mixed> The run part of the state.
	 */
	public static function run_step( $reset = false ) {
		return self::step( 'run', (bool) $reset );
	}

	/**
	 * One batch under the same lock the server engine and the cron use, so we never look at a sidecar that was
	 * written a moment ago and is not recorded yet (it would be adopted as someone else's file), and two tabs
	 * cannot overwrite each other's counters. A busy lock returns status "busy"; the screen tries again.
	 *
	 * @return array<string,mixed> The scan or run part of the state, or array( 'status' => 'busy'|'unavailable' ).
	 */
	private static function step( $kind, $reset ) {
		if ( '' === Nitida_Images_Variants::base_dir() ) {
			return array( 'status' => 'unavailable' ); // No uploads folder: nothing to look at, no path to build.
		}
		if ( ! Nitida_Images_Queue::lock( Nitida_Images_Queue::OPTION_LOCK, self::LOCK_TTL ) ) {
			return array( 'status' => 'busy' );
		}
		try {
			return self::step_locked( $kind, $reset );
		} finally {
			Nitida_Images_Queue::unlock();
		}
	}

	private static function step_locked( $kind, $reset ) {
		$state   = self::load(); // Read inside the lock: another tab may have moved on.
		$s       = isset( $state[ $kind ] ) && is_array( $state[ $kind ] ) && isset( $state[ $kind ]['status'] ) ? $state[ $kind ] : array();
		$sources = self::detected();
		if ( $reset || ! $s ) {
			$s = self::fresh( $kind );
			if ( 'scan' === $kind ) {
				$s['info'] = self::collect_info( $sources, microtime( true ) + 3 );
			}
			$state[ $kind ] = $s;
			self::save( $state );
		}
		if ( 'running' === $s['status'] ) {
			$formats  = Nitida_Images_Settings::formats();
			$deadline = microtime( true ) + self::budget();
			$finished = false;
			while ( true ) {
				$ids = Nitida_Images_Queue::ids_after( (int) $s['cursor'], self::BATCH );
				if ( ! $ids ) {
					$finished = true;
					break;
				}
				foreach ( $ids as $id ) {
					// The cursor is saved before the work: an image that kills PHP is passed over next time.
					$s['cursor']    = (int) $id;
					$state[ $kind ] = $s;
					self::save( $state );
					$plan = self::plan_attachment( $id, $sources, $formats );
					if ( 'scan' === $kind ) {
						self::count_plan( $s, $plan );
					} else {
						self::apply_plan( $s, $id, $plan );
					}
					++$s['processed'];
					$s['updated']   = time();
					$state[ $kind ] = $s;
					self::save( $state );
					if ( microtime( true ) >= $deadline ) {
						break 2; // At least one attachment per request, then stop on time.
					}
				}
			}
			if ( $finished ) {
				$s['status']    = 'done';
				$s['updated']   = time();
				$state[ $kind ] = $s;
				self::save( $state );
			}
		}
		return $s;
	}

	/** Scan: count what the plan holds, per source. Nothing is written but our own state. */
	private static function count_plan( array &$s, array $plan ) {
		foreach ( $plan as $item ) {
			if ( 'skip' === $item['action'] ) {
				++$s['skipped'];
				continue;
			}
			$slug = (string) $item['slug'];
			if ( ! isset( $s['counts'][ $slug ] ) ) {
				$s['counts'][ $slug ] = array( 'adopt' => 0, 'copy' => 0 );
			}
			++$s['counts'][ $slug ][ $item['action'] ];
		}
	}

	/** Run: carry out the plan and add up the results. */
	private static function apply_plan( array &$s, $id, array $plan ) {
		foreach ( $plan as $item ) {
			$r = self::execute_item( $id, $item );
			switch ( $r['status'] ) {
				case 'adopted':
					++$s['adopted'];
					break;
				case 'copied':
					++$s['copied'];
					break;
				case 'error':
					++$s['errors'];
					if ( count( $s['log'] ) < self::MAX_ERRORS ) {
						$s['log'][] = array( 'id' => (int) $id, 'size' => (string) $item['size'], 'format' => (string) $item['format'], 'message' => substr( sanitize_text_field( (string) $r['error'] ), 0, 200 ) );
					}
					break;
				default:
					++$s['skipped'];
					$reason = isset( $r['reason'] ) ? sanitize_key( $r['reason'] ) : 'unknown';
					$s['reasons'][ $reason ] = ( isset( $s['reasons'][ $reason ] ) ? (int) $s['reasons'][ $reason ] : 0 ) + 1;
			}
		}
	}

	/**
	 * Backups the sources keep (bounded, read only). Stored with the scan, because walking folders is the one
	 * expensive part.
	 *
	 * @param array<string,Nitida_Images_Migrate_Source> $sources  Detected sources.
	 * @param float                                      $deadline microtime( true ) to stop at.
	 * @return array<string,array<int,array<string,mixed>>> slug => backups.
	 */
	private static function collect_info( array $sources, $deadline ) {
		$info = array();
		foreach ( $sources as $slug => $source ) {
			$info[ $slug ] = $source->backups( $deadline );
		}
		return $info;
	}

	/* --------------------------------------------------------- client state */

	/**
	 * Everything the card shows, computed fresh from the stored counters.
	 *
	 * @param array<string,mixed> $step Result of the step that was just run (busy is reported to the screen).
	 * @return array<string,mixed>
	 */
	public static function client_state( array $step = array() ) {
		$state   = self::load();
		$scan    = isset( $state['scan'] ) && is_array( $state['scan'] ) ? $state['scan'] : array();
		$run     = isset( $state['run'] ) && is_array( $state['run'] ) ? $state['run'] : array();
		$counts  = isset( $scan['counts'] ) && is_array( $scan['counts'] ) ? $scan['counts'] : array();
		$info    = isset( $scan['info'] ) && is_array( $scan['info'] ) ? $scan['info'] : array();
		$sources = array();
		$adopt   = 0;
		$copy    = 0;
		$deliver = array();
		foreach ( self::detected() as $slug => $source ) {
			$lines = $source->delivery_lines();
			if ( $lines ) {
				$deliver[ $source->label() ] = $lines;
			}
			$c         = isset( $counts[ $slug ] ) ? $counts[ $slug ] : array( 'adopt' => 0, 'copy' => 0 );
			$sources[] = array(
				'slug'      => $slug,
				'label'     => $source->label(),
				'active'    => $source->is_active(),
				'installed' => $source->is_installed(),
				'formats'   => $source->formats(),
				'notes'     => $source->notes(),
				'delivery'  => $lines,
				'backups'   => isset( $info[ $slug ] ) ? $info[ $slug ] : array(),
				'adopt'     => (int) $c['adopt'],
				'copy'      => (int) $c['copy'],
			);
		}
		foreach ( $counts as $c ) {
			$adopt += (int) $c['adopt'];
			$copy  += (int) $c['copy'];
		}
		$other = isset( $counts['other'] ) ? $counts['other'] : array( 'adopt' => 0, 'copy' => 0 );
		return array(
			'busy'        => isset( $step['status'] ) && 'busy' === $step['status'],
			'unavailable' => '' === Nitida_Images_Variants::base_dir(),
			'sources'  => $sources,
			'other'    => (int) $other['adopt'] + (int) $other['copy'],
			'warnings' => self::warnings( $deliver ),
			'scan'     => array(
				'status'    => isset( $scan['status'] ) ? (string) $scan['status'] : '',
				'processed' => isset( $scan['processed'] ) ? (int) $scan['processed'] : 0,
				'total'     => isset( $scan['total'] ) ? (int) $scan['total'] : 0,
				'adopt'     => $adopt,
				'copy'      => $copy,
				'skipped'   => isset( $scan['skipped'] ) ? (int) $scan['skipped'] : 0,
			),
			'run'      => array(
				'status'    => isset( $run['status'] ) ? (string) $run['status'] : '',
				'processed' => isset( $run['processed'] ) ? (int) $run['processed'] : 0,
				'total'     => isset( $run['total'] ) ? (int) $run['total'] : 0,
				'adopted'   => isset( $run['adopted'] ) ? (int) $run['adopted'] : 0,
				'copied'    => isset( $run['copied'] ) ? (int) $run['copied'] : 0,
				'skipped'   => isset( $run['skipped'] ) ? (int) $run['skipped'] : 0,
				'errors'    => isset( $run['errors'] ) ? (int) $run['errors'] : 0,
				'reasons'   => isset( $run['reasons'] ) && is_array( $run['reasons'] ) ? $run['reasons'] : array(),
				'log'       => isset( $run['log'] ) && is_array( $run['log'] ) ? $run['log'] : array(),
			),
		);
	}

	/**
	 * Warnings when another plugin's delivery is still on next to ours. We only say so; its settings are not touched.
	 *
	 * @param array<string,string[]> $deliver Plugin label => delivery lines.
	 * @return string[]
	 */
	public static function warnings( array $deliver ) {
		if ( ! $deliver ) {
			return array();
		}
		// The setting, not the delivery state: the state stays "off" until our first copy exists, but the delivery will start then.
		if ( 'off' === Nitida_Images_Settings::get( 'delivery' ) ) {
			return array(); // Our delivery is off, so there is nothing next to it.
		}
		$out = array();
		foreach ( $deliver as $label => $lines ) {
			$out[] = sprintf(
				/* translators: 1: plugin name, 2: what it still does, for example 'rewrite rules "EWWWIO" in .htaccess, picture tags in your pages' */
				__( '%1$s may still deliver WebP or AVIF files on your site (%2$s) next to Nitida Images. When the migration is done, switch off its delivery in %1$s. Nitida Images never changes another plugin\'s settings or rules.', 'nitida-images' ),
				$label,
				implode( ', ', $lines )
			);
		}
		return $out;
	}

	/* ------------------------------------------------------------------- UI */

	/** Registers the card's script module on our screen only. */
	public static function enqueue( $hook_suffix ) {
		if ( self::HOOK !== $hook_suffix || ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			return;
		}
		$src = NITIDA_IMAGES_URL . 'assets/admin/migrate.js';
		wp_enqueue_script_module( self::MODULE, $src, array(), NITIDA_IMAGES_VERSION );
		Nitida_Images_Admin::module_data( self::MODULE, array( __CLASS__, 'module_data' ), $src );
	}

	/** @return array<string,mixed> Data of the migrate module. */
	public static function module_data() {
		return array(
			'rest'    => esc_url_raw( rest_url( self::REST_NS ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'state'   => self::client_state(),
			'strings' => self::strings(),
		);
	}

	/**
	 * Every string of the script (script modules have no wp_set_script_translations, so they are translated here).
	 *
	 * @return array<string,mixed>
	 */
	public static function strings() {
		return array(
			'scan'         => __( 'Scan for existing files', 'nitida-images' ),
			'scanning'     => __( 'Scanning...', 'nitida-images' ),
			/* translators: 1: number of images looked at, 2: total number of images */
			'scanProgress' => __( 'Scanning: %1$d of %2$d images.', 'nitida-images' ),
			/* translators: 1: number of files that can be adopted, 2: number of files that can be copied */
			'scanDone'     => __( 'Scan finished. Files that can be adopted: %1$d. Files that can be copied: %2$d.', 'nitida-images' ),
			'scanNothing'  => __( 'Scan finished. No WebP or AVIF files from another plugin were found for your images.', 'nitida-images' ),
			/* translators: %d: number of files that cannot be used */
			'scanSkipped'  => __( 'Files that cannot be used (not smaller than the original): %d.', 'nitida-images' ),
			'start'        => __( 'Start migration', 'nitida-images' ),
			'startAgain'   => __( 'Run again', 'nitida-images' ),
			'continue'     => __( 'Continue', 'nitida-images' ),
			'stop'         => __( 'Stop', 'nitida-images' ),
			'stopped'      => __( 'Stopped. Press Continue to carry on.', 'nitida-images' ),
			/* translators: 1: number of images done, 2: total number of images */
			'running'      => __( 'Migrating: %1$d of %2$d images.', 'nitida-images' ),
			/* translators: 1: files adopted, 2: files copied, 3: files skipped */
			'runDone'      => __( 'Finished. Adopted: %1$d. Copied: %2$d. Skipped: %3$d. Your original images and the other plugin\'s files were not touched.', 'nitida-images' ),
			'connection'   => __( 'The connection to the site was lost. Press Continue to try again.', 'nitida-images' ),
			'busy'         => __( 'A conversion is running on your server. Waiting for it...', 'nitida-images' ),
			'unavailable'  => __( 'The uploads folder could not be found, so there is nothing to migrate.', 'nitida-images' ),
			'adopted'      => __( 'Adopted', 'nitida-images' ),
			'copied'       => __( 'Copied', 'nitida-images' ),
			'skipped'      => __( 'Skipped', 'nitida-images' ),
			'errors'       => __( 'Errors', 'nitida-images' ),
			'active'       => __( 'active', 'nitida-images' ),
			'installed'    => __( 'installed', 'nitida-images' ),
			'leftovers'    => __( 'files or settings left behind', 'nitida-images' ),
			/* translators: 1: number of files that can be adopted, 2: number of files that can be copied */
			'counts'       => __( 'Can be adopted: %1$d. Can be copied: %2$d.', 'nitida-images' ),
			'notScanned'   => __( 'Not scanned yet.', 'nitida-images' ),
			/* translators: 1: folder, 2: number of files, 3: size, for example "wp-content/uploads/backup: 120 files, 40 MB" */
			'backup'       => __( 'Backups of originals kept by this plugin in %1$s: %2$d files, %3$s. They are left alone.', 'nitida-images' ),
			/* translators: 1: folder, 2: number of files, 3: size; the list was cut short */
			'backupMore'   => __( 'Backups of originals kept by this plugin in %1$s: at least %2$d files, %3$s. They are left alone.', 'nitida-images' ),
			'details'      => __( 'Where this plugin keeps things', 'nitida-images' ),
			'otherFiles'   => __( 'Files at the Nitida Images names without a known plugin', 'nitida-images' ),
			'reasonsTitle' => __( 'Why files were skipped', 'nitida-images' ),
			/* translators: 1: attachment ID, 2: size, 3: format, 4: message */
			'errorItem'    => __( '#%1$s %2$s %3$s: %4$s', 'nitida-images' ),
			'reasons'      => array(
				'larger'       => __( 'not smaller than the original', 'nitida-images' ),
				'nt_magic'     => __( 'not a valid WebP or AVIF file', 'nitida-images' ),
				'nt_markup'    => __( 'contains markup', 'nitida-images' ),
				'nt_dimensions' => __( 'size does not match the original', 'nitida-images' ),
				'nt_too_small' => __( 'empty or too small', 'nitida-images' ),
				'nt_too_large' => __( 'larger than the upload limit', 'nitida-images' ),
				'unsafe'       => __( 'outside the allowed folders', 'nitida-images' ),
				'unreadable'   => __( 'could not be read', 'nitida-images' ),
				'exists'       => __( 'a file of another plugin is already at the Nitida Images name', 'nitida-images' ),
				'missing'      => __( 'the file is gone', 'nitida-images' ),
				'known'        => __( 'already known', 'nitida-images' ),
			),
		);
	}

	/**
	 * The card between Settings and Restore. Closed (a details element) when nothing from another plugin was found,
	 * open when something was.
	 */
	public static function render_card() {
		if ( ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			return;
		}
		$found = self::detected();
		?>
		<section class="nt-card nt-migrate" id="nt-migrate" aria-labelledby="nt-h-migrate">
			<h2 id="nt-h-migrate"><?php echo esc_html__( 'Migrate from another image plugin', 'nitida-images' ); ?></h2>
			<?php if ( $found ) : ?>
				<?php self::render_body( $found ); ?>
			<?php else : ?>
				<details class="nt-details">
					<summary><?php echo esc_html__( 'Coming from EWWW, Imagify, ShortPixel, Smush, Converter for Media or WebP Express?', 'nitida-images' ); ?></summary>
					<?php self::render_body( array() ); ?>
				</details>
			<?php endif; ?>
		</section>
		<?php
	}

	/** @param array<string,Nitida_Images_Migrate_Source> $found Detected sources. */
	private static function render_body( array $found ) {
		$labels = array();
		foreach ( $found as $source ) {
			$labels[] = $source->label();
		}
		?>
		<?php if ( $labels ) : ?>
			<p>
				<?php
				/* translators: %s: plugin names, for example "Imagify, Smush" */
				echo esc_html( sprintf( __( 'Found on this site: %s.', 'nitida-images' ), implode( ', ', $labels ) ) );
				?>
			</p>
		<?php endif; ?>
		<p class="description"><?php echo esc_html__( 'Keep the WebP and AVIF files these plugins already made instead of converting your images again. Files with the Nitida Images names are adopted as they are, files in other places are copied. Your original images and the other plugin\'s files, backups, settings and rules are never changed, moved or deleted.', 'nitida-images' ); ?></p>
		<div class="nt-actions">
			<button type="button" class="button" id="nt-mg-scan"><?php echo esc_html__( 'Scan for existing files', 'nitida-images' ); ?></button>
			<button type="button" class="button button-primary" id="nt-mg-run" hidden><?php echo esc_html__( 'Start migration', 'nitida-images' ); ?></button>
			<button type="button" class="button" id="nt-mg-stop" hidden><?php echo esc_html__( 'Stop', 'nitida-images' ); ?></button>
		</div>
		<progress class="nt-progress" id="nt-mg-progress" max="100" value="0" hidden aria-label="<?php echo esc_attr__( 'Migration progress', 'nitida-images' ); ?>"></progress>
		<p class="nt-bulk-status"><span id="nt-mg-status" role="status" aria-live="polite"></span></p>
		<div id="nt-mg-warnings"></div>
		<div id="nt-mg-report" hidden>
			<div id="nt-mg-sources"></div>
			<dl class="nt-stats" id="nt-mg-stats" hidden></dl>
			<div id="nt-mg-reasons" hidden></div>
			<ul class="nt-errors" id="nt-mg-errors" hidden></ul>
		</div>
		<?php
	}
}
