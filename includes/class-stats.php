<?php
/**
 * Savings numbers for the admin screen, read from the per-attachment records.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Totals over every "_nitida_images" record. Cached in a transient; flushed when a copy is saved or restored.
 */
final class Nitida_Images_Stats {

	const TRANSIENT = 'nitida_images_stats';

	/** Records read per query. */
	const PAGE = 500;

	/**
	 * @return array{images:int,optimized:int,files:int,bytes_before:int,bytes_after:int,saved:int,saved_pct:float,by_format:array<string,array{files:int,before:int,after:int}>,errors:int}
	 */
	public static function summary() {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['bytes_after'] ) ) {
			return $cached;
		}
		$stats = self::compute();
		// An hour at most: errors recorded by the browser engine do not flush the cache.
		set_transient( self::TRANSIENT, $stats, HOUR_IN_SECONDS );
		return $stats;
	}

	/** Drops the cached numbers. */
	public static function flush() {
		delete_transient( self::TRANSIENT );
	}

	/** @return array<string,mixed> */
	private static function compute() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s per MIME type, passed as one array; the result is cached in a transient by summary().
		$mimes = Nitida_Images_Variants::SOURCE_MIMES;
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type IN (" . implode( ',', array_fill( 0, count( $mimes ), '%s' ) ) . ')',
				$mimes
			)
		);

		$optimized = 0;
		$files     = 0;
		$before    = 0;
		$after     = 0;
		$errors    = 0;
		$by_format = array();
		foreach ( Nitida_Images_Variants::FORMATS as $format ) {
			$by_format[ $format ] = array( 'files' => 0, 'before' => 0, 'after' => 0 );
		}

		// Only records of JPEG/PNG attachments that exist: a record left on a deleted post or on another type must
		// not count. A post can also carry the record twice (two workers saving at once); count it once.
		$marks = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );
		$last  = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = 'attachment' AND p.post_mime_type IN ($marks) AND pm.post_id > %d ORDER BY pm.post_id ASC LIMIT %d",
					array_merge( array( Nitida_Images_Variants::META ), $mimes, array( $last, self::PAGE ) )
				)
			);
			$seen = array();
			foreach ( (array) $rows as $row ) {
				$last = (int) $row->post_id;
				if ( isset( $seen[ $last ] ) ) {
					continue;
				}
				$seen[ $last ] = true;
				$meta = maybe_unserialize( $row->meta_value );
				if ( ! is_array( $meta ) || empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
					continue;
				}
				$any_done = false;
				foreach ( $meta['sizes'] as $formats ) {
					if ( ! is_array( $formats ) ) {
						continue;
					}
					foreach ( $formats as $format => $entry ) {
						$status = is_array( $entry ) && isset( $entry['status'] ) ? $entry['status'] : '';
						if ( 'error' === $status ) {
							++$errors;
						}
						if ( 'done' !== $status || ! isset( $by_format[ $format ] ) ) {
							continue;
						}
						$any_done = true;
						$src      = isset( $entry['src'] ) ? max( 0, (int) $entry['src'] ) : 0;
						$bytes    = isset( $entry['bytes'] ) ? max( 0, (int) $entry['bytes'] ) : 0;
						++$files;
						$before += $src;
						$after  += $bytes;
						++$by_format[ $format ]['files'];
						$by_format[ $format ]['before'] += $src;
						$by_format[ $format ]['after']  += $bytes;
					}
				}
				if ( $any_done ) {
					++$optimized;
				}
			}
		} while ( is_array( $rows ) && count( $rows ) >= self::PAGE );

		$optimized = min( $optimized, $total );
		$saved     = max( 0, $before - $after );
		// phpcs:enable
		return array(
			'images'       => $total,
			'optimized'    => $optimized,
			'files'        => $files,
			'bytes_before' => $before,
			'bytes_after'  => $after,
			'saved'        => $saved,
			'saved_pct'    => $before > 0 ? round( $saved / $before * 100, 1 ) : 0.0,
			'by_format'    => $by_format,
			'errors'       => $errors,
		);
	}
}
