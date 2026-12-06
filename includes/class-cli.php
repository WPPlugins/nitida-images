<?php
/**
 * WP-CLI commands: wp nitida-images optimize | status | restore.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Convert and restore images from the command line (server engine).
 */
final class Nitida_Images_Cli {

	public static function register() {
		if ( class_exists( 'WP_CLI' ) ) {
			WP_CLI::add_command( 'nitida-images', __CLASS__ );
		}
	}

	/**
	 * Converts JPEG and PNG images to WebP and AVIF with the server engine. Originals are never changed.
	 *
	 * ## OPTIONS
	 *
	 * [--id=<id>]
	 * : Convert one attachment.
	 *
	 * [--limit=<n>]
	 * : Stop after this many images that had work to do.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nitida-images optimize
	 *     wp nitida-images optimize --id=123
	 *     wp nitida-images optimize --limit=200
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Named arguments.
	 */
	public function optimize( $args, $assoc_args ) {
		$formats = Nitida_Images_Settings::formats();
		$usable  = array_values( array_filter( $formats, array( 'Nitida_Images_Environment', 'server_supports' ) ) );
		if ( ! $usable ) {
			WP_CLI::error( __( 'This server cannot write WebP or AVIF files. Use the browser engine in the admin screen instead.', 'nitida-images' ) );
		}
		if ( count( $usable ) < count( $formats ) ) {
			WP_CLI::warning( __( 'This server cannot write every selected format. The others are skipped.', 'nitida-images' ) );
		}

		$id = isset( $assoc_args['id'] ) ? absint( $assoc_args['id'] ) : 0;
		if ( isset( $assoc_args['id'] ) ) {
			if ( ! $id || ! Nitida_Images_Variants::sources( $id ) ) {
				WP_CLI::error( __( 'This is not a JPEG or PNG attachment.', 'nitida-images' ) );
			}
			$res = Nitida_Images_Engine_Server::convert_attachment( $id );
			self::report( $res );
			return;
		}

		$limit  = isset( $assoc_args['limit'] ) ? absint( $assoc_args['limit'] ) : 0;
		$total  = Nitida_Images_Queue::count_total();
		$bar    = \WP_CLI\Utils\make_progress_bar( __( 'Optimizing images', 'nitida-images' ), $total );
		$sum    = array(
			'done'    => 0,
			'skipped' => 0,
			'errors'  => 0,
		);
		$worked = 0;
		$cursor = 0;
		$more   = true;
		while ( $more ) {
			$ids = Nitida_Images_Queue::ids_after( $cursor, 50 );
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $aid ) {
				$cursor = $aid;
				if ( Nitida_Images_Variants::pending( $aid, $formats ) ) {
					if ( $limit && $worked >= $limit ) {
						$more = false;
						break;
					}
					$res = Nitida_Images_Engine_Server::convert_attachment( $aid );
					foreach ( $sum as $k => $v ) {
						$sum[ $k ] = $v + $res[ $k ];
					}
					$worked++;
				}
				$bar->tick();
				if ( Nitida_Images_Engine_Server::memory_pressure() ) {
					WP_CLI::warning( __( 'PHP is close to its memory limit. Stopping here; run the command again to continue.', 'nitida-images' ) );
					$more = false;
					break;
				}
			}
		}
		$bar->finish();
		self::report( $sum );
	}

	/**
	 * Shows what has been converted and what the server can do.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nitida-images status
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Named arguments.
	 */
	public function status( $args, $assoc_args ) {
		$env   = Nitida_Images_Environment::summary();
		$stats = Nitida_Images_Stats::summary();
		$bulk  = Nitida_Images_Queue::bulk_state();
		$yes   = __( 'yes', 'nitida-images' );
		$no    = __( 'no', 'nitida-images' );

		WP_CLI::line( sprintf( /* translators: 1: editor name, 2: web server */ __( 'Server editor: %1$s, web server: %2$s', 'nitida-images' ), $env['editor'] ? $env['editor'] : __( 'none', 'nitida-images' ), $env['server'] ) );
		WP_CLI::line( sprintf( /* translators: 1: yes/no, 2: yes/no */ __( 'Server can write WebP: %1$s, AVIF: %2$s', 'nitida-images' ), $env['webp'] ? $yes : $no, $env['avif'] ? $yes : $no ) );
		WP_CLI::line( sprintf( /* translators: 1: optimized images, 2: all images */ __( 'Images optimized: %1$d of %2$d', 'nitida-images' ), (int) $stats['optimized'], (int) $stats['images'] ) );
		WP_CLI::line( sprintf( /* translators: 1: files, 2: saved size, 3: percent */ __( 'Files written: %1$d, saved: %2$s (%3$s%%)', 'nitida-images' ), (int) $stats['files'], size_format( (int) $stats['saved'] ), $stats['saved_pct'] ) );
		WP_CLI::line( sprintf( /* translators: %d: number of errors */ __( 'Errors: %d', 'nitida-images' ), (int) $stats['errors'] ) );
		WP_CLI::line( sprintf( /* translators: 1: bulk status, 2: engine */ __( 'Bulk run: %1$s (%2$s engine)', 'nitida-images' ), $bulk['status'], $bulk['engine'] ) );
	}

	/**
	 * Deletes the WebP and AVIF copies and the records. Originals are not touched.
	 *
	 * ## OPTIONS
	 *
	 * [--id=<id>]
	 * : Restore one attachment.
	 *
	 * [--all]
	 * : Restore every attachment.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nitida-images restore --id=123
	 *     wp nitida-images restore --all --yes
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Named arguments.
	 */
	public function restore( $args, $assoc_args ) {
		if ( isset( $assoc_args['id'] ) ) {
			$id = absint( $assoc_args['id'] );
			if ( ! $id ) {
				WP_CLI::error( __( 'Give a valid attachment ID.', 'nitida-images' ) );
			}
			$removed = Nitida_Images_Restore::restore_attachment( $id );
			/* translators: %d: number of files */
			WP_CLI::success( sprintf( _n( '%d file removed.', '%d files removed.', (int) $removed, 'nitida-images' ), (int) $removed ) );
			return;
		}
		if ( empty( $assoc_args['all'] ) ) {
			WP_CLI::error( __( 'Use --id=<id> or --all.', 'nitida-images' ) );
		}
		WP_CLI::confirm( __( 'Delete every WebP and AVIF copy made by Nitida Images? Your original images stay as they are.', 'nitida-images' ), $assoc_args );
		$removed = 0;
		$last    = -1;
		while ( true ) {
			$res      = Nitida_Images_Restore::restore_batch( 200 );
			$removed += (int) ( isset( $res['files'] ) ? $res['files'] : $res['removed'] ); // Files, as the message says.
			if ( (int) $res['remaining'] <= 0 ) {
				break;
			}
			if ( $last === (int) $res['remaining'] ) {
				WP_CLI::warning( __( 'Some images could not be restored. Stopping.', 'nitida-images' ) );
				break;
			}
			$last = (int) $res['remaining'];
		}
		/* translators: %d: number of files */
		WP_CLI::success( sprintf( _n( '%d file removed.', '%d files removed.', $removed, 'nitida-images' ), $removed ) );
	}

	/**
	 * @param array{done:int,skipped:int,errors:int} $res Counts.
	 */
	private static function report( array $res ) {
		$msg = sprintf(
			/* translators: 1: converted files, 2: skipped files, 3: errors */
			__( '%1$d converted, %2$d skipped, %3$d errors.', 'nitida-images' ),
			$res['done'],
			$res['skipped'],
			$res['errors']
		);
		if ( $res['errors'] > 0 ) {
			WP_CLI::warning( $msg );
		} else {
			WP_CLI::success( $msg );
		}
	}
}
