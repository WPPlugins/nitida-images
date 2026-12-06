<?php
/**
 * REST API (nitida-images/v1): bulk control, variant upload from the browser engine, per-attachment actions.
 *
 * Cookie authentication needs the X-WP-Nonce header; core enforces that, there is no second nonce scheme here.
 * The upload route never takes a path or a file name from the client: the target comes from the attachment.
 *
 * @package NitidaImages
 */

defined( 'ABSPATH' ) || exit;

/**
 * Routes and their permission callbacks.
 */
final class Nitida_Images_Rest {

	const NAMESPACE_ = 'nitida-images/v1';

	public static function register_routes() {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
				'validate_callback' => array( __CLASS__, 'validate_id' ),
			),
		);

		register_rest_route(
			self::NAMESPACE_,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_status' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_,
			'/bulk',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'bulk' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'action' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'start', 'pause', 'resume', 'reset' ),
					),
					'engine' => array(
						'type' => 'string',
						'enum' => array( 'browser', 'server' ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_,
			'/bulk/jobs',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'bulk_jobs' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'limit' => array(
						'type'    => 'integer',
						'default' => 4,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_,
			'/bulk/tick',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'bulk_tick' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_,
			'/attachments/(?P<id>\d+)/variant',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'upload_variant' ),
				'permission_callback' => array( __CLASS__, 'can_edit_attachment' ),
				'args'                => array_merge(
					$id_arg,
					array(
						'size'   => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 100,
						),
						'format' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => Nitida_Images_Variants::FORMATS,
						),
						'q'      => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
						),
					)
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_,
			'/attachments/(?P<id>\d+)/complete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'complete' ),
				'permission_callback' => array( __CLASS__, 'can_edit_attachment' ),
				'args'                => array_merge(
					$id_arg,
					array(
						'results' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					)
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_,
			'/attachments/(?P<id>\d+)/convert',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'convert' ),
				'permission_callback' => array( __CLASS__, 'can_edit_attachment' ),
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			self::NAMESPACE_,
			'/attachments/(?P<id>\d+)/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'restore' ),
				'permission_callback' => array( __CLASS__, 'can_edit_attachment' ),
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			self::NAMESPACE_,
			'/restore-all',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'restore_all' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'args'                => array(
					'limit' => array(
						'type'    => 'integer',
						'default' => 50,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_,
			'/delivery/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'delivery_test' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/* ------------------------------------------------------------ permissions */

	public static function validate_id( $value ) {
		return is_numeric( $value ) && (int) $value > 0;
	}

	/** Bulk screen, settings and library-wide actions. */
	public static function can_manage() {
		return current_user_can( Nitida_Images_Settings::capability() );
	}

	/**
	 * Per attachment: the user must be allowed to upload and to edit this very attachment. A missing attachment is
	 * a 404 for those who may upload (the other checks cannot say anything about an ID that does not exist).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public static function can_edit_attachment( $request ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return false;
		}
		$id   = (int) $request->get_param( 'id' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'nt_not_found', __( 'Attachment not found.', 'nitida-images' ), array( 'status' => 404 ) );
		}
		return current_user_can( 'edit_post', $id );
	}

	/* --------------------------------------------------------------- handlers */

	public static function get_status() {
		return rest_ensure_response(
			array(
				'bulk'     => Nitida_Images_Queue::bulk_state(),
				'stats'    => Nitida_Images_Stats::summary(),
				'env'      => Nitida_Images_Environment::summary(),
				'delivery' => Nitida_Images_Delivery::state(),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request: action, engine.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function bulk( $request ) {
		$action = (string) $request->get_param( 'action' );
		switch ( $action ) {
			case 'start':
				$engine = (string) $request->get_param( 'engine' );
				if ( ! in_array( $engine, array( 'browser', 'server' ), true ) ) {
					// No engine given: follow the setting; "auto" means the browser when the site can offer it.
					$setting = Nitida_Images_Settings::get( 'engine' );
					$engine  = ( 'browser' === $setting || ( 'auto' === $setting && Nitida_Images_Environment::browser_engine_available() ) ) ? 'browser' : 'server';
				}
				$state = Nitida_Images_Queue::bulk_start( $engine );
				break;
			case 'pause':
				$state = Nitida_Images_Queue::bulk_pause();
				break;
			case 'resume':
				$state = Nitida_Images_Queue::bulk_resume();
				break;
			case 'reset':
				$state = Nitida_Images_Queue::bulk_reset();
				break;
			default:
				return new WP_Error( 'nt_action', __( 'Unknown action.', 'nitida-images' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( $state );
	}

	public static function bulk_jobs( $request ) {
		$limit = max( 1, min( 8, (int) $request->get_param( 'limit' ) ) );
		return rest_ensure_response( Nitida_Images_Queue::claim_jobs( $limit ) );
	}

	public static function bulk_tick() {
		return rest_ensure_response( Nitida_Images_Queue::tick() );
	}

	/**
	 * Takes the converted file the browser engine made. The request carries the raw bytes in the body; the size
	 * name and format come from the query. The sidecar path is built from the attachment, never from the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function upload_variant( $request ) {
		$id     = (int) $request->get_param( 'id' );
		$size   = $request->get_param( 'size' );
		$format = $request->get_param( 'format' );
		if ( ! is_string( $size ) || '' === $size || strlen( $size ) > 100 || ! is_string( $format ) ) {
			return new WP_Error( 'nt_params', __( 'The size or format is missing.', 'nitida-images' ), array( 'status' => 400 ) );
		}
		// Refuse by the declared length first, so an oversized body is not processed any further.
		$max = (int) apply_filters( 'nitida_images_max_variant_bytes', (int) wp_max_upload_size() );
		if ( $max <= 0 ) {
			$max = (int) wp_max_upload_size(); // The filter cannot switch the limit off.
		}
		$len = (int) $request->get_header( 'content_length' );
		if ( $len > $max ) {
			return self::too_large();
		}
		$body = $request->get_body();
		if ( ! is_string( $body ) || '' === $body ) {
			return new WP_Error( 'nt_empty', __( 'The request has no file.', 'nitida-images' ), array( 'status' => 400 ) );
		}
		// The header may be missing or wrong (chunked uploads, a lying client): the real length counts too.
		if ( strlen( $body ) > $max ) {
			return self::too_large();
		}
		// The quality the worker reports (an add-on worker may search its own); only recorded, never trusted for anything else.
		$q   = (int) $request->get_param( 'q' );
		$res = Nitida_Images_Variants::accept( $id, $size, $format, $body, 'browser', $q >= 1 && $q <= 100 ? $q : 0 );
		return is_wp_error( $res ) ? $res : rest_ensure_response( $res );
	}

	private static function too_large() {
		return new WP_Error( 'nt_too_large', __( 'The file is larger than the upload limit.', 'nitida-images' ), array( 'status' => 413 ) );
	}

	/**
	 * The browser lists what it did not upload (output larger, encoder failed).
	 *
	 * @param WP_REST_Request $request Request: results.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function complete( $request ) {
		$results = $request->get_param( 'results' );
		$results = is_array( $results ) ? $results : array();
		if ( count( $results ) > 100 ) {
			return new WP_Error( 'nt_too_many', __( 'Too many results in one request.', 'nitida-images' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( Nitida_Images_Queue::complete( (int) $request->get_param( 'id' ), $results ) );
	}

	/** Converts one attachment now with the server engine (media library button). */
	public static function convert( $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( ! array_filter( Nitida_Images_Settings::formats(), array( 'Nitida_Images_Environment', 'server_supports' ) ) ) {
			return new WP_Error( 'nt_unsupported', __( 'This server cannot write WebP or AVIF files.', 'nitida-images' ), array( 'status' => 400 ) );
		}
		// Authors may convert their own images, but not run encodes on demand: the background run does it, one at a
		// time. A user who manages the plugin converts now, under the queue lock (one server conversion at a time).
		if ( ! current_user_can( Nitida_Images_Settings::capability() ) ) {
			Nitida_Images_Queue::add( $id );
			return rest_ensure_response(
				array(
					'status'    => Nitida_Images_Variants::status( $id ),
					'queued'    => true,
					'result'    => array(),
					'saved_pct' => self::saved_pct( $id ),
				)
			);
		}
		if ( ! Nitida_Images_Queue::lock() ) {
			return new WP_Error( 'nt_busy', __( 'A conversion is running on your server. Try again in a minute.', 'nitida-images' ), array( 'status' => 409 ) );
		}
		try {
			$budget = Nitida_Images_Queue::budget();
			$result = Nitida_Images_Engine_Server::convert_attachment( $id, null, $budget > 0 ? microtime( true ) + $budget : 0 );
		} finally {
			Nitida_Images_Queue::unlock();
		}
		return rest_ensure_response(
			array(
				'status'    => Nitida_Images_Variants::status( $id ),
				'result'    => $result,
				'saved_pct' => self::saved_pct( $id ),
			)
		);
	}

	/**
	 * Percent saved for one attachment: over the done entries, 100 * (1 - sum of sidecar bytes / sum of source bytes).
	 * Zero when nothing is done.
	 *
	 * @param int $id Attachment ID.
	 * @return float
	 */
	public static function saved_pct( $id ) {
		$src   = 0;
		$bytes = 0;
		$m     = Nitida_Images_Variants::get_meta( $id );
		foreach ( $m['sizes'] as $formats ) {
			foreach ( (array) $formats as $e ) {
				if ( is_array( $e ) && isset( $e['status'] ) && 'done' === $e['status'] ) {
					$src   += isset( $e['src'] ) ? (int) $e['src'] : 0;
					$bytes += isset( $e['bytes'] ) ? (int) $e['bytes'] : 0;
				}
			}
		}
		return $src > 0 ? round( max( 0, 100 * ( 1 - $bytes / $src ) ), 1 ) : 0.0;
	}

	public static function restore( $request ) {
		$id      = (int) $request->get_param( 'id' );
		$removed = Nitida_Images_Restore::restore_attachment( $id );
		return rest_ensure_response(
			array(
				'status'    => Nitida_Images_Variants::status( $id ),
				'removed'   => (int) $removed,
				'saved_pct' => self::saved_pct( $id ),
			)
		);
	}

	public static function restore_all( $request ) {
		$limit = max( 1, min( 200, (int) $request->get_param( 'limit' ) ) );
		return rest_ensure_response( Nitida_Images_Restore::restore_batch( $limit ) );
	}

	public static function delivery_test() {
		Nitida_Images_Delivery::setup( true );
		return rest_ensure_response( Nitida_Images_Delivery::state() );
	}
}
