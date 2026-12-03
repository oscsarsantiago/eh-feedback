<?php
/**
 * The notification bell: writing notifications and the routes that read them (the bell is hidden in 0.14.1).
 *
 * Part of Eh_Feedback_Features (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-features.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * The notification bell: writing notifications and the routes that read them.
 */
trait Eh_Feedback_Features_Notifications {
	/**
	 * Tells one person about a ticket. Never yourself, never someone who cannot see the ticket (a
	 * notification would reveal that it exists). Notifications are a nicety: a failure is swallowed.
	 *
	 * @param int                 $user_id Who to tell.
	 * @param array<string,mixed> $ticket  Ticket row.
	 * @param string              $kind    One of NOTIFICATION_KINDS.
	 * @param int                 $actor   Who did it (0 = nobody known, e.g. a guest).
	 */
	public static function notify( $user_id, $ticket, $kind, $actor ) {
		$user_id = (int) $user_id;
		$actor   = (int) $actor;
		if ( $user_id <= 0 || $user_id === $actor || ! in_array( $kind, self::NOTIFICATION_KINDS, true ) ) {
			return;
		}
		if ( ! get_userdata( $user_id ) || ! Eh_Feedback_Permissions::can_view_ticket( $user_id, $ticket ) ) {
			return;
		}
		try {
			Eh_Feedback_Store::insert(
				'notifications',
				array(
					'user_id'   => $user_id,
					'ticket_id' => $ticket['id'],
					'kind'      => $kind,
					'actor_id'  => $actor > 0 ? $actor : null,
				)
			);
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
	}

	/**
	 * A client approved or reopened: tell the assignee, or the whole team when nobody is assigned.
	 * Nothing when a team member did it.
	 *
	 * @param array<string,mixed> $ticket   Ticket row (before the change).
	 * @param string              $decision 'approved' or 'reopened'.
	 * @param int                 $actor    Who did it.
	 */
	public static function notify_signoff( $ticket, $decision, $actor ) {
		if ( Eh_Feedback_Permissions::is_team( $actor ) ) {
			return;
		}
		if ( ! empty( $ticket['assignee_id'] ) ) {
			self::notify( (int) $ticket['assignee_id'], $ticket, $decision, $actor );
			return;
		}
		foreach ( Eh_Feedback_Board::team_user_ids() as $member ) {
			self::notify( (int) $member, $ticket, $decision, $actor );
		}
	}

	/**
	 * New feedback from outside the team (a client or a guest): tell the whole team.
	 *
	 * @param array<string,mixed> $ticket   Ticket row.
	 * @param int                 $reporter Reporter user ID (0 for a guest).
	 */
	public static function notify_new_ticket( $ticket, $reporter ) {
		if ( (int) $reporter > 0 && Eh_Feedback_Permissions::is_team( (int) $reporter ) ) {
			return;
		}
		foreach ( Eh_Feedback_Board::team_user_ids() as $member ) {
			self::notify( (int) $member, $ticket, 'new_client_ticket', (int) $reporter );
		}
	}

	/**
	 * The person's notifications they may still see: their own, and only while they can see the ticket.
	 *
	 * @param int  $uid    User ID.
	 * @param int  $limit  At most this many.
	 * @param bool $unread Only unread ones.
	 * @return array<int,array{row:array<string,mixed>,ticket:array<string,mixed>|null}>
	 */
	private static function my_notifications( $uid, $limit, $unread ) {
		global $wpdb;
		$extra = $unread ? 'AND read_at IS NULL' : '';
		$sql   = $wpdb->prepare( "SELECT * FROM %i WHERE user_id = %d $extra ORDER BY created_at DESC, id DESC LIMIT %d", Eh_Feedback_Schema::table( 'notifications' ), (int) $uid, 300 ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $extra is one of two fixed strings.
		$rows  = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Prepared just above.
		$out   = array();
		foreach ( $rows as $row ) {
			$ticket = empty( $row['ticket_id'] ) ? null : Eh_Feedback_Store::get( 'tickets', $row['ticket_id'] );
			if ( Eh_Feedback_Permissions::can_view_notification( $uid, $row, $ticket ) ) {
				$out[] = array(
					'row'    => $row,
					'ticket' => $ticket,
				);
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * GET /notifications: your latest notifications with the ticket's number, title and project.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_notifications( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			false,
			static function ( $uid ) {
				$project = Eh_Feedback_Board::project();
				$out     = array();
				foreach ( self::my_notifications( $uid, self::MAX_NOTIFICATIONS, false ) as $n ) {
					$row    = $n['row'];
					$ticket = $n['ticket'];
					$out[]  = array(
						'id'         => $row['id'],
						'kind'       => (string) $row['kind'],
						'created_at' => (string) Eh_Feedback_Board::iso( $row['created_at'] ),
						'read_at'    => Eh_Feedback_Board::iso( $row['read_at'] ),
						'actor_id'   => Eh_Feedback_Board::uid_text( isset( $row['actor_id'] ) ? $row['actor_id'] : null ),
						'ticket_id'  => $row['ticket_id'],
						'ticket'     => null === $ticket ? null : array(
							'number'      => (int) $ticket['number'],
							'title'       => (string) $ticket['title'],
							'body'        => (string) $ticket['body'],
							'body_format' => Eh_Feedback_Board::format_of( $ticket ),
							'project_id'  => $ticket['project_id'],
							'project'     => array(
								'ticket_prefix' => $project['ticket_prefix'],
								'name'          => Eh_Feedback_Board::project_shape( $project )['name'],
							),
						),
					);
				}
				return array( $out, 200 );
			}
		);
	}

	/**
	 * GET /notifications/count: how many of yours are unread (hidden ones do not count).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_notification_count( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			false,
			static function ( $uid ) {
				return array( array( 'count' => count( self::my_notifications( $uid, 200, true ) ) ), 200 );
			}
		);
	}

	/**
	 * POST /notifications/read: { id? }. One of YOUR notifications, or all of yours.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_notifications_read( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				$data = Eh_Feedback_Board::body( $request );
				if ( array() !== array_diff( array_keys( $data ), array( 'id' ) ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$now   = Eh_Feedback_Store::now();
				$table = Eh_Feedback_Schema::table( 'notifications' );
				if ( isset( $data['id'] ) ) {
					$one = self::uuid( $data['id'] );
					if ( '' === $one ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
					}
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET read_at = %s, updated_at = %s WHERE id = %s AND user_id = %d AND read_at IS NULL', $table, $now, $now, $one, (int) $uid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table; only the caller's own row.
				} else {
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET read_at = %s, updated_at = %s WHERE user_id = %d AND read_at IS NULL', $table, $now, $now, (int) $uid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Our own table; only the caller's own rows.
				}
				return array( array( 'ok' => true ), 200 );
			},
			false
		);
	}
}
