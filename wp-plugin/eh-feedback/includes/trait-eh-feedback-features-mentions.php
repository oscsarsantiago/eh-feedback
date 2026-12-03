<?php
/**
 * The @mentions in comments: who may be mentioned, saving them, listing them.
 *
 * Part of Eh_Feedback_Features (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-features.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * The @mentions in comments: who may be mentioned, saving them, listing them.
 */
trait Eh_Feedback_Features_Mentions {
	/**
	 * IDs of everyone whose role is a client role (people who could be mentioned in a shared comment).
	 *
	 * @return int[]
	 */
	private static function client_user_ids() {
		$slugs = array();
		foreach ( array_keys( wp_roles()->get_names() ) as $slug ) {
			if ( Eh_Feedback_Roles::CLIENT === Eh_Feedback_Roles::for_role( $slug ) ) {
				$slugs[] = $slug;
			}
		}
		if ( array() === $slugs ) {
			return array();
		}
		return array_map(
			'intval',
			get_users(
				array(
					'role__in' => $slugs,
					'fields'   => 'ID',
					'number'   => 500,
				)
			)
		);
	}

	/**
	 * May the author mention this person? The permission layer's rule (they could read that very
	 * comment), plus: a client may only mention the team, so names of other clients never leak.
	 *
	 * @param int                 $author     Author.
	 * @param int                 $target     Person to mention.
	 * @param array<string,mixed> $ticket     Ticket row.
	 * @param string              $visibility Comment visibility.
	 * @return bool
	 */
	private static function may_mention( $author, $target, $ticket, $visibility ) {
		if ( $target <= 0 || $target === (int) $author || ! get_userdata( $target ) ) {
			return false;
		}
		if ( ! Eh_Feedback_Permissions::can_mention( $author, $target, $ticket, $visibility ) ) {
			return false;
		}
		return Eh_Feedback_Permissions::is_team( $author ) || Eh_Feedback_Permissions::is_team( $target );
	}

	/**
	 * Checks the people named in a comment. Anyone who may not be mentioned refuses the whole comment.
	 *
	 * @param int                 $uid        Author.
	 * @param array<string,mixed> $ticket     Ticket row.
	 * @param string              $visibility Comment visibility.
	 * @param mixed               $raw        The `mentions` list from the request.
	 * @return int[] Unique user IDs (never the author).
	 * @throws Eh_Feedback_Http_Error 400 invalid_mention.
	 */
	public static function check_mentions( $uid, $ticket, $visibility, $raw ) {
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_MENTIONS ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_mention' );
		}
		$ids = array();
		foreach ( $raw as $one ) {
			$id = self::user_id_of( $one );
			if ( $id === (int) $uid ) {
				continue; // Mentioning yourself does nothing.
			}
			if ( ! self::may_mention( $uid, $id, $ticket, (string) $visibility ) ) {
				throw new Eh_Feedback_Http_Error( 400, 'invalid_mention' );
			}
			$ids[ $id ] = $id;
		}
		return array_values( $ids );
	}

	/**
	 * Saves the mentions of a new comment and tells each person.
	 *
	 * @param array<string,mixed> $comment Comment row.
	 * @param array<string,mixed> $ticket  Ticket row.
	 * @param int[]               $ids     People (already checked).
	 * @param int                 $uid     Author.
	 * @throws RuntimeException If a mention cannot be saved.
	 */
	public static function save_mentions( $comment, $ticket, array $ids, $uid ) {
		foreach ( $ids as $person ) {
			Eh_Feedback_Store::insert(
				'mentions',
				array(
					'comment_id' => $comment['id'],
					'user_id'    => (int) $person,
				)
			);
		}
		foreach ( $ids as $person ) {
			self::notify( (int) $person, $ticket, 'mentioned', $uid );
		}
	}

	/**
	 * GET /tickets/<id>/mentionable?visibility=: people who could read a comment with that visibility
	 * (never yourself, never emails). A client is only offered the team.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_mentionable( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			false,
			static function ( $uid ) use ( $request ) {
				$ticket     = Eh_Feedback_Board::visible_ticket( $uid, $request );
				$visibility = $request->get_param( 'visibility' );
				if ( ! is_string( $visibility ) || ! Eh_Feedback_Permissions::can_post_comment( $uid, $ticket, $visibility ) ) {
					return array( array(), 200 );
				}
				$ids = Eh_Feedback_Board::team_user_ids();
				if ( Eh_Feedback_Permissions::is_team( $uid ) && Eh_Feedback_Permissions::VIS_CLIENT === $visibility ) {
					$ids = array_merge( $ids, array( (int) $ticket['reporter_id'] ), self::client_user_ids() );
				}
				$out = array();
				foreach ( array_values( array_unique( array_filter( $ids ) ) ) as $person ) {
					$user = get_userdata( $person );
					if ( $user && self::may_mention( $uid, (int) $person, $ticket, $visibility ) ) {
						$out[] = array(
							'user_id'      => (string) (int) $person,
							'display_name' => (string) $user->display_name,
							'role'         => Eh_Feedback_Permissions::is_team( (int) $person ) ? 'member' : 'client',
						);
					}
				}
				usort(
					$out,
					static function ( $a, $b ) {
						return strcasecmp( $a['display_name'], $b['display_name'] );
					}
				);
				return array( $out, 200 );
			}
		);
	}

	/**
	 * GET /mentions?ids=a,b,c: who is mentioned in each comment, only for comments you may read.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_mentions( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			false,
			static function ( $uid ) use ( $request ) {
				global $wpdb;
				$raw = $request->get_param( 'ids' );
				$ids = is_string( $raw ) ? array_slice( explode( ',', $raw ), 0, 100 ) : array();
				$ok  = array();
				foreach ( $ids as $one ) {
					$comment = Eh_Feedback_Store::get( 'comments', self::uuid( $one ) );
					$ticket  = null === $comment ? null : Eh_Feedback_Store::get( 'tickets', $comment['ticket_id'] );
					if ( null !== $comment && Eh_Feedback_Permissions::can_view_ticket( $uid, $ticket ) && Eh_Feedback_Permissions::can_view_comment( $uid, $comment, $ticket ) ) {
						$ok[] = $comment['id'];
					}
				}
				list( $in, $values ) = self::in_list( $ok );
				if ( array() === $values ) {
					return array( array(), 200 );
				}
				$sql  = $wpdb->prepare( "SELECT comment_id, user_id FROM %i WHERE comment_id IN ($in) LIMIT 2000", array_merge( array( Eh_Feedback_Schema::table( 'mentions' ) ), $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Placeholders only.
				$rows = (array) $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Prepared just above.
				$out  = array();
				foreach ( $rows as $row ) {
					$out[] = array(
						'comment_id' => $row['comment_id'],
						'user_id'    => (string) (int) $row['user_id'],
					);
				}
				return array( $out, 200 );
			}
		);
	}
}
