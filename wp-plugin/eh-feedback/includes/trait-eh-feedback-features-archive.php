<?php
/**
 * Dashboard routes for search, the archive and deleting a ticket.
 *
 * Part of Eh_Feedback_Features (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-features.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard routes for search, the archive and deleting a ticket.
 */
trait Eh_Feedback_Features_Archive {
	/**
	 * Ticket cards for a prepared "WHERE ... ORDER BY ... LIMIT" tail, limited to what the person may see.
	 *
	 * @param int    $uid   User ID.
	 * @param string $where Extra prepared conditions (start with AND), may be ''.
	 * @param string $tail  Prepared ORDER BY / LIMIT part.
	 * @return array<int,array<string,mixed>>
	 */
	private static function visible_cards( $uid, $where, $tail ) {
		global $wpdb;
		$sql  = $wpdb->prepare( 'SELECT t.* FROM %i t WHERE t.project_id = %s AND ', Eh_Feedback_Schema::table( 'tickets' ), Eh_Feedback_Board::project()['id'] );
		$sql .= Eh_Feedback_Permissions::ticket_where( $uid ) . ' ' . $where . ' ' . $tail;
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Built from prepared parts: ticket_where() prepares its own values.
		return array_map( array( 'Eh_Feedback_Board', 'summary' ), (array) $rows );
	}

	/**
	 * GET /search?q=: every word must appear in the title, text, answers, the text-change or a
	 * comment the person may read. Archived tickets are included. Best match (title) first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_search( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			false,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				$raw = $request->get_param( 'q' );
				if ( ! is_string( $raw ) || 1 !== preg_match( '//u', $raw ) ) {
					return array( array(), 200 );
				}
				$raw   = trim( (string) preg_replace( Eh_Feedback_Intake::CONTROL_CHARS, ' ', mb_substr( $raw, 0, self::MAX_SEARCH_CHARS ) ) );
				$terms = array_slice( array_values( array_filter( preg_split( '/\s+/u', $raw ) ) ), 0, self::MAX_SEARCH_TERMS );
				if ( array() === $terms ) {
					return array( array(), 200 );
				}
				$vis   = self::comment_cond( $uid );
				$where = '';
				foreach ( $terms as $term ) {
					$like   = '%' . $wpdb->esc_like( $term ) . '%';
					$where .= ' AND ' . $wpdb->prepare(
						"(t.title LIKE %s OR t.body LIKE %s OR t.custom_fields LIKE %s OR t.content_before LIKE %s OR t.content_after LIKE %s OR EXISTS (SELECT 1 FROM %i c WHERE c.ticket_id = t.id AND $vis AND c.body LIKE %s))", // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $vis is one of two fixed strings.
						$like,
						$like,
						$like,
						$like,
						$like,
						Eh_Feedback_Schema::table( 'comments' ),
						$like
					);
				}
				$first = '%' . $wpdb->esc_like( $terms[0] ) . '%';
				$tail  = $wpdb->prepare( 'ORDER BY (t.title LIKE %s) DESC, t.created_at DESC LIMIT %d', $first, self::MAX_SEARCH_HITS );
				return array( self::visible_cards( $uid, $where, $tail ), 200 );
			}
		);
	}

	/**
	 * GET /archived: the archived tickets you may see, newest archive first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_archived( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			false,
			static function ( $uid ) {
				global $wpdb;
				return array( self::visible_cards( $uid, 'AND t.archived_at IS NOT NULL', $wpdb->prepare( 'ORDER BY t.archived_at DESC LIMIT %d', self::MAX_ARCHIVED ) ), 200 );
			}
		);
	}

	/**
	 * POST /tickets/<id>/archive: { archived: bool }. Team only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_archive( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$data = Eh_Feedback_Board::body( $request );
				if ( array_keys( $data ) !== array( 'archived' ) || ! is_bool( $data['archived'] ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$ticket = Eh_Feedback_Board::visible_ticket( $uid, $request );
				if ( ! Eh_Feedback_Permissions::can_edit_ticket( $uid, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$is_archived = null !== $ticket['archived_at'] && '' !== (string) $ticket['archived_at'];
				if ( $is_archived !== $data['archived'] ) {
					$when = $data['archived'] ? Eh_Feedback_Store::now() : null;
					Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'archived_at' => $when ) );
					Eh_Feedback_Board::log( $ticket['id'], $uid, 'archived_at', $ticket['archived_at'], $when );
				}
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * POST /archive-done: archives Done tickets (not waiting for the client's sign-off) whose last
	 * move was more than the owner's "archive after N days" ago. Team only; the board calls it when
	 * a team member opens it (no scheduler needed). History says "Archived automatically".
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_archive_done( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) {
				global $wpdb;
				Eh_Feedback_Board::require_team( $uid );
				// W4b: "delete recordings older than N months" runs at the same moment (off by default).
				Eh_Feedback_Recordings::cleanup_old();
				$project = Eh_Feedback_Board::project();
				$days    = null === $project['archive_after_days'] ? 0 : (int) $project['archive_after_days'];
				if ( $days <= 0 ) {
					return array( array( 'archived' => 0 ), 200 );
				}
				$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
				$sql    = $wpdb->prepare(
					"SELECT t.id, t.archived_at FROM %i t INNER JOIN %i c ON c.id = t.column_id
					WHERE t.project_id = %s AND t.archived_at IS NULL AND c.is_done = 1
					AND (t.signoff IS NULL OR t.signoff <> 'pending')
					AND COALESCE((SELECT MAX(a.created_at) FROM %i a WHERE a.ticket_id = t.id AND a.action IN ('column_id', 'archived_at')), t.created_at) < %s
					LIMIT %d",
					Eh_Feedback_Schema::table( 'tickets' ),
					Eh_Feedback_Schema::table( 'columns' ),
					$project['id'],
					Eh_Feedback_Schema::table( 'activity' ),
					$cutoff,
					self::MAX_AUTO_ARCHIVE
				);
				$rows   = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Prepared just above.
				$now    = Eh_Feedback_Store::now();
				foreach ( $rows as $row ) {
					Eh_Feedback_Store::update( 'tickets', $row['id'], array( 'archived_at' => $now ) );
					Eh_Feedback_Board::log( $row['id'], 0, 'archived_at', null, $now ); // Actor 0 = the system.
				}
				return array( array( 'archived' => count( $rows ) ), 200 );
			}
		);
	}

	/**
	 * POST /tickets/<id>/delete: the ticket and everything of it: comments, mentions, tags, history,
	 * the guest's contact, notifications, "seen" marks, the screenshot, the recording file and the
	 * attachments (0.13.0). Team only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_delete_ticket( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				$ticket = Eh_Feedback_Board::visible_ticket( $uid, $request );
				if ( ! Eh_Feedback_Permissions::can_delete_ticket( $uid, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$id = $ticket['id'];
				// Mentions hang on comments: first the mentions, then the comments.
				$wpdb->query( $wpdb->prepare( 'DELETE m FROM %i m INNER JOIN %i c ON c.id = m.comment_id WHERE c.ticket_id = %s', Eh_Feedback_Schema::table( 'mentions' ), Eh_Feedback_Schema::table( 'comments' ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own tables.
				foreach ( array( 'comments', 'ticket_tags', 'activity', 'ticket_contacts', 'notifications', 'ticket_reads' ) as $table ) {
					$wpdb->delete( Eh_Feedback_Schema::table( $table ), array( 'ticket_id' => $id ) );
				}
				if ( ! Eh_Feedback_Store::delete( 'tickets', $id ) ) {
					throw new RuntimeException( 'Could not delete the ticket.' );
				}
				Eh_Feedback_Attachments::delete_for_ticket( $id ); // 0.13.0: its files (rows and files on disk).
				// Only ever our own files (the names are re-checked inside).
				foreach ( array( 'screenshot_file', 'recording_file' ) as $column ) {
					if ( '' !== (string) $ticket[ $column ] ) {
						Eh_Feedback_Files::delete( (string) $ticket[ $column ] );
					}
				}
				return array( array( 'ok' => true ), 200 );
			}
		);
	}
}
