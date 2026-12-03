<?php
/**
 * Dashboard routes that only read: the project, the board, people, one ticket, its comments and its history.
 *
 * Part of Eh_Feedback_Board (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-board.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard routes that only read: the project, the board, people, one ticket, its comments and its history.
 */
trait Eh_Feedback_Board_Reading {
	/**
	 * GET /project.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_project( $request ) {
		return self::run(
			$request,
			false,
			static function ( $uid ) {
				$user = wp_get_current_user();
				return array(
					array(
						'project' => self::project_shape( self::project() ),
						'role'    => Eh_Feedback_Permissions::is_team( $uid ) ? 'member' : 'client',
						'me'      => array(
							'id'   => (string) (int) $uid,
							'name' => (string) $user->display_name,
						),
					),
					200,
				);
			}
		);
	}

	/**
	 * GET /board.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_board( $request ) {
		return self::run(
			$request,
			false,
			static function ( $uid ) {
				global $wpdb;
				$project = self::project();
				$pid     = $project['id'];

				$columns = array_map(
					array( __CLASS__, 'column_shape' ),
					(array) $wpdb->get_results(
						$wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %s ORDER BY position ASC, created_at ASC', Eh_Feedback_Schema::table( 'columns' ), $pid ),
						ARRAY_A
					)
				);
				$groups  = array();
				foreach ( (array) $wpdb->get_results(
					$wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %s ORDER BY position ASC', Eh_Feedback_Schema::table( 'column_groups' ), $pid ),
					ARRAY_A
				) as $g ) {
					$groups[] = array(
						'id'                => $g['id'],
						'project_id'        => $g['project_id'],
						'name'              => (string) $g['name'],
						'position'          => (int) $g['position'],
						'collapsed_default' => ! empty( $g['collapsed_default'] ),
					);
				}
				$types = array();
				foreach ( (array) $wpdb->get_results(
					$wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %s ORDER BY position ASC', Eh_Feedback_Schema::table( 'ticket_types' ), $pid ),
					ARRAY_A
				) as $ty ) {
					$types[] = array(
						'id'     => $ty['id'],
						'key'    => $ty['type_key'],
						'name'   => $ty['name'],
						'icon'   => '' !== $ty['icon'] ? $ty['icon'] : null,
						'fields' => Eh_Feedback_Intake::field_schema( $ty['fields'] ),
					);
				}

				// Only the tickets this person may see: the permission layer builds the condition.
				$sql  = $wpdb->prepare(
					'SELECT t.* FROM %i t WHERE t.project_id = %s AND t.archived_at IS NULL AND ',
					Eh_Feedback_Schema::table( 'tickets' ),
					$pid
				);
				$sql .= Eh_Feedback_Permissions::ticket_where( $uid ) . ' ORDER BY t.position ASC, t.number ASC LIMIT ' . self::board_limit();
				$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Built from prepared parts: ticket_where() prepares its own values.

				// More tickets than the board shows? Say so, never drop them silently.
				$count  = $wpdb->prepare(
					'SELECT COUNT(*) FROM %i t WHERE t.project_id = %s AND t.archived_at IS NULL AND ',
					Eh_Feedback_Schema::table( 'tickets' ),
					$pid
				);
				$count .= Eh_Feedback_Permissions::ticket_where( $uid );
				$total  = (int) $wpdb->get_var( $count ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Built from prepared parts, as above.
				return array(
					array_merge(
						array(
							'columns'   => $columns,
							'groups'    => $groups,
							'types'     => $types,
							'tickets'   => array_map( array( __CLASS__, 'summary' ), (array) $rows ),
							'total'     => $total,
							'truncated' => $total > count( (array) $rows ),
						),
						// This person's folded groups, the tags and "new activity" dots (W4).
						Eh_Feedback_Features::board_extras( $uid, (array) $rows )
					),
					200,
				);
			}
		);
	}

	/**
	 * User IDs of everyone on the team (owners and team members).
	 *
	 * @return int[]
	 */
	public static function team_user_ids() {
		$slugs = array();
		foreach ( array_keys( wp_roles()->get_names() ) as $slug ) {
			if ( Eh_Feedback_Roles::rank( Eh_Feedback_Roles::for_role( $slug ) ) >= Eh_Feedback_Roles::rank( Eh_Feedback_Roles::TEAM ) ) {
				$slugs[] = $slug;
			}
		}
		$ids = array();
		if ( array() !== $slugs ) {
			$ids = get_users(
				array(
					'role__in' => $slugs,
					'fields'   => 'ID',
					'number'   => 500,
					'orderby'  => 'display_name',
				)
			);
		}
		if ( is_multisite() ) {
			$logins = get_super_admins();
			if ( array() !== $logins ) {
				$supers = get_users(
					array(
						'login__in' => $logins,
						'fields'    => 'ID',
					)
				);
				$ids    = array_merge( $ids, $supers );
			}
		}
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * GET /people: names only, never emails. Team: the team plus everyone who reported a ticket or
	 * wrote a comment (so names show up). Clients: the team plus themselves.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_people( $request ) {
		return self::run(
			$request,
			false,
			static function ( $uid ) {
				global $wpdb;
				$ids = self::team_user_ids();
				if ( Eh_Feedback_Permissions::is_team( $uid ) ) {
					$reporters = $wpdb->get_col(
						$wpdb->prepare( 'SELECT DISTINCT reporter_id FROM %i WHERE reporter_id IS NOT NULL LIMIT 500', Eh_Feedback_Schema::table( 'tickets' ) )
					);
					$authors   = $wpdb->get_col(
						$wpdb->prepare( 'SELECT DISTINCT author_id FROM %i WHERE author_id IS NOT NULL LIMIT 500', Eh_Feedback_Schema::table( 'comments' ) )
					);
					$ids       = array_merge( $ids, array_map( 'intval', $reporters ), array_map( 'intval', $authors ) );
				} else {
					$ids[] = (int) $uid;
				}
				$ids    = array_values( array_unique( array_filter( $ids ) ) );
				$people = array();
				if ( array() !== $ids ) {
					foreach ( get_users(
						array(
							'include' => $ids,
							'fields'  => array( 'ID', 'display_name' ),
							'orderby' => 'display_name',
							'number'  => 1000,
						)
					) as $user ) {
						$people[] = array(
							'user_id'      => (string) (int) $user->ID,
							'display_name' => (string) $user->display_name,
							'role'         => Eh_Feedback_Permissions::is_team( (int) $user->ID ) ? 'member' : 'client',
							'email'        => null,
						);
					}
				}
				return array( $people, 200 );
			}
		);
	}

	/**
	 * GET /tickets/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_ticket( $request ) {
		return self::run(
			$request,
			false,
			static function ( $uid ) use ( $request ) {
				return array( self::detail( self::visible_ticket( $uid, $request ), $uid ), 200 );
			}
		);
	}

	/**
	 * GET /tickets/number/<n>: which ticket has this number (the board's address #/t/<n>). Only
	 * { id, project_id } of a ticket the user may see; missing and "not yours" are the same 404.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_ticket_by_number( $request ) {
		return self::run(
			$request,
			false,
			static function ( $uid ) use ( $request ) {
				$ticket = Eh_Feedback_Links::find_ticket_by_code( (string) $request->get_param( 'number' ) );
				if ( null === $ticket || ! Eh_Feedback_Permissions::can_view_ticket( $uid, $ticket ) ) {
					throw new Eh_Feedback_Http_Error( 404, 'not_found' );
				}
				return array(
					array(
						'id'         => (string) $ticket['id'],
						'project_id' => (string) $ticket['project_id'],
					),
					200,
				);
			}
		);
	}

	/**
	 * GET /tickets/<id>/comments: team sees all, a client only the comments marked for them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_comments( $request ) {
		return self::run(
			$request,
			false,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				$ticket = self::visible_ticket( $uid, $request );
				// The newest MAX_COMMENTS, oldest first (a very long thread loses its oldest
				// comments, never the newest ones: stress test 2026-12).
				$rows   = array_reverse(
					(array) $wpdb->get_results(
						$wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id = %s ORDER BY created_at DESC, id DESC LIMIT %d', Eh_Feedback_Schema::table( 'comments' ), $ticket['id'], self::MAX_COMMENTS ),
						ARRAY_A
					)
				);
				$out     = array();
				$grouped = Eh_Feedback_Attachments::grouped( $ticket['id'] );
				$known   = array();
				foreach ( (array) $rows as $row ) {
					$known[ (string) $row['id'] ] = $row;
				}
				foreach ( (array) $rows as $row ) {
					if ( Eh_Feedback_Permissions::can_view_comment( $uid, $row, $ticket ) ) {
						$out[] = self::comment_shape( $row, $uid, $ticket, $grouped, $known );
					}
				}
				return array( $out, 200 );
			}
		);
	}

	/**
	 * GET /tickets/<id>/activity: the history of a ticket you may see (newest first).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_activity( $request ) {
		return self::run(
			$request,
			false,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				$ticket = self::visible_ticket( $uid, $request );
				$rows   = $wpdb->get_results(
					$wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id = %s ORDER BY created_at DESC, id DESC LIMIT 100', Eh_Feedback_Schema::table( 'activity' ), $ticket['id'] ),
					ARRAY_A
				);
				$out    = array();
				$seen   = array(); // Comment ID => may this person see it (one lookup per comment).
				foreach ( (array) $rows as $row ) {
					$from = $row['from_value'];
					$to   = $row['to_value'];
					if ( 'split_into' === $row['action'] || 'split_from' === $row['action'] ) {
						// The other ticket is named only to people who may see it.
						$link = json_decode( (string) $to, true );
						$ref  = is_array( $link ) && isset( $link['ticket'] ) ? self::ticket_ref( $link['ticket'], $uid ) : null;
						if ( null === $ref ) {
							continue;
						}
						$from = null;
						$to   = $ref;
					} elseif ( 'comment_delete' === $row['action'] ) {
						// "Deleted a comment": a client never hears of a team-only one. No text is kept.
						if ( Eh_Feedback_Permissions::VIS_CLIENT !== (string) $from && Eh_Feedback_Permissions::AS_TEAM !== Eh_Feedback_Permissions::ticket_role( $uid, $ticket ) ) {
							continue;
						}
						$from = null;
						$to   = null;
					} elseif ( 'text_edit' === $row['action'] || 'title_edit' === $row['action'] || 'comment_edit' === $row['action'] ) {
						$from = self::edit_value( $from );
						$to   = self::edit_value( $to );
						if ( null === $from || null === $to ) {
							continue; // Damaged row: leave it out rather than guess.
						}
						if ( 'comment_edit' === $row['action'] ) {
							// The old and new text of a comment are as private as the comment itself:
							// a client never sees the edits of a team-only comment.
							$cid = $to['comment'];
							if ( ! isset( $seen[ $cid ] ) ) {
								$seen[ $cid ] = Eh_Feedback_Permissions::can_view_comment( $uid, Eh_Feedback_Store::get( 'comments', $cid ), $ticket );
							}
							if ( ! $seen[ $cid ] ) {
								continue;
							}
						}
						unset( $from['comment'], $to['comment'] );
					}
					$out[] = array(
						'id'         => $row['id'],
						'ticket_id'  => $row['ticket_id'],
						'actor_id'   => self::uid_text( $row['actor_id'] ),
						'action'     => (string) $row['action'],
						'from_value' => $from,
						'to_value'   => $to,
						'at'         => (string) self::iso( $row['created_at'] ),
					);
				}
				return array( $out, 200 );
			}
		);
	}

	/**
	 * One side of a text edit in the history: array( 'text', 'format', 'comment' ), or null.
	 *
	 * @param mixed $stored JSON from the activity table.
	 * @return array{text:string,format:string,comment:string}|null
	 */
	private static function edit_value( $stored ) {
		$v = is_string( $stored ) ? json_decode( $stored, true ) : null;
		if ( ! is_array( $v ) || ! isset( $v['text'] ) || ! is_string( $v['text'] ) ) {
			return null;
		}
		return array(
			'text'    => $v['text'],
			'format'  => self::format_of( array( 'body_format' => isset( $v['format'] ) ? $v['format'] : '' ) ),
			'comment' => isset( $v['comment'] ) && is_string( $v['comment'] ) ? $v['comment'] : '',
		);
	}

	/**
	 * Another ticket as a link (id, code, short link), or null when it is missing or this person
	 * may not see it (so a split never reveals a ticket).
	 *
	 * @param mixed $ticket_id Ticket UUID.
	 * @param int   $uid       Viewer.
	 * @return array{id:string,code:string,link:string}|null
	 */
	private static function ticket_ref( $ticket_id, $uid ) {
		if ( ! is_string( $ticket_id ) || '' === $ticket_id ) {
			return null;
		}
		$t = Eh_Feedback_Store::get( 'tickets', $ticket_id );
		if ( ! Eh_Feedback_Permissions::can_view_ticket( $uid, $t ) ) {
			return null;
		}
		return array(
			'id'     => (string) $t['id'],
			'number' => Eh_Feedback_Links::ticket_number( $t ),
			'code'   => Eh_Feedback_Links::ticket_code( $t ),
			'link'   => Eh_Feedback_Links::ticket_link( $t ),
		);
	}

	/**
	 * The tickets made from this ticket's comments that this person may see.
	 *
	 * @param string $ticket_id Ticket UUID.
	 * @param int    $uid       Viewer.
	 * @return array<int,array{id:string,code:string,link:string}>
	 */
	private static function split_into( $ticket_id, $uid ) {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i WHERE split_from = %s ORDER BY number ASC LIMIT 50', Eh_Feedback_Schema::table( 'tickets' ), $ticket_id )
		);
		$out = array();
		foreach ( (array) $ids as $one ) {
			$ref = self::ticket_ref( (string) $one, $uid );
			if ( null !== $ref ) {
				$out[] = $ref;
			}
		}
		return $out;
	}
}
