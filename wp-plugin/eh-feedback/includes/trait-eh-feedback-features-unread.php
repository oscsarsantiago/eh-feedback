<?php
/**
 * What the board loads with the tickets (folded groups, tags, comment counts, Done this week) and the "new activity" dots.
 *
 * Part of Eh_Feedback_Features (a trait, so the class and its method names stay the same; the rules every
 * route follows are at the top of class-eh-feedback-features.php).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * What the board loads with the tickets (folded groups, tags, comment counts, Done this week) and the "new activity" dots.
 */
trait Eh_Feedback_Features_Unread {
	/**
	 * Extra board data for one person: their folded groups, the tags (and which tickets have which)
	 * and the tickets with new activity. Only for the tickets already allowed by the permission layer.
	 *
	 * @param int                            $uid  User ID.
	 * @param array<int,array<string,mixed>> $rows The ticket rows the board shows.
	 * @return array<string,mixed>
	 */
	public static function board_extras( $uid, array $rows ) {
		global $wpdb;
		$ticket_ids = array();
		foreach ( $rows as $row ) {
			$ticket_ids[] = (string) $row['id'];
		}
		$prefs = array();
		foreach ( (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT group_id, collapsed, seen_at FROM %i WHERE user_id = %d', Eh_Feedback_Schema::table( 'column_group_prefs' ), (int) $uid ),
			ARRAY_A
		) as $p ) {
			$prefs[] = array(
				'group_id'  => $p['group_id'],
				'collapsed' => ! empty( $p['collapsed'] ),
				'seen_at'   => (string) Eh_Feedback_Board::iso( $p['seen_at'] ),
			);
		}
		$links = array();
		$used  = array();
		list( $in, $values ) = self::in_list( $ticket_ids );
		if ( array() !== $values ) {
			$sql = $wpdb->prepare( "SELECT ticket_id, tag_id FROM %i WHERE ticket_id IN ($in) LIMIT 20000", array_merge( array( Eh_Feedback_Schema::table( 'ticket_tags' ) ), $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Placeholders only.
			foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $l ) { // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Prepared just above.
				$links[] = array(
					'ticket_id' => $l['ticket_id'],
					'tag_id'    => $l['tag_id'],
				);
				$used[ (string) $l['tag_id'] ] = true;
			}
		}
		// The team gets every tag (to pick from). A client only gets the names of tags on tickets they
		// may see (W6): tag names are the team's own labels and can say more than the client should read.
		$team = Eh_Feedback_Permissions::is_team( $uid );
		$tags = array();
		foreach ( self::all_tags() as $t ) {
			if ( $team || isset( $used[ (string) $t['id'] ] ) ) {
				$tags[] = self::tag_shape( $t );
			}
		}
		return array(
			'prefs'       => $prefs,
			'tags'        => $tags,
			'ticket_tags' => $links,
			'unread'      => self::unread_ids( $uid, $values ),
			// After unread_ids(): it sets this person's "since" the first time.
			'comments'    => self::comment_counts( $uid, $values ),
			// 0.11.0: the board's headline "Done this week" (only tickets this person may see).
			'done_week'   => self::done_this_week( $values ),
		);
	}

	/**
	 * How many of these tickets are in a Done column now and were moved there in the last 7 days.
	 *
	 * @param string[] $ticket_ids Ticket UUIDs (already limited to what the person may see).
	 * @return int
	 */
	private static function done_this_week( array $ticket_ids ) {
		global $wpdb;
		list( $in, $values ) = self::in_list( $ticket_ids );
		if ( array() === $values ) {
			return 0;
		}
		$args = array_merge(
			array( Eh_Feedback_Schema::table( 'activity' ), Eh_Feedback_Schema::table( 'tickets' ), Eh_Feedback_Schema::table( 'columns' ), gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ),
			$values
		);
		$sql  = 'SELECT COUNT(DISTINCT a.ticket_id) FROM %i a JOIN %i t ON t.id = a.ticket_id JOIN %i c ON c.id = t.column_id AND c.is_done = 1'
			. " WHERE a.action = 'column_id' AND a.to_value = t.column_id AND a.created_at >= %s AND a.ticket_id IN ($in)";
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Placeholders only.
	}

	/**
	 * Per ticket: how many comments this person may read, and how many of those are by someone else
	 * and newer than the last time they opened the ticket (the same rule as the "new activity" dot).
	 * One grouped query for the whole board. A client never counts a team-only comment. Tickets
	 * without comments are left out.
	 *
	 * @param int      $uid        User ID.
	 * @param string[] $ticket_ids Ticket UUIDs (already limited to what the person may see).
	 * @return array<int,array{ticket_id:string,total:int,unread:int}>
	 */
	private static function comment_counts( $uid, array $ticket_ids ) {
		global $wpdb;
		list( $in, $values ) = self::in_list( $ticket_ids );
		if ( array() === $values ) {
			return array();
		}
		$since = get_user_option( self::UNREAD_SINCE_META, (int) $uid );
		if ( ! is_string( $since ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since ) ) {
			$since = Eh_Feedback_Store::now();
		}
		$vis  = self::comment_cond( $uid );
		$args = array_merge(
			array( (int) $uid, $since, Eh_Feedback_Schema::table( 'comments' ), Eh_Feedback_Schema::table( 'ticket_reads' ), (int) $uid ),
			$values
		);
		$sql  = 'SELECT c.ticket_id, COUNT(*) AS total,'
			. ' SUM(CASE WHEN (c.author_id IS NULL OR c.author_id <> %d) AND c.created_at > COALESCE(r.seen_at, %s) THEN 1 ELSE 0 END) AS unread'
			. ' FROM %i c LEFT JOIN %i r ON r.ticket_id = c.ticket_id AND r.user_id = %d'
			. " WHERE c.ticket_id IN ($in) AND $vis GROUP BY c.ticket_id";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Placeholders only; $vis is one of two fixed strings.
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'ticket_id' => (string) $row['ticket_id'],
				'total'     => (int) $row['total'],
				'unread'    => (int) $row['unread'],
			);
		}
		return $out;
	}

	/**
	 * Tickets (of the given IDs, which the caller already limited to what the person may see) with a
	 * change or a comment by someone else since the person last opened them. Comments count only if
	 * the person may read them, so a team-only comment never makes a ticket look new to a client.
	 * "Since" is the first time this person loaded the board (no flood of dots for old tickets).
	 *
	 * @param int      $uid        User ID.
	 * @param string[] $ticket_ids Ticket UUIDs.
	 * @return string[]
	 */
	private static function unread_ids( $uid, array $ticket_ids ) {
		global $wpdb;
		if ( array() === $ticket_ids ) {
			return array();
		}
		// Per site (get_user_option); it also reads an older network-wide value.
		$since = get_user_option( self::UNREAD_SINCE_META, (int) $uid );
		if ( ! is_string( $since ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since ) ) {
			$since = Eh_Feedback_Store::now();
			update_user_option( (int) $uid, self::UNREAD_SINCE_META, $since );
		}
		list( $in, $values ) = self::in_list( $ticket_ids );
		$vis  = self::comment_cond( $uid );
		$args = array_merge(
			array( Eh_Feedback_Schema::table( 'tickets' ), Eh_Feedback_Schema::table( 'ticket_reads' ), (int) $uid ),
			$values,
			array( Eh_Feedback_Schema::table( 'activity' ), (int) $uid, $since, Eh_Feedback_Schema::table( 'comments' ), (int) $uid, $since )
		);
		$sql  = "SELECT t.id FROM %i t LEFT JOIN %i r ON r.ticket_id = t.id AND r.user_id = %d WHERE t.id IN ($in) AND ("
			. ' EXISTS (SELECT 1 FROM %i a WHERE a.ticket_id = t.id AND (a.actor_id IS NULL OR a.actor_id <> %d) AND a.created_at > COALESCE(r.seen_at, %s))'
			. " OR EXISTS (SELECT 1 FROM %i c WHERE c.ticket_id = t.id AND (c.author_id IS NULL OR c.author_id <> %d) AND c.created_at > COALESCE(r.seen_at, %s) AND $vis)"
			. ')';
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Placeholders only; $vis is one of two fixed strings.
		return array_values( array_map( 'strval', (array) $ids ) );
	}

	/**
	 * POST /tickets/<id>/seen: you opened it. Only for a ticket you may see.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function route_seen( $request ) {
		return Eh_Feedback_Board::run(
			$request,
			true,
			static function ( $uid ) use ( $request ) {
				$ticket = Eh_Feedback_Board::visible_ticket( $uid, $request );
				self::upsert_own( 'ticket_reads', 'ticket_id', $uid, $ticket['id'], array() );
				return array( array( 'ok' => true ), 200 );
			},
			false
		);
	}
}
