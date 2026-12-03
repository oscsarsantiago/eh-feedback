<?php
/**
 * Who does what next: the Next step handoffs (0.12.0) and the older review / sign-off (0.11.0).
 *
 * Part of Eh_Feedback_Board (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-board.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Who does what next: Next step handoffs and the older review / sign-off.
 */
trait Eh_Feedback_Board_Steps {
	/**
	 * The Ready for review column (0.15.0: the review stage), or null.
	 *
	 * @param string $project_id Project UUID.
	 * @return array<string,mixed>|null
	 */
	public static function review_column( $project_id ) {
		return self::stage_column( $project_id, 'review' );
	}

	/**
	 * Where "Needs more work" sends a ticket: the first In progress column (0.15.0: the work stage).
	 *
	 * @param string $project_id Project UUID.
	 * @return array<string,mixed>|null
	 */
	public static function work_column( $project_id ) {
		return self::stage_column( $project_id, 'work' );
	}

	/**
	 * The first Done column, or null.
	 *
	 * @param string $project_id Project UUID.
	 * @return array<string,mixed>|null
	 */
	public static function done_column( $project_id ) {
		foreach ( self::columns_of( $project_id ) as $c ) {
			if ( ! empty( $c['is_done'] ) ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * A project's columns in board order.
	 *
	 * @param string $project_id Project UUID.
	 * @return array<int,array<string,mixed>>
	 */
	private static function columns_of( $project_id ) {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %s ORDER BY position ASC, created_at ASC', Eh_Feedback_Schema::table( 'columns' ), (string) $project_id ),
			ARRAY_A
		);
	}

	/**
	 * Which review step a ticket is at: 'work' (an open column that is not the review one),
	 * 'review' (in the review column, or in a Done column waiting for sign-off) or '' (anything else).
	 *
	 * @param array<string,mixed> $t Ticket row.
	 * @return string
	 */
	private static function review_stage( $t ) {
		$col = Eh_Feedback_Store::get( 'columns', (string) $t['column_id'] );
		if ( ! is_array( $col ) ) {
			return '';
		}
		$review = self::review_column( $t['project_id'] );
		if ( ! empty( $col['is_done'] ) ) {
			return 'pending' === $t['signoff'] ? 'review' : '';
		}
		return ( null !== $review && $review['id'] === $col['id'] ) ? 'review' : 'work';
	}

	/**
	 * May this person take this review step now? "ready": the team (the board offers it to the
	 * assignee, or to the team while nobody is assigned), while the ticket is being worked on.
	 * "approve" / "rework": the reviewer (or the team), while the ticket waits for review.
	 *
	 * @param int                 $uid      User ID.
	 * @param array<string,mixed> $t        Ticket row (already visible to $uid).
	 * @param string              $decision 'ready', 'approve' or 'rework'.
	 * @return bool
	 */
	public static function can_review( $uid, $t, $decision ) {
		if ( ! Eh_Feedback_Permissions::can_view_ticket( $uid, $t ) ) {
			return false;
		}
		$stage = self::review_stage( $t );
		if ( 'ready' === $decision ) {
			return 'work' === $stage && Eh_Feedback_Permissions::can_edit_ticket( $uid, $t );
		}
		return 'review' === $stage && ( Eh_Feedback_Permissions::reviewer_of( $t ) === (int) $uid || Eh_Feedback_Permissions::can_edit_ticket( $uid, $t ) );
	}

	/**
	 * The big buttons this person gets on this ticket now: who must act gets them, nobody else.
	 *
	 * @param array<string,mixed> $t   Ticket row.
	 * @param int                 $uid Viewer.
	 * @return string[]
	 */
	private static function review_actions( $t, $uid ) {
		$stage = self::review_stage( $t );
		if ( 'work' === $stage && Eh_Feedback_Permissions::can_edit_ticket( $uid, $t ) ) {
			$assignee = (int) $t['assignee_id'];
			return ( $assignee === (int) $uid || $assignee <= 0 ) ? array( 'ready' ) : array();
		}
		if ( 'review' === $stage && Eh_Feedback_Permissions::reviewer_of( $t ) === (int) $uid && Eh_Feedback_Permissions::can_view_ticket( $uid, $t ) ) {
			return array( 'approve', 'rework' );
		}
		return array();
	}

	/**
	 * Approve or reopen: the one place that does it (used by "Approve"/"Reopen" in a Done column and
	 * by "Done"/"Needs more work"). Reopen moves the ticket to $target (default: the first open
	 * column), at the end.
	 *
	 * @param array<string,mixed>      $ticket   Ticket row (fresh).
	 * @param string                   $decision 'approved' or 'reopened'.
	 * @param int                      $uid      Who decides.
	 * @param array<string,mixed>|null $target   Column for "reopened".
	 * @throws Eh_Feedback_Http_Error 409 when the board has no open column.
	 */
	private static function sign_off( $ticket, $decision, $uid, $target = null ) {
		global $wpdb;
		if ( 'approved' === $decision ) {
			Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'signoff' => 'approved' ) );
			self::log( $ticket['id'], $uid, 'signoff', $ticket['signoff'], 'approved' );
			Eh_Feedback_Features::notify_signoff( $ticket, 'approved', $uid );
			return;
		}
		if ( null === $target ) {
			$target = Eh_Feedback_Store::get(
				'columns',
				(string) $wpdb->get_var(
					$wpdb->prepare( 'SELECT id FROM %i WHERE project_id = %s AND is_done = 0 ORDER BY position ASC, id ASC LIMIT 1', Eh_Feedback_Schema::table( 'columns' ), $ticket['project_id'] )
				)
			);
		}
		if ( null === $target ) {
			throw new Eh_Feedback_Http_Error( 409, 'last_open_column' );
		}
		$max = (float) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE column_id = %s', Eh_Feedback_Schema::table( 'tickets' ), $target['id'] )
		);
		Eh_Feedback_Store::update(
			'tickets',
			$ticket['id'],
			array(
				'column_id' => $target['id'],
				'position'  => $max + 1000,
				'signoff'   => 'reopened',
			)
		);
		if ( $target['id'] !== $ticket['column_id'] ) {
			self::log( $ticket['id'], $uid, 'column_id', $ticket['column_id'], $target['id'] );
		}
		self::log( $ticket['id'], $uid, 'signoff', $ticket['signoff'], 'reopened' );
		Eh_Feedback_Features::notify_signoff( $ticket, 'reopened', $uid );
	}

	/**
	 * The end of a column (for a ticket moved there by a button).
	 *
	 * @param array<string,mixed> $column Column row.
	 * @return float
	 */
	private static function end_of( $column ) {
		global $wpdb;
		return 1000 + (float) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE column_id = %s', Eh_Feedback_Schema::table( 'tickets' ), $column['id'] )
		);
	}

	/**
	 * POST /tickets/<id>/review: { decision: 'ready' | 'approve' | 'rework', comment? } (0.11.0), or a
	 * handoff decision (0.12.0, see step()): 'handoff' | 'done' | 'changes' | 'close'.
	 * - ready:   to the review column (else the first Done column, which asks for sign-off); the reviewer is told.
	 * - approve: to the first Done column if not there yet, then approved (the same sign-off as "Approve").
	 * - rework:  a short comment is required; back to the "In progress" column, sign-off "reopened".
	 * Not visible: 404. Not this person's step, or not now: 403.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_review( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$ticket   = self::visible_ticket( $uid, $request );
				$data     = self::body( $request );
				$decision = isset( $data['decision'] ) ? $data['decision'] : null;
				if ( in_array( $decision, self::STEP_DECISIONS, true ) ) {
					self::step( $uid, $ticket, $decision, $data );
					return array( self::detail( (array) Eh_Feedback_Store::get( 'tickets', $ticket['id'] ), $uid ), 200 );
				}
				if ( ! in_array( $decision, array( 'ready', 'approve', 'rework' ), true ) || array() !== array_diff( array_keys( $data ), array( 'decision', 'comment' ) ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				if ( ! self::can_review( $uid, $ticket, $decision ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$pid = $ticket['project_id'];
				if ( 'ready' === $decision ) {
					$target = self::review_column( $pid );
					if ( null === $target ) {
						$target = self::done_column( $pid );
					}
					if ( null === $target ) {
						throw new Eh_Feedback_Http_Error( 409, 'no_review_column' );
					}
					self::apply_move( $ticket, $target, self::end_of( $target ), $uid );
					$fresh = (array) Eh_Feedback_Store::get( 'tickets', $ticket['id'] );
					Eh_Feedback_Features::notify( Eh_Feedback_Permissions::reviewer_of( $fresh ), $fresh, 'review_requested', $uid );
				} elseif ( 'approve' === $decision ) {
					$done = self::done_column( $pid );
					if ( null === $done ) {
						throw new Eh_Feedback_Http_Error( 409, 'no_done_column' );
					}
					$col = Eh_Feedback_Store::get( 'columns', (string) $ticket['column_id'] );
					if ( ! is_array( $col ) || empty( $col['is_done'] ) ) {
						self::apply_move( $ticket, $done, self::end_of( $done ), $uid );
					}
					self::sign_off( (array) Eh_Feedback_Store::get( 'tickets', $ticket['id'] ), 'approved', $uid );
				} else {
					$note = isset( $data['comment'] ) ? self::clean_text( $data['comment'], self::MAX_COMMENT_CHARS ) : '';
					if ( '' === $note ) {
						throw new Eh_Feedback_Http_Error( 400, 'comment_required' );
					}
					Eh_Feedback_Store::insert(
						'comments',
						array(
							'ticket_id'   => $ticket['id'],
							'author_id'   => (int) $uid,
							'body'        => $note,
							'body_format' => 'text',
							// A client's note is for everyone on the ticket; a team member's stays in the team.
							'visibility'  => Eh_Feedback_Permissions::is_team( $uid ) ? Eh_Feedback_Permissions::VIS_MEMBERS : Eh_Feedback_Permissions::VIS_CLIENT,
						)
					);
					self::sign_off( $ticket, 'reopened', $uid, self::work_column( $pid ) );
				}
				return array( self::detail( (array) Eh_Feedback_Store::get( 'tickets', $ticket['id'] ), $uid ), 200 );
			}
		);
	}

	/**
	 * Is the ticket closed (sitting in a Done column)?
	 *
	 * @param array<string,mixed> $t Ticket row.
	 * @return bool
	 */
	private static function is_closed( $t ) {
		$col = Eh_Feedback_Store::get( 'columns', (string) $t['column_id'] );
		return is_array( $col ) && ! empty( $col['is_done'] );
	}

	/**
	 * The handoff buttons this person gets on this ticket now:
	 * - 'done' / 'changes': the person the ticket waits on (team, or the client it was handed to);
	 * - 'handoff' / 'close': the team.
	 * The route checks the same rules again (can_step).
	 *
	 * @param array<string,mixed> $t   Ticket row.
	 * @param int                 $uid Viewer.
	 * @return string[]
	 */
	private static function step_actions( $t, $uid ) {
		$out = array();
		foreach ( self::STEP_DECISIONS as $decision ) {
			if ( self::can_step( $uid, $t, $decision ) ) {
				$out[] = $decision;
			}
		}
		return $out;
	}

	/**
	 * May this person take this handoff step now?
	 *
	 * @param int                 $uid      User ID.
	 * @param array<string,mixed> $t        Ticket row.
	 * @param string              $decision One of STEP_DECISIONS.
	 * @return bool
	 */
	public static function can_step( $uid, $t, $decision ) {
		$uid = (int) $uid;
		if ( $uid <= 0 || ! Eh_Feedback_Permissions::can_view_ticket( $uid, $t ) ) {
			return false;
		}
		$team = Eh_Feedback_Permissions::can_edit_ticket( $uid, $t );
		if ( 'handoff' === $decision ) {
			return $team;
		}
		if ( 'close' === $decision ) {
			return $team && ! self::is_closed( $t );
		}
		// done / changes: only the person it waits on, while it is open.
		return ! self::is_closed( $t ) && (int) $t['assignee_id'] === $uid;
	}

	/**
	 * Who may a ticket be handed to: a team member, or the client who reported it (if they can see it).
	 *
	 * @param mixed               $value  Requested user id.
	 * @param array<string,mixed> $ticket Ticket row.
	 * @return int
	 * @throws Eh_Feedback_Http_Error 400 for anyone else.
	 */
	private static function step_person( $value, $ticket ) {
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $value ) ) {
			$value = (int) $value;
		}
		if ( is_int( $value ) && ! empty( $ticket['reporter_id'] ) && $value === (int) $ticket['reporter_id'] ) {
			if ( ! Eh_Feedback_Permissions::can_view_ticket( $value, $ticket ) ) {
				throw new Eh_Feedback_Http_Error( 400, 'person_cannot_see' ); // A team-only ticket.
			}
			return $value;
		}
		$person = self::team_person( $value );
		if ( null === $person ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_person' );
		}
		return $person;
	}

	/**
	 * A ticket just made is handed to a team member at once (the board's "+ New ticket" and, for
	 * the team, the feedback button): who, what, by whom, a team-only marker, a notification.
	 * The caller has checked the person (team_person) and the action (NEXT_ACTIONS).
	 *
	 * @param array<string,mixed> $ticket Ticket row.
	 * @param int                 $uid    Who made it.
	 * @param int                 $person Team member it is for.
	 * @param string              $action One of NEXT_ACTIONS.
	 */
	public static function hand_new_ticket( $ticket, $uid, $person, $action ) {
		$col = Eh_Feedback_Store::get( 'columns', (string) $ticket['column_id'] );
		if ( is_array( $col ) && 'new' === self::stage_of( $col ) ) { // 0.15.0; a column picked on purpose stays.
			self::auto_move( $ticket, self::action_stage( $action ), $uid );
			$ticket = (array) Eh_Feedback_Store::get( 'tickets', $ticket['id'] );
		}
		self::set_step( $ticket, $uid, $person, $action, $uid );
		self::add_marker( $ticket, $uid, 'handoff', '', false, $person, $action );
	}

	/**
	 * Leaves a handoff marker in the conversation (a comment whose body is the optional note).
	 *
	 * @param array<string,mixed> $ticket     Ticket row.
	 * @param int                 $uid        Author.
	 * @param string              $kind       One of MARKERS.
	 * @param string              $note       Plain-text note ('' for none).
	 * @param bool                $for_client Whether the client may read it.
	 * @param int|null            $to         Handed to (handoff / back to).
	 * @param string              $action     The step's action ('' for none).
	 */
	private static function add_marker( $ticket, $uid, $kind, $note, $for_client, $to = null, $action = '' ) {
		Eh_Feedback_Store::insert(
			'comments',
			array(
				'ticket_id'     => $ticket['id'],
				'author_id'     => (int) $uid,
				'body'          => $note,
				'body_format'   => 'text',
				'visibility'    => $for_client ? Eh_Feedback_Permissions::VIS_CLIENT : Eh_Feedback_Permissions::VIS_MEMBERS,
				'marker'        => $kind,
				'marker_to'     => null === $to ? null : (int) $to,
				'marker_action' => $action,
			)
		);
	}

	/**
	 * One handoff step (POST /tickets/<id>/review with a STEP_DECISIONS decision):
	 * - handoff { assignee_id, next_action, comment? } (team): "Ready for action by <person>: <action>".
	 *   The person is a team member or the client who reported it. A closed ticket is reopened.
	 * - done { comment? } (the person it waits on): back to whoever set the step, to decide what's next.
	 * - changes { comment } (the person it waits on, note required): same, as "needs changes".
	 * - close { comment? } (team): to the first Done column, approved; nobody has it any more.
	 *   (0.15.1: a ticket in Notes & resources stays put, without sign-off.)
	 * Each leaves a marker comment. Markers are team-only unless a client is involved (handed to or
	 * from the client) or it is the close.
	 *
	 * @param int                 $uid      Who acts.
	 * @param array<string,mixed> $ticket   Ticket row (visible to $uid).
	 * @param string              $decision One of STEP_DECISIONS.
	 * @param array<string,mixed> $data     Request body.
	 * @throws Eh_Feedback_Http_Error On bad input or when it is not this person's step.
	 */
	private static function step( $uid, $ticket, $decision, $data ) {
		$allowed = 'handoff' === $decision ? array( 'decision', 'assignee_id', 'next_action', 'comment' ) : array( 'decision', 'comment' );
		if ( array() !== array_diff( array_keys( $data ), $allowed ) ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
		}
		if ( ! self::can_step( $uid, $ticket, $decision ) ) {
			throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
		}
		$note = isset( $data['comment'] ) ? self::clean_text( $data['comment'], self::MAX_COMMENT_CHARS ) : '';
		$pid  = $ticket['project_id'];
		$uid  = (int) $uid;

		if ( 'handoff' === $decision ) {
			if ( ! array_key_exists( 'assignee_id', $data ) || ! isset( $data['next_action'] ) || ! in_array( $data['next_action'], self::NEXT_ACTIONS, true ) ) {
				throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
			}
			$person = self::step_person( $data['assignee_id'], $ticket );
			$action = (string) $data['next_action'];
			// 0.15.0: the ticket goes to the stage of its new step (a closed ticket is reopened).
			self::auto_move( $ticket, self::action_stage( $action ), $uid );
			self::set_step( $ticket, $uid, $person, $action, $uid );
			$client = ! Eh_Feedback_Permissions::is_team( $person );
			self::add_marker( $ticket, $uid, 'handoff', $note, $client, $person, $action );
			return;
		}

		if ( 'close' === $decision ) {
			// 0.15.1: a ticket in Notes & resources ("No action needed") stays there: only its step ends.
			$col = Eh_Feedback_Store::get( 'columns', (string) $ticket['column_id'] );
			if ( is_array( $col ) && 'notes' === self::stage_of( $col ) ) {
				self::set_step( $ticket, $uid, null, '', null );
				self::add_marker( $ticket, $uid, 'closed', $note, true );
				return;
			}
			$done = self::done_column( $pid );
			if ( null === $done ) {
				throw new Eh_Feedback_Http_Error( 409, 'no_done_column' );
			}
			self::apply_move( $ticket, $done, self::end_of( $done ), $uid );
			$fresh = (array) Eh_Feedback_Store::get( 'tickets', $ticket['id'] );
			Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'signoff' => 'approved' ) );
			self::log( $ticket['id'], $uid, 'signoff', $fresh['signoff'], 'approved' );
			self::set_step( $fresh, $uid, null, '', null );
			self::add_marker( $ticket, $uid, 'closed', $note, true );
			return;
		}

		// done / changes: back to whoever set the step, who decides what's next.
		if ( 'changes' === $decision && '' === $note ) {
			throw new Eh_Feedback_Http_Error( 400, 'comment_required' );
		}
		$back   = empty( $ticket['step_by'] ) ? 0 : (int) $ticket['step_by'];
		$back   = ( $back > 0 && get_userdata( $back ) && Eh_Feedback_Permissions::is_team( $back ) ) ? $back : 0;
		$action = (string) $ticket['next_action'];
		// 0.15.0: finished work (fix, write, plan) waits in Ready for review; "needs changes" goes back
		// to In progress. An answered question or a finished review stays where it is.
		if ( 'changes' === $decision ) {
			self::auto_move( $ticket, 'work', $uid );
		}
		// Finished work comes back as "Review" (owner, 2026-12-02: the person checks it, then closes
		// or reassigns it); anything else comes back as "Decide" (choose what's next).
		$next = 'decide';
		if ( 'done' === $decision && in_array( $action, array( 'fix', 'write', 'plan' ), true ) ) {
			self::auto_move( $ticket, 'review', $uid );
			$next = 'review';
		}
		$ticket = (array) Eh_Feedback_Store::get( 'tickets', $ticket['id'] );
		self::set_step( $ticket, $uid, $back > 0 ? $back : null, $back > 0 ? $next : '', $back > 0 ? $back : null );
		$client = ! Eh_Feedback_Permissions::is_team( $uid );
		self::add_marker( $ticket, $uid, 'done' === $decision ? 'done' : 'changes', $note, $client, $back > 0 ? $back : null, in_array( $action, self::NEXT_ACTIONS, true ) ? $action : '' );
	}

	/**
	 * Sets who the ticket waits on, what they do and who set it; writes history and tells the person.
	 *
	 * @param array<string,mixed> $ticket   Ticket row (before).
	 * @param int                 $uid      Who acts.
	 * @param int|null            $assignee New assignee (null = nobody).
	 * @param string              $action   New action ('' = none).
	 * @param int|null            $step_by  Who set this step (the person it comes back to).
	 */
	private static function set_step( $ticket, $uid, $assignee, $action, $step_by ) {
		$set = array(
			'assignee_id' => $assignee,
			'next_action' => $action,
			'step_by'     => $step_by,
		);
		Eh_Feedback_Store::update( 'tickets', $ticket['id'], $set );
		if ( (string) $assignee !== (string) $ticket['assignee_id'] ) {
			self::log( $ticket['id'], $uid, 'assignee_id', $ticket['assignee_id'], $assignee );
		}
		if ( $action !== (string) $ticket['next_action'] ) {
			self::log( $ticket['id'], $uid, 'next_action', $ticket['next_action'], $action );
		}
		if ( null !== $assignee ) {
			$fresh = Eh_Feedback_Store::get( 'tickets', $ticket['id'] );
			if ( is_array( $fresh ) ) {
				Eh_Feedback_Features::notify( $assignee, $fresh, 'assigned', $uid );
			}
		}
	}

	/**
	 * POST /tickets/<id>/signoff: { decision: approved | reopened }. Anyone who may see the ticket,
	 * only while it sits in a Done column. Reopen moves it back to the first open column.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_signoff( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$data = self::body( $request );
				if ( array_keys( $data ) !== array( 'decision' ) || ! in_array( $data['decision'], array( 'approved', 'reopened' ), true ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$ticket = self::visible_ticket( $uid, $request );
				$column = Eh_Feedback_Store::get( 'columns', $ticket['column_id'] );
				if ( ! Eh_Feedback_Permissions::can_sign_off( $uid, $ticket, $column ) ) {
					throw new Eh_Feedback_Http_Error( 409, 'not_in_done_column' );
				}
				self::sign_off( $ticket, $data['decision'], $uid );
				return array( array( 'ok' => true ), 200 );
			}
		);
	}
}
