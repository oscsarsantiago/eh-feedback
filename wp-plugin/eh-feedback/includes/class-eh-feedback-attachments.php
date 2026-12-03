<?php
/**
 * Attachments (0.13.0): files people add to a ticket's text or to a comment, and pictures shown
 * inside that text.
 *
 *   POST /tickets/<id>/attachments                    Upload one file (raw bytes, query ?name=).
 *                                                     It starts "pending": only its uploader sees it.
 *   GET  /tickets/<id>/attachments/<aid>              The file (?download=1: always as a download).
 *   POST /tickets/<id>/attachments/<aid>/delete       Remove it (its uploader, or the team).
 *
 * A pending file becomes part of a comment or of the ticket's text when that comment is posted or
 * that text is saved with { attachments: [ids] } (claim()). Only the uploader's own pending files
 * of the same ticket can be claimed. Pending files nobody used are removed after a day.
 *
 * Who may see a file: the same people who may see what it belongs to. A file on a team-only
 * comment is team only (Eh_Feedback_Permissions::can_view_comment); a file on the ticket's text
 * follows can_view_ticket. Missing and "not yours" both answer 404.
 *
 * Files: the private folder (Eh_Feedback_Files), random names att-<32 hex>.<ext>, never a public
 * address. Allowed: PNG, JPEG, WebP, GIF pictures, PDF and plain text (.txt), up to MAX_BYTES each.
 * The bytes decide the type, never the browser's label or the file name. Pictures are served
 * inline (for <img>), everything else only as a download, always with nosniff and a sandbox policy.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Attachments.
 */
class Eh_Feedback_Attachments {

	/** Largest file (bytes). Also never more than PHP / WordPress accept (wp_max_upload_size). */
	const MAX_BYTES = 5242880;

	/** Most files on one comment or one ticket text, and most pending files per person per ticket. */
	const MAX_PER_ITEM = 10;

	/**
	 * Most bytes a client may upload in 24 hours (all their files together). The team has no
	 * daily limit. Change with the `eh_feedback_daily_upload_bytes` filter (0 = no limit).
	 */
	const DAILY_BYTES = 52428800;

	/** Unused pending files are removed after this many seconds. */
	const PENDING_TTL = 86400;

	/** Longest original file name kept (characters). */
	const MAX_NAME = 120;

	/** States of a row. */
	const STATE_PENDING = 'pending';
	const STATE_TICKET  = 'ticket';
	const STATE_COMMENT = 'comment';

	/**
	 * Allowed types: MIME type => stored extension.
	 *
	 * @return array<string,string>
	 */
	public static function types() {
		return array(
			'image/png'       => 'png',
			'image/jpeg'      => 'jpg',
			'image/webp'      => 'webp',
			'image/gif'       => 'gif',
			'application/pdf' => 'pdf',
			'text/plain'      => 'txt',
		);
	}

	/**
	 * Is this type a picture (shown inline)?
	 *
	 * @param string $type MIME type.
	 * @return bool
	 */
	public static function is_image( $type ) {
		return 0 === strpos( (string) $type, 'image/' ) && isset( self::types()[ $type ] );
	}

	/**
	 * The biggest file accepted on this site.
	 *
	 * @return int
	 */
	public static function max_bytes() {
		$wp = function_exists( 'wp_max_upload_size' ) ? (int) wp_max_upload_size() : 0;
		return $wp > 0 ? min( self::MAX_BYTES, $wp ) : self::MAX_BYTES;
	}

	/**
	 * The daily upload limit for clients (bytes; 0 = no limit).
	 *
	 * @return int
	 */
	public static function daily_bytes() {
		/**
		 * Most bytes a client may upload in 24 hours. 0 turns the limit off.
		 *
		 * @param int $bytes Default DAILY_BYTES (50 MB).
		 */
		return max( 0, (int) apply_filters( 'eh_feedback_daily_upload_bytes', self::DAILY_BYTES ) );
	}

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Registers the routes (logged in + nonce + may use the dashboard; per-row checks in the handlers).
	 */
	public static function routes() {
		$id  = '(?P<id>[0-9a-fA-F-]{36})';
		$aid = '(?P<aid>[0-9a-fA-F-]{36})';
		$can = array( 'Eh_Feedback_Rest', 'can_read_files' );
		register_rest_route(
			Eh_Feedback_Rest::NS,
			'/tickets/' . $id . '/attachments',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_upload' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			Eh_Feedback_Rest::NS,
			'/tickets/' . $id . '/attachments/' . $aid,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route_file' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			Eh_Feedback_Rest::NS,
			'/tickets/' . $id . '/attachments/' . $aid . '/delete',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'route_delete' ),
				'permission_callback' => $can,
			)
		);
	}

	// ---------------------------------------------------------------- checks

	/**
	 * The real type of a file from its bytes, or '' when it is not one we take.
	 *
	 * @param string $bytes File contents.
	 * @return string MIME type or ''.
	 */
	public static function sniff( $bytes ) {
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return '';
		}
		$image = Eh_Feedback_Files::sniff( $bytes ); // PNG, JPEG, WebP: signature + PHP's image reader + size.
		if ( '' !== $image ) {
			return $image;
		}
		if ( 'GIF87a' === substr( $bytes, 0, 6 ) || 'GIF89a' === substr( $bytes, 0, 6 ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A broken image must give "no", not a PHP warning.
			$info = @getimagesizefromstring( $bytes );
			if ( is_array( $info ) && isset( $info[0], $info[1], $info[2] ) && IMAGETYPE_GIF === (int) $info[2]
				&& $info[0] >= 1 && $info[1] >= 1 && $info[0] * $info[1] <= Eh_Feedback_Files::MAX_PIXELS ) {
				return 'image/gif';
			}
			return '';
		}
		if ( '%PDF-' === substr( $bytes, 0, 5 ) ) {
			return 'application/pdf';
		}
		// Plain text: valid UTF-8, no NUL or other control characters except tab and line breaks.
		if ( 1 === preg_match( '//u', $bytes ) && 0 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $bytes ) ) {
			return 'text/plain';
		}
		return '';
	}

	/**
	 * A file name people can read: no folders, no control characters, at most MAX_NAME characters,
	 * and always ending in the extension of its real type.
	 *
	 * @param mixed  $raw  Name sent with the file.
	 * @param string $type Real MIME type.
	 * @return string
	 */
	public static function clean_name( $raw, $type ) {
		$ext  = self::types()[ $type ];
		$name = is_string( $raw ) && 1 === preg_match( '//u', $raw ) ? $raw : '';
		$name = (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', $name );
		$name = basename( str_replace( '\\', '/', $name ) );
		$name = trim( (string) preg_replace( '/[<>:"\/\\\\|?*]+/u', '-', $name ), " .\t" );
		$base = (string) preg_replace( '/\.[^.]*$/u', '', $name );
		if ( '' === $base ) {
			$base = 'file';
		}
		$base = mb_substr( $base, 0, self::MAX_NAME - strlen( $ext ) - 1 );
		return $base . '.' . $ext;
	}

	/**
	 * May this person see this attachment row (and its ticket)?
	 *
	 * @param int                      $uid    User ID.
	 * @param array<string,mixed>|null $row    Attachment row.
	 * @param array<string,mixed>|null $ticket The ticket it says it belongs to.
	 * @return bool
	 */
	public static function can_view( $uid, $row, $ticket ) {
		if ( ! is_array( $row ) || ! is_array( $ticket ) || (string) $row['ticket_id'] !== (string) $ticket['id'] ) {
			return false;
		}
		if ( ! Eh_Feedback_Permissions::can_view_ticket( $uid, $ticket ) ) {
			return false;
		}
		switch ( $row['state'] ) {
			case self::STATE_TICKET:
				return true;
			case self::STATE_COMMENT:
				return Eh_Feedback_Permissions::can_view_comment( $uid, Eh_Feedback_Store::get( 'comments', (string) $row['comment_id'] ), $ticket );
			case self::STATE_PENDING:
				return (int) $uid > 0 && (int) $row['uploader_id'] === (int) $uid;
		}
		return false; // Deny anything unknown.
	}

	/**
	 * An attachment as the board wants it (never the stored file name).
	 *
	 * @param array<string,mixed> $row Attachment row.
	 * @return array<string,mixed>
	 */
	public static function shape( $row ) {
		return array(
			'id'          => (string) $row['id'],
			'name'        => (string) $row['name'],
			'type'        => (string) $row['mime'],
			'size'        => (int) $row['bytes'],
			'image'       => self::is_image( (string) $row['mime'] ),
			'uploader_id' => Eh_Feedback_Board::uid_text( $row['uploader_id'] ),
		);
	}

	/**
	 * The files of a ticket's text and of its comments, grouped: 'ticket' => list, comment ID => list.
	 * Pending files are never listed here. The caller checks who may see the ticket and each comment.
	 *
	 * @param string $ticket_id Ticket UUID.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public static function grouped( $ticket_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE ticket_id = %s AND state IN (%s, %s) ORDER BY created_at ASC, id ASC LIMIT 2000',
				Eh_Feedback_Schema::table( 'attachments' ),
				$ticket_id,
				self::STATE_TICKET,
				self::STATE_COMMENT
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$key           = self::STATE_TICKET === $row['state'] ? 'ticket' : (string) $row['comment_id'];
			$out[ $key ][] = self::shape( $row );
		}
		return $out;
	}

	/**
	 * Files of a ticket's own text.
	 *
	 * @param string $ticket_id Ticket UUID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function of_ticket( $ticket_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id = %s AND state = %s ORDER BY created_at ASC, id ASC LIMIT 100', Eh_Feedback_Schema::table( 'attachments' ), $ticket_id, self::STATE_TICKET ),
			ARRAY_A
		);
		return array_map( array( __CLASS__, 'shape' ), (array) $rows );
	}

	/**
	 * Files of one comment.
	 *
	 * @param string $comment_id Comment UUID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function of_comment( $comment_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE comment_id = %s AND state = %s ORDER BY created_at ASC, id ASC LIMIT 100', Eh_Feedback_Schema::table( 'attachments' ), $comment_id, self::STATE_COMMENT ),
			ARRAY_A
		);
		return array_map( array( __CLASS__, 'shape' ), (array) $rows );
	}

	/**
	 * The `attachments` list sent with a comment or a text: a list of up to MAX_PER_ITEM IDs.
	 *
	 * @param array<string,mixed> $data Request body.
	 * @return string[]
	 * @throws Eh_Feedback_Http_Error 400 for anything else.
	 */
	public static function ids_from( $data ) {
		if ( ! array_key_exists( 'attachments', $data ) ) {
			return array();
		}
		$list = $data['attachments'];
		if ( ! is_array( $list ) || count( $list ) > self::MAX_PER_ITEM || array_values( $list ) !== $list ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_attachments' );
		}
		$ids = array();
		foreach ( $list as $one ) {
			if ( ! is_string( $one ) || ! Eh_Feedback_Store::is_uuid( strtolower( $one ) ) ) {
				throw new Eh_Feedback_Http_Error( 400, 'invalid_attachments' );
			}
			$ids[] = strtolower( $one );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Checks that every ID is this person's own pending file on this ticket (before saving anything).
	 *
	 * @param string[]            $ids    Attachment IDs.
	 * @param int                 $uid    User ID.
	 * @param array<string,mixed> $ticket Ticket row.
	 * @throws Eh_Feedback_Http_Error 400 when one is not.
	 */
	public static function check_claim( $ids, $uid, $ticket ) {
		foreach ( $ids as $aid ) {
			$row = Eh_Feedback_Store::get( 'attachments', $aid );
			if ( ! is_array( $row ) || self::STATE_PENDING !== $row['state'] || (int) $row['uploader_id'] !== (int) $uid || (int) $uid <= 0
				|| (string) $row['ticket_id'] !== (string) $ticket['id'] ) {
				throw new Eh_Feedback_Http_Error( 400, 'invalid_attachments' );
			}
		}
	}

	/**
	 * Makes pending files part of the ticket's text ($comment_id '') or of a comment. Only the
	 * person's own pending files of this ticket change (checked again in the UPDATE itself).
	 *
	 * @param string[]            $ids        Attachment IDs (checked with check_claim()).
	 * @param int                 $uid        User ID.
	 * @param array<string,mixed> $ticket     Ticket row.
	 * @param string              $comment_id Comment UUID, or '' for the ticket's text.
	 * @throws Eh_Feedback_Http_Error 400 when there would be too many, or one was taken meanwhile.
	 */
	public static function claim( $ids, $uid, $ticket, $comment_id = '' ) {
		global $wpdb;
		if ( array() === $ids ) {
			return;
		}
		$table = Eh_Feedback_Schema::table( 'attachments' );
		$state = '' === $comment_id ? self::STATE_TICKET : self::STATE_COMMENT;
		$have  = '' === $comment_id
			? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ticket_id = %s AND state = %s', $table, $ticket['id'], self::STATE_TICKET ) )
			: (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE comment_id = %s AND state = %s', $table, $comment_id, self::STATE_COMMENT ) );
		if ( $have + count( $ids ) > self::MAX_PER_ITEM ) {
			throw new Eh_Feedback_Http_Error( 400, 'too_many_attachments' );
		}
		foreach ( $ids as $aid ) {
			$changed = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET state = %s, comment_id = %s, updated_at = %s WHERE id = %s AND ticket_id = %s AND uploader_id = %d AND state = %s',
					$table,
					$state,
					$comment_id,
					Eh_Feedback_Store::now(),
					$aid,
					$ticket['id'],
					(int) $uid,
					self::STATE_PENDING
				)
			);
			if ( 1 !== $changed ) {
				throw new Eh_Feedback_Http_Error( 400, 'invalid_attachments' );
			}
		}
	}

	/**
	 * Removes rows and their files.
	 *
	 * @param array<int,array<string,mixed>> $rows Attachment rows.
	 */
	private static function remove_rows( $rows ) {
		global $wpdb;
		foreach ( (array) $rows as $row ) {
			$wpdb->delete( Eh_Feedback_Schema::table( 'attachments' ), array( 'id' => $row['id'] ) );
			Eh_Feedback_Files::delete( (string) $row['file'] ); // Only ever one of our own files (re-checked inside).
		}
	}

	/**
	 * Everything of a ticket (when the ticket is deleted).
	 *
	 * @param string $ticket_id Ticket UUID.
	 */
	public static function delete_for_ticket( $ticket_id ) {
		global $wpdb;
		self::remove_rows(
			$wpdb->get_results( $wpdb->prepare( 'SELECT id, file FROM %i WHERE ticket_id = %s', Eh_Feedback_Schema::table( 'attachments' ), $ticket_id ), ARRAY_A )
		);
	}

	/**
	 * Everything of one comment (a comment that could not be saved after all).
	 *
	 * @param string $comment_id Comment UUID.
	 */
	public static function delete_for_comment( $comment_id ) {
		global $wpdb;
		self::remove_rows(
			$wpdb->get_results( $wpdb->prepare( 'SELECT id, file FROM %i WHERE comment_id = %s AND state = %s', Eh_Feedback_Schema::table( 'attachments' ), $comment_id, self::STATE_COMMENT ), ARRAY_A )
		);
	}

	/**
	 * Hands a comment back its files as pending (a comment that could not be saved after all), so
	 * the person can post again with the same files.
	 *
	 * @param string $comment_id Comment UUID.
	 */
	public static function unclaim_comment( $comment_id ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET state = %s, comment_id = '' WHERE comment_id = %s AND state = %s",
				Eh_Feedback_Schema::table( 'attachments' ),
				self::STATE_PENDING,
				$comment_id,
				self::STATE_COMMENT
			)
		);
	}

	/**
	 * Removes pending files older than PENDING_TTL (a few at a time; runs with every upload).
	 */
	public static function clean_pending() {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::PENDING_TTL );
		self::remove_rows(
			$wpdb->get_results(
				$wpdb->prepare( 'SELECT id, file FROM %i WHERE state = %s AND created_at < %s LIMIT 20', Eh_Feedback_Schema::table( 'attachments' ), self::STATE_PENDING, $cutoff ),
				ARRAY_A
			)
		);
	}

	/**
	 * A comment became its own ticket ("New ticket from this"): its files are copied to the new
	 * ticket's text (new files, new IDs), and the text's picture references are pointed at the copies.
	 *
	 * @param string $comment_id Comment UUID.
	 * @param string $ticket_id  New ticket UUID.
	 * @param int    $uid        Who split it.
	 * @param string $body       The new ticket's text.
	 * @return string The text with picture references to the copies.
	 */
	public static function copy_to_ticket( $comment_id, $ticket_id, $uid, $body ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE comment_id = %s AND state = %s ORDER BY created_at ASC LIMIT 100', Eh_Feedback_Schema::table( 'attachments' ), $comment_id, self::STATE_COMMENT ),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$path = Eh_Feedback_Files::path( (string) $row['file'] );
			if ( '' === $path ) {
				continue;
			}
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Our own private file.
				$name   = Eh_Feedback_Files::store_attachment( (string) file_get_contents( $path ), (string) $row['mime'] );
				$new_id = Eh_Feedback_Store::insert(
					'attachments',
					array(
						'ticket_id'   => $ticket_id,
						'comment_id'  => '',
						'state'       => self::STATE_TICKET,
						'uploader_id' => (int) $row['uploader_id'] > 0 ? (int) $row['uploader_id'] : (int) $uid,
						'file'        => $name,
						'name'        => (string) $row['name'],
						'mime'        => (string) $row['mime'],
						'bytes'       => (int) $row['bytes'],
					)
				);
				$body   = str_replace( 'eh-att:' . $row['id'], 'eh-att:' . $new_id, $body );
			} catch ( RuntimeException $e ) {
				unset( $e ); // A file that cannot be copied is left out; the new ticket is still made.
			}
		}
		return $body;
	}

	// ---------------------------------------------------------------- routes

	/**
	 * POST /tickets/<id>/attachments?name=<file name>: the file's bytes as the body, with its type
	 * as Content-Type. Anyone who may comment on the ticket. 201 with the new (pending) attachment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_upload( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				if ( ! Eh_Feedback_Guard::hit( 'attachment_10m', 'u' . $uid ) ) {
					throw new Eh_Feedback_Http_Error( 429, 'rate_limited' );
				}
				$ticket = Eh_Feedback_Board::visible_ticket( $uid, $request );
				if ( ! Eh_Feedback_Permissions::can_post_comment( $uid, $ticket, Eh_Feedback_Permissions::VIS_CLIENT )
					&& ! Eh_Feedback_Permissions::can_post_comment( $uid, $ticket, Eh_Feedback_Permissions::VIS_MEMBERS ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$ct = $request->get_content_type();
				if ( ! is_array( $ct ) || ! isset( $ct['value'], self::types()[ $ct['value'] ] ) ) {
					throw new Eh_Feedback_Http_Error( 415, 'file_type_not_allowed' );
				}
				$bytes = (string) $request->get_body();
				if ( '' === $bytes ) {
					throw new Eh_Feedback_Http_Error( 400, 'empty_upload' );
				}
				if ( strlen( $bytes ) > self::max_bytes() ) {
					throw new Eh_Feedback_Http_Error( 413, 'file_too_large' );
				}
				// The real contents decide; the label must agree with them.
				$type = self::sniff( $bytes );
				if ( '' === $type || $type !== $ct['value'] ) {
					throw new Eh_Feedback_Http_Error( 415, 'file_type_not_allowed' );
				}
				self::clean_pending();
				$table = Eh_Feedback_Schema::table( 'attachments' );
				// Storage cap: clients may upload at most daily_bytes() in 24 hours (the team has none).
				$daily = self::daily_bytes();
				if ( $daily > 0 && ! Eh_Feedback_Permissions::is_team( $uid ) ) {
					$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
					$used  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(bytes),0) FROM %i WHERE uploader_id = %d AND created_at >= %s', $table, (int) $uid, $since ) );
					if ( $used + strlen( $bytes ) > $daily ) {
						throw new Eh_Feedback_Http_Error( 413, 'daily_upload_limit' );
					}
				}
				$pending = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ticket_id = %s AND uploader_id = %d AND state = %s', $table, $ticket['id'], (int) $uid, self::STATE_PENDING ) );
				if ( $pending >= self::MAX_PER_ITEM ) {
					throw new Eh_Feedback_Http_Error( 400, 'too_many_attachments' );
				}
				$file = Eh_Feedback_Files::store_attachment( $bytes, $type );
				try {
					$aid = Eh_Feedback_Store::insert(
						'attachments',
						array(
							'ticket_id'   => $ticket['id'],
							'comment_id'  => '',
							'state'       => self::STATE_PENDING,
							'uploader_id' => (int) $uid,
							'file'        => $file,
							'name'        => self::clean_name( $request->get_param( 'name' ), $type ),
							'mime'        => $type,
							'bytes'       => strlen( $bytes ),
						)
					);
				} catch ( RuntimeException $e ) {
					Eh_Feedback_Files::delete( $file );
					throw $e;
				}
				return array( self::shape( (array) Eh_Feedback_Store::get( 'attachments', $aid ) ), 201 );
			}
		);
	}

	/**
	 * The attachment of a request after every check, or a 404.
	 *
	 * @param int             $uid     User ID.
	 * @param WP_REST_Request $request Request.
	 * @return array{0:array<string,mixed>,1:array<string,mixed>} Attachment row and ticket row.
	 * @throws Eh_Feedback_Http_Error 404.
	 */
	private static function visible( $uid, $request ) {
		$ticket = Eh_Feedback_Store::get( 'tickets', strtolower( (string) $request->get_param( 'id' ) ) );
		$row    = Eh_Feedback_Store::get( 'attachments', strtolower( (string) $request->get_param( 'aid' ) ) );
		if ( ! self::can_view( $uid, $row, $ticket ) ) {
			throw new Eh_Feedback_Http_Error( 404, 'not_found' );
		}
		return array( $row, $ticket );
	}

	/**
	 * GET /tickets/<id>/attachments/<aid>: the file, for people who may see what it belongs to.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Eh_Feedback_File_Response|WP_Error
	 */
	public static function route_file( $request ) {
		try {
			Eh_Feedback_Rest::check_origin( $request, false );
			$uid = Eh_Feedback_Rest::current_user( $request );
			list( $row ) = self::visible( $uid, $request );
		} catch ( Eh_Feedback_Http_Error $e ) {
			return Eh_Feedback_Rest::error( $e->status, $e->error_code );
		}
		$path = Eh_Feedback_Files::path( (string) $row['file'] );
		$type = (string) $row['mime'];
		// The stored name must be an attachment of the type the row says (a tampered row serves nothing).
		$ending = isset( self::types()[ $type ] ) ? '.' . self::types()[ $type ] : '';
		if ( '' === $path || '' === $ending || 0 !== strpos( (string) $row['file'], 'att-' )
			|| substr( (string) $row['file'], -strlen( $ending ) ) !== $ending ) {
			return Eh_Feedback_Rest::error( 404, 'not_found' );
		}
		$inline   = self::is_image( $type ) && '1' !== (string) $request->get_param( 'download' );
		$name     = (string) $row['name'];
		$fallback = (string) preg_replace( '/[^A-Za-z0-9._-]+/', '_', $name );
		$res      = new Eh_Feedback_File_Response( null, 200 );
		$res->file = $path;
		$res->set_headers(
			array(
				'Content-Type'                 => 'text/plain' === $type ? 'text/plain; charset=utf-8' : $type,
				'Content-Length'               => (string) filesize( $path ),
				'Content-Disposition'          => ( $inline ? 'inline' : 'attachment' ) . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode( $name ),
				'X-Content-Type-Options'       => 'nosniff',
				'Cache-Control'                => 'private, no-store, max-age=0',
				'Content-Security-Policy'      => "default-src 'none'; sandbox",
				'Cross-Origin-Resource-Policy' => 'same-origin',
				'Referrer-Policy'              => 'no-referrer',
			)
		);
		return $res;
	}

	/**
	 * POST /tickets/<id>/attachments/<aid>/delete: its uploader (while they can see it) or the team.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_delete( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				list( $row, $ticket ) = self::visible( $uid, $request );
				$own                  = (int) $row['uploader_id'] === (int) $uid;
				if ( ! $own && Eh_Feedback_Permissions::AS_TEAM !== Eh_Feedback_Permissions::ticket_role( $uid, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				self::remove_rows( array( $row ) );
				if ( self::STATE_PENDING !== $row['state'] ) {
					// No history line: a file name from a team-only comment must never reach a client.
					Eh_Feedback_Store::update( 'tickets', $ticket['id'], array() ); // Touch "last changed" for the later sync.
				}
				return array( array( 'ok' => true ), 200 );
			}
		);
	}
}
