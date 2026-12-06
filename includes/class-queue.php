<?php
/**
 * Work queue: new uploads (background, WP-Cron) and the bulk run (browser jobs with leases, or server ticks).
 *
 * One option lock keeps cron, ticks and job claims from working on the state at the same time.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue and bulk state.
 */
final class Nitida_Images_Queue {

	const OPTION_QUEUE = 'nitida_images_queue';
	const OPTION_BULK  = 'nitida_images_bulk';
	const OPTION_LOCK  = 'nitida_images_lock';

	/** Short lock around read-change-write of the bulk state and the waiting list. */
	const OPTION_MUTEX = 'nitida_images_mutex';

	/** Attachments a worker started and has not finished (id => attempts). A crash leaves its entry behind. */
	const OPTION_ATTEMPTS = 'nitida_images_attempts';

	/** Started-but-unfinished attempts after which an attachment is given up as crashed. */
	const MAX_ATTEMPTS = 2;

	/** Seconds a short lock stays valid when its owner dies. */
	const MUTEX_TTL = 30;
	const HOOK         = 'nitida_images_process';

	/** Seconds a lock stays valid when its owner dies. */
	const LOCK_TTL = 300;

	/** Seconds a browser job stays leased before another tab may take it. */
	const LEASE_TTL = 300;

	/** Seconds of work in one cron run or tick. */
	const BUDGET = 20;

	/** How long claim_jobs() and complete() wait for the lock, in milliseconds. */
	const LOCK_WAIT_MS = 2000;

	/** @var array<string,string> Lock values this process holds, by option name. */
	private static $held = array();

	/** Free disk space we always want left, in bytes. */
	const MIN_FREE_BYTES = 104857600;

	public static function register() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_generate_metadata' ), 20, 2 );
		add_action( self::HOOK, array( __CLASS__, 'run_cron' ) );
	}

	/* ------------------------------------------------------------------ uploads */

	/**
	 * Queues a new upload. Regenerated thumbnails change the files, so sidecars made for the old ones go first:
	 * the rewrite rule would serve a stale copy of a file name that now holds a different crop.
	 *
	 * @param array<string,mixed> $metadata Attachment metadata, returned unchanged.
	 * @param int                 $id       Attachment ID.
	 * @return array<string,mixed>
	 */
	public static function on_generate_metadata( $metadata, $id = 0 ) {
		$id = (int) $id;
		if ( $id <= 0 || ! in_array( get_post_mime_type( $id ), Nitida_Images_Variants::SOURCE_MIMES, true ) ) {
			return $metadata;
		}
		$had = Nitida_Images_Variants::get_meta( $id );
		if ( $had['sizes'] && class_exists( 'Nitida_Images_Restore' ) ) {
			Nitida_Images_Restore::restore_attachment( $id );
		}
		if ( Nitida_Images_Settings::get( 'auto_convert' ) ) {
			self::add( $id );
		}
		return $metadata;
	}

	/** @return int[] Attachment IDs waiting for the background run. */
	public static function queue() {
		$q = get_option( self::OPTION_QUEUE, array() );
		return is_array( $q ) ? array_values( array_unique( array_filter( array_map( 'absint', $q ) ) ) ) : array();
	}

	public static function add( $id ) {
		$id = absint( $id );
		if ( ! $id ) {
			return;
		}
		// Re-read inside the short lock: two uploads at the same moment must both end up in the list.
		self::with_mutex(
			static function () use ( $id ) {
				$q = self::queue();
				if ( ! in_array( $id, $q, true ) ) {
					$q[] = $id;
					update_option( self::OPTION_QUEUE, $q, false );
				}
				return true;
			}
		);
		self::schedule();
	}

	/** Takes an ID out of the waiting list (reads the list fresh, so IDs added meanwhile stay). */
	public static function remove( $id ) {
		$id = absint( $id );
		self::with_mutex(
			static function () use ( $id ) {
				$q = self::queue();
				if ( in_array( $id, $q, true ) ) {
					update_option( self::OPTION_QUEUE, array_values( array_diff( $q, array( $id ) ) ), false );
				}
				return true;
			}
		);
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Cron callback: converts waiting uploads inside the time budget. The next event is scheduled before any work,
	 * so a fatal error or a timeout in this run cannot stop the queue; an empty queue takes the event away again.
	 */
	public static function run_cron() {
		$deadline = microtime( true ) + self::budget();
		if ( self::queue() ) {
			self::schedule();
		}
		if ( ! self::lock() ) {
			return;
		}
		try {
			$left = self::process_queue( $deadline );
		} finally {
			self::unlock();
		}
		if ( ! $left ) {
			self::unschedule();
			if ( self::queue() ) {
				self::schedule(); // An upload arrived while we were finishing.
			}
		}
	}

	/**
	 * @param float $deadline microtime() at which to stop.
	 * @return int IDs still waiting.
	 */
	private static function process_queue( $deadline ) {
		while ( true ) {
			$q = self::queue();
			if ( ! $q ) {
				break;
			}
			$id  = $q[0];
			$res = self::guarded_convert( $id, null, $deadline );
			if ( empty( $res['left'] ) ) {
				self::remove( $id ); // Work that is left (out of time) keeps its place at the front.
			}
			if ( microtime( true ) >= $deadline || Nitida_Images_Engine_Server::memory_pressure() ) {
				break;
			}
		}
		return count( self::queue() );
	}

	/**
	 * Converts one attachment with the server engine. A failure is recorded on the attachment and never thrown.
	 *
	 * A marker is written before the work and removed after it. If PHP dies in between (memory, timeout), the
	 * marker stays; an attachment found with MAX_ATTEMPTS markers is not tried again but recorded as crashed, so
	 * one bad image cannot hold up the queue forever.
	 *
	 * @param int           $id       Attachment ID.
	 * @param string[]|null $formats  Formats (default: settings).
	 * @param float         $deadline microtime() after which no new conversion starts.
	 * @return array{done:int,skipped:int,errors:int,left?:int}
	 */
	private static function guarded_convert( $id, $formats, $deadline ) {
		$id = (int) $id;
		if ( ! Nitida_Images_Variants::pending( $id, $formats ) ) {
			return array(
				'done'    => 0,
				'skipped' => 0,
				'errors'  => 0,
			);
		}
		$attempts = self::attempts();
		$n        = isset( $attempts[ $id ] ) ? (int) $attempts[ $id ] : 0;
		if ( $n >= self::MAX_ATTEMPTS ) {
			unset( $attempts[ $id ] );
			update_option( self::OPTION_ATTEMPTS, $attempts, false );
			foreach ( Nitida_Images_Variants::pending( $id, $formats ) as $size => $fmts ) {
				foreach ( $fmts as $f ) {
					Nitida_Images_Variants::mark( $id, $size, $f, 'error', 'crashed', __( 'PHP stopped while converting this image (memory or time limit).', 'nitida-images' ), 'server' );
				}
			}
			return array(
				'done'    => 0,
				'skipped' => 0,
				'errors'  => 1,
			);
		}
		$attempts[ $id ] = $n + 1;
		update_option( self::OPTION_ATTEMPTS, $attempts, false );
		$res      = self::convert_one( $id, $formats, $deadline );
		$attempts = self::attempts();
		unset( $attempts[ $id ] );
		update_option( self::OPTION_ATTEMPTS, $attempts, false );
		return $res;
	}

	/** @return array<int,int> */
	private static function attempts() {
		$a   = get_option( self::OPTION_ATTEMPTS, array() );
		$out = array();
		foreach ( is_array( $a ) ? $a : array() as $id => $n ) {
			$out[ (int) $id ] = (int) $n;
		}
		return $out;
	}

	/**
	 * @return array{done:int,skipped:int,errors:int,left?:int}
	 */
	private static function convert_one( $id, $formats = null, $deadline = 0 ) {
		try {
			return Nitida_Images_Engine_Server::convert_attachment( $id, $formats, $deadline );
		} catch ( Throwable $e ) {
			foreach ( Nitida_Images_Variants::pending( $id, $formats ) as $size => $fmts ) {
				foreach ( $fmts as $f ) {
					Nitida_Images_Variants::mark( $id, $size, $f, 'error', 'encoder', $e->getMessage(), 'server' );
				}
			}
			return array(
				'done'    => 0,
				'skipped' => 0,
				'errors'  => 1,
			);
		}
	}

	/** Seconds of work per run (filter nitida_images_time_budget). */
	public static function budget() {
		return max( 0.0, (float) apply_filters( 'nitida_images_time_budget', self::BUDGET ) );
	}

	/* --------------------------------------------------------------------- lock */

	/**
	 * Takes a lock. The row is inserted with INSERT IGNORE (atomic: one process wins) and holds "<expiry>:<token>".
	 * A lock whose time has passed belongs to a process that died; it is taken over with an UPDATE that only
	 * succeeds while the row still holds the stale value, so two takers cannot both win.
	 *
	 * @param string $name    Option name of the lock.
	 * @param int    $ttl     Seconds it stays valid.
	 * @param bool   $network One lock for the whole network (kept in the main site's options table), for a file
	 *                        every site of a network shares. The same as a site lock on a single site.
	 */
	public static function lock( $name = self::OPTION_LOCK, $ttl = self::LOCK_TTL, $network = false ) {
		$key      = ( $network ? 'network:' : '' ) . $name;
		$switched = self::to_main_site( $network );
		try {
			return self::lock_here( $name, (int) $ttl, $key );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Releases a lock, but only one that is still ours (a taken-over lock belongs to someone else now).
	 *
	 * @param string $name    Option name of the lock.
	 * @param bool   $network See lock().
	 */
	public static function unlock( $name = self::OPTION_LOCK, $network = false ) {
		global $wpdb;
		$key = ( $network ? 'network:' : '' ) . $name;
		if ( ! isset( self::$held[ $key ] ) ) {
			return;
		}
		$switched = self::to_main_site( $network );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see lock_here().
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, self::$held[ $key ] ) );
			unset( self::$held[ $key ] );
			self::forget( $name );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/** For a network lock on another site of a network: switches to the main site. Returns whether it switched. */
	private static function to_main_site( $network ) {
		if ( ! $network || ! is_multisite() || ! function_exists( 'get_main_site_id' ) ) {
			return false;
		}
		$main = (int) get_main_site_id();
		if ( $main === (int) get_current_blog_id() ) {
			return false;
		}
		switch_to_blog( $main );
		return true;
	}

	/**
	 * lock() in the current site's options table.
	 *
	 * @param string $name Option name of the lock.
	 * @param int    $ttl  Seconds it stays valid.
	 * @param string $key  Key in $held.
	 */
	private static function lock_here( $name, $ttl, $key ) {
		global $wpdb;
		$token = wp_generate_password( 16, false, false );
		$value = ( time() + $ttl ) . ':' . $token;
		for ( $try = 0; $try < 2; $try++ ) {
			// Two processes racing for the row can make MariaDB report a deadlock on the losing INSERT IGNORE: the
			// result (0 rows, not ours) is right, the log line is noise.
			$quiet = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a lock must be atomic and must not go through the object cache.
			$won = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
			if ( null !== $quiet ) {
				$wpdb->suppress_errors( $quiet );
			}
			if ( 1 === $won ) {
				self::$held[ $key ] = $value;
				self::forget( $name );
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
			$cur = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( null === $cur ) {
				// get_var() gives null for an empty value too: such a row (an edit by hand) is a dead lock.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
				if ( 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = ''", $value, $name ) ) ) {
					self::$held[ $key ] = $value;
					self::forget( $name );
					return true;
				}
				continue; // Released between our two statements: try the insert again.
			}
			if ( (int) $cur > time() ) {
				return false; // (int) of "<expiry>:<token>" is the expiry; a plain number from older versions works too.
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
			$took = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $name, (string) $cur ) );
			self::forget( $name );
			if ( 1 === $took ) {
				self::$held[ $key ] = $value;
				return true;
			}
			return false;
		}
		return false;
	}

	/** Raw SQL bypasses the option cache; drop what it may hold for this name. */
	private static function forget( $name ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Waits a little for the main lock. Returns whether we hold it. */
	private static function lock_wait() {
		$tries = (int) ( self::LOCK_WAIT_MS / 100 );
		for ( $i = 0; $i < $tries; $i++ ) {
			if ( self::lock() ) {
				return true;
			}
			usleep( 100000 );
		}
		return false;
	}

	/**
	 * Runs a short read-change-write under the mutex, so a pause, a reset or the end of a tick cannot overwrite
	 * each other.
	 *
	 * @param callable $fn     Does the work and returns something not null.
	 * @param bool     $strict When the mutex cannot be had: true gives up (null), false runs the work anyway.
	 * @return mixed|null
	 */
	private static function with_mutex( $fn, $strict = false ) {
		$tries = (int) ( self::LOCK_WAIT_MS / 20 );
		for ( $i = 0; $i < $tries; $i++ ) {
			if ( self::lock( self::OPTION_MUTEX, self::MUTEX_TTL ) ) {
				try {
					return call_user_func( $fn );
				} finally {
					self::unlock( self::OPTION_MUTEX );
				}
			}
			usleep( 20000 );
		}
		return $strict ? null : call_user_func( $fn );
	}

	/* ------------------------------------------------------------------- state */

	/** @return array<string,mixed> */
	public static function default_state() {
		return array(
			'status'       => 'idle',
			'run'          => '', // Random ID of this run: a reset or a new start gives it another one.
			'engine'       => 'server',
			'cursor'       => 0,
			'leases'       => array(),
			'total'        => 0,
			'processed'    => 0,
			'errors'       => 0,
			'skipped'      => 0,
			'bytes_before' => 0,
			'bytes_after'  => 0,
			'started'      => 0,
			'updated'      => 0,
			'formats'      => array(),
		);
	}

	/** @return array<string,mixed> */
	public static function bulk_state() {
		$saved = get_option( self::OPTION_BULK, array() );
		$s     = array_merge( self::default_state(), is_array( $saved ) ? $saved : array() );
		if ( ! in_array( $s['status'], array( 'idle', 'running', 'paused', 'done' ), true ) ) {
			$s['status'] = 'idle';
		}
		$s['engine'] = 'browser' === $s['engine'] ? 'browser' : 'server';
		$s['run']    = is_string( $s['run'] ) ? $s['run'] : '';
		foreach ( array( 'cursor', 'total', 'processed', 'errors', 'skipped', 'bytes_before', 'bytes_after', 'started', 'updated' ) as $k ) {
			$s[ $k ] = max( 0, (int) $s[ $k ] );
		}
		$leases = array();
		foreach ( is_array( $s['leases'] ) ? $s['leases'] : array() as $id => $until ) {
			$leases[ (int) $id ] = (int) $until;
		}
		$s['leases'] = $leases;
		$s['formats'] = is_array( $s['formats'] ) ? array_values( array_intersect( $s['formats'], Nitida_Images_Variants::FORMATS ) ) : array();
		return $s;
	}

	/** @param array<string,mixed> $state */
	private static function save_state( array $state ) {
		$state['updated'] = time();
		update_option( self::OPTION_BULK, $state, false );
		return $state;
	}

	/**
	 * Starts a bulk run, or changes the engine of a run that is going (the browser engine may fail to start and
	 * the screen then carries on with the server engine).
	 *
	 * @param string $engine browser or server.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function bulk_start( $engine = 'server' ) {
		if ( ! in_array( $engine, array( 'browser', 'server' ), true ) ) {
			return new WP_Error( 'nt_engine', __( 'Unknown engine.', 'nitida-images' ), array( 'status' => 400 ) );
		}
		if ( 'server' === $engine && ! array_filter( Nitida_Images_Settings::formats(), array( 'Nitida_Images_Environment', 'server_supports' ) ) ) {
			return new WP_Error( 'nt_unsupported', __( 'This server cannot write WebP or AVIF files. Use the browser engine instead.', 'nitida-images' ), array( 'status' => 400 ) );
		}
		$state = self::bulk_state();
		$total = null;
		if ( ! in_array( $state['status'], array( 'running', 'paused' ), true ) ) {
			$total = self::count_total();
			$free  = (int) apply_filters( 'nitida_images_free_disk', Nitida_Images_Environment::free_disk() );
			if ( $free >= 0 ) {
				$need = max( self::MIN_FREE_BYTES, (int) ( 0.6 * self::estimate_source_bytes( $total ) ) );
				if ( $free < $need ) {
					return new WP_Error(
						'nt_disk',
						sprintf(
							/* translators: 1: free disk space, 2: space needed */
							__( 'Not enough free disk space: %1$s free, about %2$s needed.', 'nitida-images' ),
							size_format( $free ),
							size_format( $need )
						),
						array( 'status' => 507 )
					);
				}
			}
		}
		return self::with_mutex(
			static function () use ( $engine, $total ) {
				$state = self::bulk_state(); // Fresh: a pause or another start may have happened meanwhile.
				if ( ! in_array( $state['status'], array( 'running', 'paused' ), true ) ) {
					$state            = self::default_state();
					$state['total']   = null === $total ? self::count_total() : $total;
					$state['started'] = time();
					$state['run']     = wp_generate_password( 10, false, false );
					$state['formats'] = Nitida_Images_Settings::formats();
				} else {
					// "Continue" after a closed tab: the jobs that tab held will never report back, so they are
					// offered again now instead of after the 5-minute lease (only one screen drives a run).
					foreach ( array_keys( (array) $state['leases'] ) as $lid ) {
						$state['leases'][ $lid ] = 0;
					}
				}
				$state['engine'] = $engine;
				$state['status'] = 'running';
				return self::save_state( $state );
			}
		);
	}

	public static function bulk_pause() {
		return self::with_mutex(
			static function () {
				$state = self::bulk_state();
				if ( 'running' === $state['status'] ) {
					$state['status'] = 'paused';
					$state           = self::save_state( $state );
				}
				return $state;
			}
		);
	}

	public static function bulk_resume() {
		return self::with_mutex(
			static function () {
				$state = self::bulk_state();
				if ( 'paused' === $state['status'] ) {
					$state['status'] = 'running';
					$state           = self::save_state( $state );
				}
				return $state;
			}
		);
	}

	public static function bulk_reset() {
		return self::with_mutex(
			static function () {
				delete_option( self::OPTION_BULK );
				return self::bulk_state();
			}
		);
	}

	/**
	 * Estimate of the bytes of all source files that a run will read: the average of the first attachments (all
	 * sizes) times the number of attachments. Sidecars come out smaller, so 60 % of this is a safe need.
	 */
	public static function estimate_source_bytes( $total ) {
		$ids = self::ids_after( 0, 40 );
		if ( ! $ids ) {
			return 0;
		}
		$sum = 0;
		foreach ( $ids as $id ) {
			foreach ( Nitida_Images_Variants::sources( $id ) as $s ) {
				$sum += (int) $s['bytes'];
			}
		}
		return (int) ( $sum / count( $ids ) * max( 0, (int) $total ) );
	}

	/* ------------------------------------------------------------ database reads */

	/**
	 * JPEG/PNG attachment IDs above a cursor, ascending.
	 *
	 * @return int[]
	 */
	public static function ids_after( $cursor, $limit ) {
		global $wpdb;
		$mimes = Nitida_Images_Variants::SOURCE_MIMES;
		$marks = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name from $wpdb, one %s per MIME type plus two %d, passed as one array.
		$sql = $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash' AND post_mime_type IN ($marks) AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $mimes, array( max( 0, (int) $cursor ), max( 1, (int) $limit ) ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared above; the bulk cursor must see the live table.
		return array_map( 'intval', (array) $wpdb->get_col( $sql ) );
	}

	/** Number of JPEG/PNG attachments. */
	public static function count_total() {
		global $wpdb;
		$mimes = Nitida_Images_Variants::SOURCE_MIMES;
		$marks = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name from $wpdb, placeholders built from a fixed list.
		$sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash' AND post_mime_type IN ($marks)", $mimes );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared above; a live count when a run starts.
		return (int) $wpdb->get_var( $sql );
	}

	/* ------------------------------------------------------------- browser engine */

	/**
	 * Hands out the next attachments to the browser: leases that ran out first, then the ones after the cursor.
	 * Attachments with nothing left to do count as processed on the spot.
	 *
	 * @param int $limit Jobs wanted.
	 * @return array{jobs:array<int,array<string,mixed>>,state:array<string,mixed>}
	 */
	public static function claim_jobs( $limit = 4 ) {
		$limit = max( 1, (int) $limit );
		$state = self::bulk_state();
		if ( 'running' !== $state['status'] || 'browser' !== $state['engine'] ) {
			return array(
				'jobs'  => array(),
				'state' => $state,
			);
		}
		if ( ! self::lock_wait() ) {
			return array(
				'jobs'  => array(),
				'state' => $state,
			);
		}
		try {
			$res = self::claim_locked( $limit );
		} finally {
			self::unlock();
		}
		return $res;
	}

	/**
	 * @param int $limit Jobs wanted.
	 * @return array{jobs:array<int,array<string,mixed>>,state:array<string,mixed>}
	 */
	private static function claim_locked( $limit ) {
		$state = self::bulk_state(); // Fresh, now that we hold the lock.
		$jobs  = array();
		if ( 'running' !== $state['status'] || 'browser' !== $state['engine'] ) {
			return array(
				'jobs'  => $jobs,
				'state' => $state,
			);
		}
		$start   = microtime( true );
		$budget  = self::budget();
		$formats = $state['formats'] ? $state['formats'] : Nitida_Images_Settings::formats();
		$now     = time();

		$expired = array();
		foreach ( $state['leases'] as $id => $until ) {
			if ( $until <= $now ) {
				$expired[] = $id;
			}
		}
		sort( $expired );
		foreach ( $expired as $id ) {
			if ( count( $jobs ) >= $limit ) {
				break;
			}
			$job = self::job_for( $id, $formats );
			if ( $job ) {
				$state['leases'][ $id ] = $now + self::LEASE_TTL;
				$jobs[]                 = $job;
			} else {
				unset( $state['leases'][ $id ] );
				self::finish_attachment( $state, $id );
			}
		}

		$exhausted = false;
		while ( count( $jobs ) < $limit ) {
			$ids = self::ids_after( $state['cursor'], max( 10, $limit ) );
			if ( ! $ids ) {
				$exhausted = true;
				break;
			}
			foreach ( $ids as $id ) {
				if ( count( $jobs ) >= $limit ) {
					break;
				}
				$state['cursor'] = $id;
				$job             = self::job_for( $id, $formats );
				if ( $job ) {
					$state['leases'][ $id ] = $now + self::LEASE_TTL;
					$jobs[]                 = $job;
				} else {
					self::finish_attachment( $state, $id );
				}
			}
			if ( microtime( true ) - $start >= $budget ) {
				break; // A long stretch of finished attachments: answer now and continue on the next call.
			}
		}
		$aborted = false;
		$halt    = false;
		$saved   = self::merge_progress( $state, 'browser', $exhausted && ! $state['leases'], $aborted, $halt );
		return array(
			'jobs'  => $aborted ? array() : $jobs, // The run was reset or switched meanwhile: nothing was leased, hand nothing out.
			'state' => $saved,
		);
	}

	/**
	 * Saves the progress of a worker into the current state without undoing a pause, a reset or an engine switch
	 * made in the meantime. Progress fields are ours; status is only moved to done, and only from running.
	 *
	 * @param array<string,mixed> $mine    The worker's state.
	 * @param string              $engine  Engine of the worker.
	 * @param bool                $done    The run has nothing left.
	 * @param bool                $aborted Set when another run or engine replaced ours: nothing was written.
	 * @param bool                $halt    Set when the run is not running any more (paused): the worker should stop.
	 * @return array<string,mixed> The state as it is now.
	 */
	private static function merge_progress( array $mine, $engine, $done, &$aborted, &$halt ) {
		$res = self::with_mutex(
			static function () use ( $mine, $engine, $done, &$aborted, &$halt ) {
				$fresh = self::bulk_state();
				if ( $fresh['run'] !== $mine['run'] || $fresh['engine'] !== $engine || in_array( $fresh['status'], array( 'idle', 'done' ), true ) ) {
					$aborted = true;
					return $fresh;
				}
				foreach ( array( 'cursor', 'leases', 'processed', 'errors', 'skipped', 'bytes_before', 'bytes_after' ) as $k ) {
					$fresh[ $k ] = $mine[ $k ];
				}
				if ( $done && 'running' === $fresh['status'] ) {
					$fresh['status'] = 'done';
				}
				$halt = 'running' !== $fresh['status'] && 'done' !== $fresh['status'];
				return self::save_state( $fresh );
			},
			true
		);
		if ( null === $res ) {
			$aborted = true;
			return self::bulk_state();
		}
		return $res;
	}

	/**
	 * The work for one attachment, or null when nothing is left.
	 *
	 * @param int      $id      Attachment ID.
	 * @param string[] $formats Formats wanted.
	 * @return array<string,mixed>|null
	 */
	private static function job_for( $id, array $formats ) {
		$pending = Nitida_Images_Variants::pending( $id, $formats, 'browser' );
		if ( ! $pending ) {
			return null;
		}
		$sources = Nitida_Images_Variants::sources( $id );
		$sizes   = array();
		foreach ( $pending as $size => $fmts ) {
			if ( ! isset( $sources[ $size ] ) ) {
				continue;
			}
			$s       = $sources[ $size ];
			$sizes[] = array(
				'size'    => (string) $size,
				'url'     => $s['url'],
				'width'   => (int) $s['width'],
				'height'  => (int) $s['height'],
				'mime'    => $s['mime'],
				'bytes'   => (int) $s['bytes'],
				'formats' => array_values( $fmts ),
			);
		}
		if ( ! $sizes ) {
			return null;
		}
		$quality = array();
		foreach ( $formats as $f ) {
			$quality[ $f ] = round( Nitida_Images_Settings::quality_for( $f ) / 100, 2 );
		}
		$job = array(
			'id'      => (int) $id,
			'title'   => sanitize_text_field( (string) get_the_title( $id ) ),
			'sizes'   => $sizes,
			'quality' => $quality,
			'strip'   => (bool) Nitida_Images_Settings::get( 'strip_meta' ),
		);
		/**
		 * A browser-engine job before it is handed out. Add-ons may add keys their own worker understands;
		 * id and sizes are checked again on upload, so changing them gains nothing.
		 *
		 * @param array $job Job.
		 * @param int   $id  Attachment ID.
		 */
		return (array) apply_filters( 'nitida_images_job', $job, (int) $id );
	}

	/**
	 * The browser reports the combinations it did not upload (output larger, encoder failed). Uploaded ones are
	 * already recorded by the variant route; a client can never mark something as done here.
	 *
	 * @param int                              $id      Attachment ID.
	 * @param array<int,array<string,mixed>>   $results Items: size, format, status (skipped|error), reason, message.
	 * @return array<string,mixed> Bulk state.
	 */
	public static function complete( $id, array $results ) {
		$id = absint( $id );
		foreach ( array_slice( $results, 0, 100 ) as $r ) {
			if ( ! is_array( $r ) || ! isset( $r['size'], $r['format'], $r['status'] ) || ! is_scalar( $r['size'] ) || ! is_scalar( $r['format'] ) || ! is_scalar( $r['status'] ) ) {
				continue;
			}
			$size   = substr( sanitize_text_field( (string) $r['size'] ), 0, 100 );
			$format = (string) $r['format'];
			$status = (string) $r['status'];
			$reason = isset( $r['reason'] ) && is_scalar( $r['reason'] ) ? (string) $r['reason'] : '';
			$msg    = isset( $r['message'] ) && is_scalar( $r['message'] ) ? (string) $r['message'] : '';
			$owned  = Nitida_Images_Variants::owns( $id, $size, $format );
			if ( Nitida_Images_Variants::mark( $id, $size, $format, $status, $reason, $msg, 'browser' ) && $owned ) {
				// Our own earlier copy is not a "done" any more; without a record it would still be served.
				// A file we did not write stays where it is.
				$sources = Nitida_Images_Variants::sources( $id );
				if ( isset( $sources[ $size ] ) ) {
					Nitida_Images_Variants::delete( Nitida_Images_Variants::sidecar_path( $sources[ $size ]['path'], $format ) );
				}
			}
		}
		// Run counters and leases are for people who may manage the bulk run. An author who can edit this one
		// attachment can only record marks for it.
		if ( ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			return self::bulk_state();
		}
		// Only the change is applied, on the state as it is now. If the short lock cannot be had, nothing is
		// saved: the lease runs out and the attachment is offered again.
		$delta = array(
			'processed'    => 0,
			'errors'       => 0,
			'skipped'      => 0,
			'bytes_before' => 0,
			'bytes_after'  => 0,
		);
		self::finish_attachment( $delta, $id );
		$res = self::with_mutex(
			static function () use ( $id, $delta ) {
				$state = self::bulk_state();
				// Only the first report for a lease counts, so a late duplicate cannot inflate the numbers.
				if ( ! isset( $state['leases'][ $id ] ) ) {
					return $state;
				}
				unset( $state['leases'][ $id ] );
				foreach ( $delta as $k => $v ) {
					$state[ $k ] += $v;
				}
				return self::save_state( $state );
			},
			true
		);
		return null === $res ? self::bulk_state() : $res;
	}

	/**
	 * Counts an attachment as processed and adds its numbers to the state.
	 *
	 * @param array<string,mixed> $state State, changed in place.
	 * @param int                 $id    Attachment ID.
	 */
	private static function finish_attachment( array &$state, $id ) {
		$state['processed']++;
		$status = Nitida_Images_Variants::status( $id );
		if ( 'error' === $status ) {
			$state['errors']++;
		} elseif ( 'skipped' === $status ) {
			$state['skipped']++;
		}
		$m = Nitida_Images_Variants::get_meta( $id );
		foreach ( $m['sizes'] as $formats ) {
			foreach ( (array) $formats as $e ) {
				if ( is_array( $e ) && isset( $e['status'] ) && 'done' === $e['status'] ) {
					$state['bytes_before'] += isset( $e['src'] ) ? (int) $e['src'] : 0;
					$state['bytes_after']  += isset( $e['bytes'] ) ? (int) $e['bytes'] : 0;
				}
			}
		}
	}

	/* -------------------------------------------------------------- server engine */

	/**
	 * Server engine: converts the next attachments inside the time budget. Called by the open admin screen; the
	 * free plugin does not run a bulk in the background (new uploads do, through cron).
	 *
	 * @return array<string,mixed> State.
	 */
	public static function tick() {
		$state = self::bulk_state();
		if ( 'running' !== $state['status'] || 'server' !== $state['engine'] || ! self::lock() ) {
			return $state;
		}
		try {
			$state = self::tick_locked();
		} finally {
			self::unlock();
		}
		return $state;
	}

	/** @return array<string,mixed> */
	private static function tick_locked() {
		$state = self::bulk_state();
		if ( 'running' !== $state['status'] || 'server' !== $state['engine'] ) {
			return $state;
		}
		$deadline  = microtime( true ) + self::budget();
		$formats   = $state['formats'] ? $state['formats'] : Nitida_Images_Settings::formats();
		$exhausted = false;
		$dirty     = false;
		$aborted   = false;
		$halt      = false;
		while ( true ) {
			if ( $state['leases'] ) {
				// Left over from a browser run that was switched to the server engine, or work cut short by the budget.
				$ids = array_keys( $state['leases'] );
				sort( $ids );
				$id = (int) $ids[0];
				unset( $state['leases'][ $id ] );
			} else {
				$next = self::ids_after( $state['cursor'], 1 );
				if ( ! $next ) {
					$exhausted = true;
					break;
				}
				$id              = $next[0];
				$state['cursor'] = $id;
			}
			$res = null;
			if ( Nitida_Images_Variants::pending( $id, $formats ) ) {
				// Position first: an image that kills PHP is not picked again (see guarded_convert).
				$state = self::merge_progress( $state, 'server', false, $aborted, $halt );
				if ( $aborted ) {
					return $state; // Reset, or another run: this one is over.
				}
				if ( $halt ) {
					$state['leases'][ $id ] = time(); // Paused while we were picking: do it after the resume.
					$dirty                  = true;
					break;
				}
				$res = self::guarded_convert( $id, $formats, $deadline );
			}
			if ( $res && ! empty( $res['left'] ) ) {
				$state['leases'][ $id ] = time(); // Out of time inside this attachment: the rest is next.
				$dirty                  = true;
				break;
			}
			self::finish_attachment( $state, $id );
			$dirty = true;
			if ( microtime( true ) >= $deadline || Nitida_Images_Engine_Server::memory_pressure() ) {
				break;
			}
		}
		$done = $exhausted && ! $state['leases'];
		if ( $dirty || $done ) {
			$state = self::merge_progress( $state, 'server', $done, $aborted, $halt );
		}
		return $state;
	}
}
