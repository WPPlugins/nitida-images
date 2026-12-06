<?php
/**
 * Restore: removes the WebP/AVIF copies of an attachment, or of all attachments. Only copies we wrote (the record
 * says so) are deleted; a file another plugin made under the same name is left alone.
 *
 * Only sidecars are deleted, and only through Nitida_Images_Variants::delete(). An original is never touched:
 * delete() refuses every name that is not "<image>.jpg|jpeg|png.webp|avif".
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Per attachment and bulk restore.
 */
final class Nitida_Images_Restore {

	/** Hard cap for one batch, so a request cannot run for minutes. */
	const MAX_BATCH = 1000;

	/** Option: last attachment ID of the previous restore_batch() call (restore-all walks forward). */
	const CURSOR = 'nitida_images_restore_cursor';

	public static function register() {
		// Fires before WordPress deletes the files, while the metadata is still readable.
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ), 10, 1 );
		// The image editor saves photo-e<time>.jpg and only updates the metadata: the copies of the old name must go.
		add_filter( 'wp_update_attachment_metadata', array( __CLASS__, 'on_update_metadata' ), 20, 2 );
		// A new or removed copy changes the numbers on the screen.
		add_action( 'nitida_images_variant_saved', array( 'Nitida_Images_Stats', 'flush' ) );
	}

	/**
	 * @param int $id Attachment ID.
	 */
	public static function on_delete_attachment( $id ) {
		// The image is going away: copies we took over from another plugin go too, or they stay public.
		self::restore_attachment_detail( $id, true );
		self::delete_leftover_copies( $id );
	}

	/**
	 * Copies without a record (another plugin's, or ours from before the record) named after a file of the image
	 * that is being deleted: "<file>.webp" and "<file>.avif" next to the original, the full size, every size and
	 * the image editor's backups. Once the image is gone they would stay public under their own URL. A file that is
	 * itself an attachment (an upload named like a copy) is never touched.
	 *
	 * @param int $id Attachment ID (still in the database: delete_attachment runs first).
	 * @return int Files removed.
	 */
	public static function delete_leftover_copies( $id ) {
		$file = get_attached_file( (int) $id, true );
		if ( ! $file ) {
			return 0;
		}
		$dir   = dirname( wp_normalize_path( (string) $file ) );
		$meta  = wp_get_attachment_metadata( (int) $id, true );
		$names = array_values( self::names_of( $meta ) );
		$names[] = wp_basename( (string) $file );
		if ( is_array( $meta ) && ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
			$names[] = wp_basename( $meta['original_image'] );
		}
		$backup = get_post_meta( (int) $id, '_wp_attachment_backup_sizes', true );
		foreach ( is_array( $backup ) ? $backup : array() as $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) && is_string( $size['file'] ) ) {
				$names[] = wp_basename( $size['file'] );
			}
		}
		// A file shared with another attachment (a translation plugin's copy of the image): its copies stay, they
		// serve the other attachment too.
		if ( self::file_referenced( wp_normalize_path( (string) $file ), (int) $id, true ) ) {
			return 0;
		}
		$removed = 0;
		foreach ( array_unique( $names ) as $name ) {
			if ( ! Nitida_Images_Variants::is_source_name( $name ) ) {
				continue;
			}
			foreach ( Nitida_Images_Variants::FORMATS as $format ) {
				$copy = $dir . '/' . $name . '.' . $format;
				if ( ! is_file( $copy ) || is_link( $copy ) || ! Nitida_Images_Variants::is_safe_path( $copy ) || Nitida_Images_Variants::is_attachment_file( $copy ) || self::file_referenced( $copy ) ) {
					continue;
				}
				wp_delete_file( $copy );
				if ( ! file_exists( $copy ) ) {
					++$removed;
				}
			}
		}
		return $removed;
	}

	/**
	 * Does any attachment name this file? Its current file (_wp_attached_file), the original before scaling or an
	 * image editor backup (both by name, in that attachment's folder). An old upload named like a copy
	 * ("photo.jpg.webp") that was edited later is no longer the current file, but it is still someone's original
	 * and the source of "Restore image". Asked fresh, without a cache or a limit; when the answer is unclear the
	 * file counts as named (it is kept).
	 *
	 * @param string $path       Absolute path.
	 * @param int    $except     Attachment whose own entries do not count.
	 * @param bool   $files_only Only _wp_attached_file (another attachment shares the file).
	 */
	private static function file_referenced( $path, $except = 0, $files_only = false ) {
		global $wpdb;
		$name = wp_basename( (string) $path );
		$here = realpath( dirname( (string) $path ) );
		if ( '' === $name || false === $here || ! isset( $wpdb->postmeta ) ) {
			return true;
		}
		$here = wp_normalize_path( $here );
		$keys = $files_only ? "'_wp_attached_file'" : "'_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes'";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a fresh answer before a delete; the key list is a constant.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ({$keys}) AND meta_value LIKE %s", '%' . $wpdb->esc_like( $name ) . '%' ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return true; // get_results() gives array() on a database error too: the file is kept.
		}
		$uploads = wp_upload_dir( null, false );
		$base    = empty( $uploads['basedir'] ) ? '' : trailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) );
		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( (int) $row['post_id'] === (int) $except ) {
				continue;
			}
			$value = (string) $row['meta_value'];
			if ( '_wp_attached_file' === $row['meta_key'] ) {
				$abs = wp_normalize_path( $value );
				$abs = path_is_absolute( $abs ) ? $abs : $base . ltrim( $abs, '/' );
				if ( 0 === strcasecmp( wp_basename( $abs ), $name ) && self::same_dir( dirname( $abs ), $here ) ) {
					return true;
				}
				continue;
			}
			// In serialized metadata a file name stands alone ("photo.jpg.webp") or ends a path (".../photo.jpg.webp").
			if ( false === stripos( $value, '"' . $name . '"' ) && false === stripos( $value, '/' . $name . '"' ) ) {
				continue;
			}
			$other = get_attached_file( (int) $row['post_id'], true );
			if ( ! $other || self::same_dir( dirname( wp_normalize_path( (string) $other ) ), $here ) ) {
				return true; // Same folder, or an attachment whose folder cannot be told: keep.
			}
		}
		return false;
	}

	/** Same folder? Case-insensitive, so a case-insensitive file system cannot slip past. */
	private static function same_dir( $a, $real_b ) {
		$real_a = realpath( (string) $a );
		return false !== $real_a && 0 === strcasecmp( untrailingslashit( wp_normalize_path( $real_a ) ), untrailingslashit( (string) $real_b ) );
	}

	/**
	 * A source file got a new name (image editor, a plugin that renames files): the copies of the old name are
	 * removed and their entries dropped, and the attachment is queued again when automatic conversion is on.
	 *
	 * @param mixed $data New attachment metadata (returned unchanged).
	 * @param int   $id   Attachment ID.
	 * @return mixed
	 */
	public static function on_update_metadata( $data, $id = 0 ) {
		$id = (int) $id;
		if ( $id <= 0 || ! is_array( $data ) ) {
			return $data;
		}
		$meta = Nitida_Images_Variants::get_meta( $id );
		if ( ! $meta['sizes'] ) {
			return $data;
		}
		$file = get_attached_file( $id );
		if ( ! $file ) {
			return $data;
		}
		$dir = dirname( wp_normalize_path( (string) $file ) );
		$was = self::names_of( wp_get_attachment_metadata( $id ) ); // Still the stored metadata.
		$now = self::names_of( $data );
		$kept    = $meta['sizes'];
		$changed = false;
		foreach ( $meta['sizes'] as $size => $formats ) {
			if ( ! is_array( $formats ) ) {
				continue;
			}
			foreach ( $formats as $format => $entry ) {
				$old = is_array( $entry ) && isset( $entry['file'] ) && Nitida_Images_Variants::is_source_name( $entry['file'] ) ? $entry['file'] : ( isset( $was[ $size ] ) ? $was[ $size ] : '' );
				$new = isset( $now[ $size ] ) ? $now[ $size ] : '';
				if ( '' === $old || $old === $new ) {
					continue;
				}
				$changed = true;
				$sidecar = Nitida_Images_Variants::sidecar_path( $dir . '/' . $old, (string) $format );
				$mine    = Nitida_Images_Variants::owns( $id, (string) $size, (string) $format, $meta ); // A taken-over copy is left alone.
				if ( $mine && '' !== $sidecar && file_exists( $sidecar ) && ! Nitida_Images_Variants::is_attachment_file( $sidecar ) && ! Nitida_Images_Variants::delete( $sidecar ) ) {
					continue; // Could not be deleted: keep the entry, so a restore can try again.
				}
				unset( $kept[ $size ][ $format ] );
				if ( ! $kept[ $size ] ) {
					unset( $kept[ $size ] );
				}
			}
		}
		if ( ! $changed ) {
			return $data;
		}
		if ( $kept ) {
			update_post_meta( $id, Nitida_Images_Variants::META, array( 'sizes' => $kept, 'updated' => time() ) );
		} else {
			Nitida_Images_Variants::clear_meta( $id );
		}
		Nitida_Images_Stats::flush();
		if ( Nitida_Images_Settings::get( 'auto_convert' ) && class_exists( 'Nitida_Images_Queue' ) ) {
			Nitida_Images_Queue::add( $id );
		}
		return $data;
	}

	/**
	 * Size name => bare file name, from attachment metadata ("full" is the main file).
	 *
	 * @param mixed $data Attachment metadata.
	 * @return array<string,string>
	 */
	private static function names_of( $data ) {
		$out = array();
		if ( ! is_array( $data ) ) {
			return $out;
		}
		if ( ! empty( $data['file'] ) && is_string( $data['file'] ) ) {
			$out['full'] = wp_basename( $data['file'] );
		}
		if ( ! empty( $data['sizes'] ) && is_array( $data['sizes'] ) ) {
			foreach ( $data['sizes'] as $name => $size ) {
				if ( is_array( $size ) && ! empty( $size['file'] ) && is_string( $size['file'] ) && Nitida_Images_Variants::is_source_name( $size['file'] ) ) {
					$out[ (string) $name ] = $size['file'];
				}
			}
		}
		return $out;
	}

	/**
	 * Removes the sidecars we wrote for an attachment (see restore_attachment_detail()).
	 *
	 * @param int $id Attachment ID.
	 * @return int Number of files removed.
	 */
	public static function restore_attachment( $id ) {
		$res = self::restore_attachment_detail( $id );
		return $res['removed'];
	}

	/**
	 * Removes the sidecars of an attachment that the record says we wrote (Variants::owns), clears the record and
	 * takes the ID out of the queue. A file with no record, or one the record does not call done, may belong to
	 * another plugin and is left alone. When a file we own cannot be deleted its entry stays in the record, so a
	 * later restore can try again.
	 *
	 * @param int  $id           Attachment ID.
	 * @param bool $with_adopted Also delete copies taken over from another plugin (the attachment is deleted).
	 * @return array{removed:int,failed:bool} removed = files deleted, failed = some file we own is still there.
	 */
	public static function restore_attachment_detail( $id, $with_adopted = false ) {
		$id      = (int) $id;
		$removed = 0;
		$kept    = array();
		$meta    = Nitida_Images_Variants::get_meta( $id );
		$paths   = self::size_paths( $id );
		$file    = get_attached_file( $id );
		$dir     = $file ? dirname( wp_normalize_path( (string) $file ) ) : '';
		foreach ( $meta['sizes'] as $size => $formats ) {
			if ( ! is_array( $formats ) ) {
				continue;
			}
			foreach ( $formats as $format => $entry ) {
				$ours = Nitida_Images_Variants::owns( $id, $size, $format, $meta ) || ( $with_adopted && Nitida_Images_Variants::has( $id, $size, $format, $meta ) );
				// The name the copy was made for (an edit may have renamed the source since), else today's name.
				$source = '' !== $dir && is_array( $entry ) && isset( $entry['file'] ) && Nitida_Images_Variants::is_source_name( $entry['file'] ) ? $dir . '/' . $entry['file'] : ( isset( $paths[ $size ] ) ? $paths[ $size ] : '' );
				if ( ! $ours || '' === $source ) {
					continue; // Not ours, or no path known for this size any more.
				}
				$sidecar = Nitida_Images_Variants::sidecar_path( $source, $format );
				if ( '' === $sidecar || ( ! file_exists( $sidecar ) && ! is_link( $sidecar ) ) ) {
					continue; // Already gone.
				}
				if ( Nitida_Images_Variants::is_attachment_file( $sidecar ) ) {
					continue; // Somebody's upload with a copy's name: never deleted as a copy.
				}
				if ( Nitida_Images_Variants::delete( $sidecar ) ) {
					++$removed;
				} else {
					$kept[ $size ][ $format ] = $entry;
				}
			}
		}
		if ( $kept ) {
			update_post_meta( $id, Nitida_Images_Variants::META, array( 'sizes' => $kept, 'updated' => time() ) );
		} else {
			Nitida_Images_Variants::clear_meta( $id );
		}
		self::dequeue( $id );
		Nitida_Images_Stats::flush();
		return array( 'removed' => $removed, 'failed' => (bool) $kept );
	}

	/**
	 * Restores up to $limit attachments that have a record. Walks forward from the last ID of the previous call, so
	 * an attachment that cannot be restored does not block the rest; at the end of the list it starts over.
	 * Stops new work first (bulk run, queue, cron). When no record is left: resets the bulk state, removes the
	 * delivery rules, sweeps leftover temp files and drops the stats cache.
	 *
	 * @param int $limit Attachments per call.
	 * @return array{removed:int,remaining:int,files:int,failed:int,rules_removed?:bool} removed = attachments restored,
	 *         remaining = records left (failures included), files = sidecars deleted, failed = attachments with a file
	 *         that could not be deleted. rules_removed only in the final response.
	 */
	public static function restore_batch( $limit = 50 ) {
		global $wpdb;
		$limit = max( 1, min( self::MAX_BATCH, (int) $limit ) );

		// A running bulk, the queue or a cron event would write new files while we delete.
		if ( class_exists( 'Nitida_Images_Queue' ) ) {
			Nitida_Images_Queue::bulk_pause();
		}
		update_option( 'nitida_images_queue', array(), false );
		wp_clear_scheduled_hook( 'nitida_images_process' );

		$cursor = (int) get_option( self::CURSOR, 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a walk over live records while they are being removed; caching would be wrong.
		$ids    = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d",
				Nitida_Images_Variants::META,
				$cursor,
				$limit
			)
		);
		$ids    = (array) $ids;
		$done   = 0;
		$files  = 0;
		$failed = 0;
		foreach ( $ids as $id ) {
			$res    = self::restore_attachment_detail( (int) $id );
			$files += $res['removed'];
			$cursor = (int) $id;
			if ( $res['failed'] ) {
				++$failed;
			} else {
				++$done;
			}
		}
		if ( count( $ids ) < $limit ) {
			delete_option( self::CURSOR ); // End of the list: the next call starts from the top.
		} else {
			update_option( self::CURSOR, $cursor, false );
		}

		$remaining = self::count_records();
		$out       = array(
			'removed'   => $done,
			'remaining' => $remaining,
			'files'     => $files,
			'failed'    => $failed,
		);
		if ( 0 === $remaining ) {
			delete_option( self::CURSOR );
			if ( class_exists( 'Nitida_Images_Queue' ) ) {
				Nitida_Images_Queue::bulk_reset();
			}
			$out['rules_removed'] = class_exists( 'Nitida_Images_Delivery' ) ? (bool) Nitida_Images_Delivery::remove_rules() : true;
			self::sweep_leftovers( microtime( true ) + 10 );
			Nitida_Images_Stats::flush();
		}
		return $out;
	}

	/** Attachments that still have a "_nitida_images" record. */
	public static function count_records() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live count while records are being removed.
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s", Nitida_Images_Variants::META )
		);
	}

	/**
	 * Deletes temp files that a crashed run left in uploads: our write temp files, the server engine's temp files
	 * and the delivery self-test pair. Exact name patterns only, no symlinks, nothing outside uploads.
	 *
	 * @param float $deadline microtime() value after which the sweep stops.
	 * @return int Files deleted.
	 */
	public static function sweep_leftovers( $deadline ) {
		$base = Nitida_Images_Variants::base_dir();
		if ( '' === $base || ! is_dir( $base ) ) {
			return 0;
		}
		$n    = 0;
		$dirs = new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS );
		if ( is_multisite() && is_main_site() ) {
			// uploads/sites/N belongs to the other sites of the network.
			$dirs = new RecursiveCallbackFilterIterator(
				$dirs,
				static function ( $file ) use ( $base ) {
					return ! ( $file->isDir() && wp_normalize_path( $file->getPathname() ) === $base . 'sites' );
				}
			);
		}
		$it = new RecursiveIteratorIterator( $dirs );
		foreach ( $it as $file ) {
			if ( microtime( true ) > $deadline ) {
				break;
			}
			if ( $file->isLink() || ! $file->isFile() || ! self::is_leftover_name( $file->getFilename() ) ) {
				continue;
			}
			$path = wp_normalize_path( $file->getPathname() );
			if ( Nitida_Images_Variants::is_safe_path( $path ) ) {
				wp_delete_file( $path );
				$n += file_exists( $path ) ? 0 : 1;
			}
		}
		return $n;
	}

	/**
	 * Is this file name one of our temp names?
	 * - ".<name>.<8 chars>.tmp": Variants::write_atomic, the .htaccess writer.
	 * - ".<name>.<rand>.tmp.webp|avif": the server engine.
	 * - "nt-selftest-<10 chars>.jpg" and its ".webp": the delivery self-test.
	 *
	 * @param string $name File name without a folder.
	 */
	public static function is_leftover_name( $name ) {
		return (bool) preg_match(
			'/^(\.[^\/]+\.[A-Za-z0-9]{8}\.tmp|\.[^\/]+\.[A-Za-z0-9]+\.tmp\.(webp|avif)|nt-selftest-[a-z0-9]{10}\.jpg(\.webp)?)$/',
			(string) $name
		);
	}

	/**
	 * Size name => path of its source file, from the files on disk plus the names in the attachment metadata (the
	 * original may be gone while its sidecar is not). Only bare file names next to the main file are used.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string,string>
	 */
	private static function size_paths( $id ) {
		$paths = array();
		foreach ( Nitida_Images_Variants::sources( $id ) as $size => $src ) {
			$paths[ $size ] = $src['path'];
		}
		$file = get_attached_file( $id );
		if ( $file ) {
			$file = wp_normalize_path( $file );
			if ( ! isset( $paths['full'] ) ) {
				$paths['full'] = $file;
			}
			$meta = wp_get_attachment_metadata( $id );
			if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $name => $size ) {
					if ( ! isset( $paths[ $name ] ) && is_array( $size ) && ! empty( $size['file'] ) && is_string( $size['file'] ) && wp_basename( $size['file'] ) === $size['file'] ) {
						$paths[ (string) $name ] = dirname( $file ) . '/' . $size['file'];
					}
				}
			}
		}
		return $paths;
	}

	/** Takes an attachment out of the conversion queue. */
	private static function dequeue( $id ) {
		$queue = get_option( 'nitida_images_queue', array() );
		if ( ! is_array( $queue ) || ! in_array( $id, array_map( 'intval', $queue ), true ) ) {
			return;
		}
		$queue = array_values(
			array_filter(
				$queue,
				static function ( $queued ) use ( $id ) {
					return (int) $queued !== $id;
				}
			)
		);
		update_option( 'nitida_images_queue', $queue, false );
	}
}
