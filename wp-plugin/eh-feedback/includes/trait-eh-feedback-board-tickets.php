<?php
/**
 * Dashboard routes that change tickets: create one, change its fields, move tickets between columns.
 *
 * Part of Eh_Feedback_Board (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-board.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard routes that change tickets: create one, change its fields, move tickets between columns.
 */
trait Eh_Feedback_Board_Tickets {
	/**
	 * POST /tickets/create: the team writes a ticket on the board themselves (no screenshot, no
	 * page). Team only. Title is required; the text, kind (type key), priority, column and who can
	 * see it are optional. A new ticket is team only unless "client" is asked for (deny by default),
	 * goes into the first open column unless a column of this board is given, and the person who
	 * wrote it is its reporter. It can be handed to a team member at once (0.13.1): assignee_id and
	 * next_action together, the same as a handoff (a marker in the conversation, a notification).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_create_ticket( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				self::require_team( $uid );
				$data = self::body( $request );
				if ( array() !== array_diff( array_keys( $data ), array( 'title', 'body', 'format', 'type', 'priority', 'visibility', 'column_id', 'assignee_id', 'next_action' ) ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$raw = isset( $data['title'] ) ? $data['title'] : null;
				if ( ! is_string( $raw ) || 1 !== preg_match( '//u', $raw ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_title' );
				}
				$title = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( Eh_Feedback_Intake::CONTROL_CHARS, '', $raw ) ) );
				if ( '' === $title || mb_strlen( $title ) > self::MAX_TITLE_CHARS ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_title' );
				}
				$body = '';
				if ( isset( $data['body'] ) && '' !== $data['body'] ) {
					$body = self::clean_text( $data['body'], self::MAX_TICKET_CHARS );
					if ( '' === $body ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_body' );
					}
				}
				$format     = self::format_from( $data );
				$project    = self::project();
				$priority   = isset( $data['priority'] ) ? $data['priority'] : 'normal';
				$visibility = isset( $data['visibility'] ) ? $data['visibility'] : Eh_Feedback_Permissions::VIS_MEMBERS;
				if ( ! in_array( $priority, self::PRIORITIES, true ) || ! in_array( $visibility, array( Eh_Feedback_Permissions::VIS_MEMBERS, Eh_Feedback_Permissions::VIS_CLIENT ), true ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$row = array(
					'project_id'  => $project['id'],
					'title'       => $title,
					'body'        => $body,
					'body_format' => $format,
					'reporter_id' => (int) $uid,
					'visibility'  => $visibility,
					'priority'    => $priority,
				);
				if ( isset( $data['type'] ) ) {
					$type_id = is_string( $data['type'] ) ? $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE project_id = %s AND type_key = %s', Eh_Feedback_Schema::table( 'ticket_types' ), $project['id'], $data['type'] ) ) : null;
					if ( null === $type_id ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_type' );
					}
					$row['type_id'] = $type_id;
				}
				// Handed to someone at once: both or neither, and only to a team member (the ticket is new,
				// so there is no client who reported it). Checked before anything is saved.
				$person = null;
				$action = '';
				if ( isset( $data['assignee_id'] ) || isset( $data['next_action'] ) ) {
					if ( ! isset( $data['assignee_id'], $data['next_action'] ) || ! in_array( $data['next_action'], self::NEXT_ACTIONS, true ) ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
					}
					$person = self::team_person( $data['assignee_id'] );
					$action = (string) $data['next_action'];
				}
				if ( isset( $data['column_id'] ) ) {
					$column = self::column( $data['column_id'] ); // 404 when not a column of this board.
					if ( ! empty( $column['is_done'] ) ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_column' );
					}
					$row['column_id'] = $column['id'];
				}
				$new_id = Eh_Feedback_Store::create_ticket( $row );
				$new    = Eh_Feedback_Store::get( 'tickets', $new_id );
				if ( null === $new ) {
					throw new RuntimeException( 'Could not save the ticket.' );
				}
				self::log( $new_id, $uid, 'created', null, null );
				if ( null !== $person ) {
					self::hand_new_ticket( $new, $uid, $person, $action );
					$new = Eh_Feedback_Store::get( 'tickets', $new_id );
					if ( null === $new ) {
						throw new RuntimeException( 'Could not save the ticket.' );
					}
				}
				return array( self::detail( $new, $uid ), 201 );
			}
		);
	}

	/**
	 * A person who may be assignee or reviewer: a team member (or null for "nobody").
	 *
	 * @param mixed $value Value from the request.
	 * @return int|null
	 * @throws Eh_Feedback_Http_Error 400 if not a team member.
	 */
	public static function team_person( $value ) {
		if ( null === $value ) {
			return null;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $value ) ) {
			$value = (int) $value;
		}
		if ( ! is_int( $value ) || $value <= 0 || ! get_userdata( $value ) || ! Eh_Feedback_Permissions::is_team( $value ) ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_person' );
		}
		return $value;
	}

	/**
	 * POST /tickets/<id>/update: visibility, priority, assignee, reviewer, next step, deadline. Team only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_update_ticket( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$data   = self::body( $request );
				$ticket = self::visible_ticket( $uid, $request );
				if ( ! Eh_Feedback_Permissions::can_edit_ticket( $uid, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
				}
				$allowed = array( 'visibility', 'priority', 'assignee_id', 'reviewer_id', 'next_action', 'due_date', 'type', 'page_url' );
				if ( array() === $data || array() !== array_diff( array_keys( $data ), $allowed ) ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$set = array();
				foreach ( $data as $key => $value ) {
					switch ( $key ) {
						case 'visibility':
							if ( ! in_array( $value, array( Eh_Feedback_Permissions::VIS_MEMBERS, Eh_Feedback_Permissions::VIS_CLIENT ), true ) ) {
								throw new Eh_Feedback_Http_Error( 400, 'invalid_visibility' );
							}
							$set[ $key ] = $value;
							break;
						case 'priority':
							if ( ! in_array( $value, self::PRIORITIES, true ) ) {
								throw new Eh_Feedback_Http_Error( 400, 'invalid_priority' );
							}
							$set[ $key ] = $value;
							break;
						case 'next_action':
							// What the assignee should do: one word from a fixed list (no free text), or nothing.
							if ( null !== $value && ! in_array( $value, self::NEXT_ACTIONS, true ) ) {
								throw new Eh_Feedback_Http_Error( 400, 'invalid_next_action' );
							}
							$set[ $key ] = null === $value ? '' : $value;
							break;
						case 'due_date':
							if ( null !== $value ) {
								$ok = is_string( $value ) && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
								if ( ! $ok ) {
									throw new Eh_Feedback_Http_Error( 400, 'invalid_due_date' );
								}
							}
							$set[ $key ] = $value;
							break;
						case 'type':
							// The kind (0.13.3): a type key of this ticket's project, stored as its id.
							global $wpdb;
							$type_id = is_string( $value ) ? $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE project_id = %s AND type_key = %s', Eh_Feedback_Schema::table( 'ticket_types' ), $ticket['project_id'], $value ) ) : null;
							if ( null === $type_id ) {
								throw new Eh_Feedback_Http_Error( 400, 'invalid_type' );
							}
							$set['type_id'] = $type_id;
							break;
						case 'page_url':
							// The page it is about (0.13.3): a page of this site (same address and folder as the
							// site itself, like the feedback button checks), or '' for none. Stored the same way.
							if ( ! is_string( $value ) || strlen( $value ) > 2048 ) {
								throw new Eh_Feedback_Http_Error( 400, 'invalid_page_url' );
							}
							$value = trim( $value );
							if ( '' !== $value ) {
								$home = home_url( '/' );
								if ( '' === Eh_Feedback_Intake::origin_of( $value ) || Eh_Feedback_Intake::origin_of( $value ) !== Eh_Feedback_Intake::origin_of( $home ) || ! Eh_Feedback_Intake::under_home( $value, $home ) ) {
									throw new Eh_Feedback_Http_Error( 400, 'invalid_page_url' );
								}
								$value = Eh_Feedback_Scrub::url( $value );
							}
							$set[ $key ] = $value;
							break;
						case 'reviewer_id':
							// The team, or the person who reported the ticket (they check their own fix).
							$set[ $key ] = ( null !== $value && ! empty( $ticket['reporter_id'] ) && (string) $value === (string) $ticket['reporter_id'] )
								? (int) $ticket['reporter_id']
								: self::team_person( $value );
							break;
						default: // assignee_id.
							$set[ $key ] = self::team_person( $value );
					}
				}
				// A guest's ticket has no reporter to check the fix: the assignee does, unless someone was chosen.
				if ( ! empty( $set['assignee_id'] ) && ! array_key_exists( 'reviewer_id', $set ) && empty( $ticket['reviewer_id'] ) && empty( $ticket['reporter_id'] ) ) {
					$set['reviewer_id'] = $set['assignee_id'];
				}
				foreach ( $set as $key => $value ) {
					if ( (string) $value === (string) $ticket[ $key ] ) {
						unset( $set[ $key ] ); // Nothing changed: no history line either.
					}
				}
				if ( array() !== $set ) {
					if ( ! Eh_Feedback_Store::update( 'tickets', $ticket['id'], $set ) ) {
						throw new RuntimeException( 'Could not save the ticket.' );
					}
					foreach ( $set as $key => $value ) {
						self::log( $ticket['id'], $uid, $key, $ticket[ $key ], $value );
					}
					// Tell the new assignee / reviewer (never yourself, never someone who cannot see it).
					$fresh = Eh_Feedback_Store::get( 'tickets', $ticket['id'] );
					if ( is_array( $fresh ) ) {
						if ( isset( $set['assignee_id'] ) ) {
							Eh_Feedback_Features::notify( (int) $set['assignee_id'], $fresh, 'assigned', $uid );
						}
						if ( isset( $set['reviewer_id'] ) ) {
							Eh_Feedback_Features::notify( (int) $set['reviewer_id'], $fresh, 'review_requested', $uid );
						}
					}
				}
				return array( array( 'ok' => true ), 200 );
			}
		);
	}

	/**
	 * Moves a ticket to a column: sets the sign-off state the same way the hosted database does
	 * (entering a Done column asks for sign-off; leaving one clears a waiting or given sign-off).
	 *
	 * @param array<string,mixed> $ticket   Ticket row before the move.
	 * @param array<string,mixed> $column   Destination column row.
	 * @param float               $position New position.
	 * @param int                 $uid      Who moves it.
	 * @throws RuntimeException If the ticket cannot be saved.
	 */
	private static function apply_move( $ticket, $column, $position, $uid ) {
		$set = array( 'position' => (float) $position );
		if ( $column['id'] !== $ticket['column_id'] ) {
			$set['column_id'] = $column['id'];
			if ( ! empty( $column['is_done'] ) ) {
				$set['signoff'] = 'pending';
			} elseif ( in_array( $ticket['signoff'], array( 'pending', 'approved' ), true ) ) {
				$set['signoff'] = null;
			}
		}
		if ( ! Eh_Feedback_Store::update( 'tickets', $ticket['id'], $set ) && (float) $ticket['position'] !== (float) $position ) {
			throw new RuntimeException( 'Could not move the ticket.' );
		}
		if ( isset( $set['column_id'] ) ) {
			self::log( $ticket['id'], $uid, 'column_id', $ticket['column_id'], $column['id'] );
			if ( array_key_exists( 'signoff', $set ) && (string) $set['signoff'] !== (string) $ticket['signoff'] ) {
				self::log( $ticket['id'], $uid, 'signoff', $ticket['signoff'], $set['signoff'] );
			}
		}
	}

	/**
	 * POST /ticket-moves: { moves: [ { id, column_id, position } ] }. Team only. All moves are
	 * checked first; one bad entry refuses the whole request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_ticket_moves( $request ) {
		return self::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				self::require_team( $uid );
				$data = self::body( $request );
				if ( array_keys( $data ) !== array( 'moves' ) || ! is_array( $data['moves'] ) || array() === $data['moves'] || count( $data['moves'] ) > self::MAX_MOVES ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
				}
				$project = self::project();
				$plan    = array();
				foreach ( array_values( $data['moves'] ) as $move ) {
					if ( ! is_array( $move ) || array() !== array_diff( array_keys( $move ), array( 'id', 'column_id', 'position' ) ) || ! isset( $move['id'], $move['column_id'], $move['position'] ) ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
					}
					if ( ! is_string( $move['id'] ) || ! is_string( $move['column_id'] ) || ! self::is_position( $move['position'] ) ) {
						throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
					}
					$ticket = Eh_Feedback_Store::get( 'tickets', strtolower( $move['id'] ) );
					if ( ! Eh_Feedback_Permissions::can_edit_ticket( $uid, $ticket ) || $ticket['project_id'] !== $project['id'] ) {
						throw new Eh_Feedback_Http_Error( 404, 'not_found' );
					}
					$plan[] = array( $ticket, self::column( $move['column_id'] ), (float) $move['position'] );
				}
				foreach ( $plan as $step ) {
					self::apply_move( $step[0], $step[1], $step[2], $uid );
				}
				return array( array( 'ok' => true ), 200 );
			}
		);
	}
}
