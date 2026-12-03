<?php
/**
 * REST routes for the rest of the dashboard (W4), namespace eh-feedback/v1. Same rules as
 * Eh_Feedback_Board, whose run() wraps every handler (login + nonce + may use the dashboard, Origin
 * and a rate limit on changes, one error shape).
 *
 *   POST /groups/create, /groups/<id>/update, /groups/<id>/delete, /group-moves   Column groups (team only).
 *   POST /groups/<id>/pref                  Fold / unfold a group: your own choice (anyone).
 *   POST /columns/<id>/group                Put a column in a group (team only).
 *   POST /tags/create, /tags/<id>/update, /tags/<id>/delete   Tags (team only; everyone reads them with the board).
 *   POST /tickets/<id>/tags/add, /tickets/<id>/tags/remove    Tag a ticket (team only).
 *   GET  /search?q=                         Tickets whose title, text, answers or comments match (only what YOU may see).
 *   GET  /archived                          Archived tickets you may see.
 *   POST /tickets/<id>/archive              Archive / bring back (team only).
 *   POST /tickets/<id>/delete               Delete a ticket and everything of it, screenshot and recording files included (team only).
 *   POST /tickets/<id>/seen                 "I opened it": the blue dot goes away.
 *   GET  /tickets/<id>/mentionable          Who may be @mentioned in a comment (only people who could read it).
 *   GET  /mentions?ids=                     Mentions of comments you may read.
 *   GET  /notifications, /notifications/count; POST /notifications/read   Your own bell (never someone else's).
 *   POST /archive-done                      Done tickets older than the owner's "archive after N days" (team only).
 *
 * Every ticket row goes through Eh_Feedback_Permissions (lists through ticket_where()); a ticket that
 * does not exist and one you may not see answer the same 404. Text is plain text, never HTML.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard routes for groups, tags, search, history extras, mentions, notifications, unread, archive.
 */
class Eh_Feedback_Features {

	use Eh_Feedback_Features_Unread;
	use Eh_Feedback_Features_Groups;
	use Eh_Feedback_Features_Tags;
	use Eh_Feedback_Features_Archive;
	use Eh_Feedback_Features_Mentions;
	use Eh_Feedback_Features_Notifications;

	const MAX_GROUPS          = 20;
	const MAX_TAGS            = 200;
	const MAX_TAGS_PER_TICKET = 20;
	const MAX_MENTIONS        = 20;
	const MAX_SEARCH_CHARS    = 200;
	const MAX_SEARCH_TERMS    = 5;
	const MAX_SEARCH_HITS     = 100;
	const MAX_ARCHIVED        = 500;
	const MAX_NOTIFICATIONS   = 30;
	const MAX_AUTO_ARCHIVE    = 200;
	const UNREAD_SINCE_META   = 'eh_feedback_unread_since';
	const NOTIFICATION_KINDS  = array( 'assigned', 'review_requested', 'mentioned', 'approved', 'reopened', 'new_client_ticket' );

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public static function routes() {
		$id  = '(?P<id>[0-9a-fA-F-]{36})';
		$can = array( 'Eh_Feedback_Rest', 'can_read_files' );

		$add = static function ( $route, $methods, $callback ) use ( $can ) {
			register_rest_route(
				Eh_Feedback_Rest::NS,
				$route,
				array(
					'methods'             => $methods,
					'callback'            => array( __CLASS__, $callback ),
					'permission_callback' => $can,
				)
			);
		};

		$add( '/groups/create', 'POST', 'route_create_group' );
		$add( '/groups/' . $id . '/update', 'POST', 'route_update_group' );
		$add( '/groups/' . $id . '/delete', 'POST', 'route_delete_group' );
		$add( '/groups/' . $id . '/pref', 'POST', 'route_group_pref' );
		$add( '/group-moves', 'POST', 'route_group_moves' );
		$add( '/columns/' . $id . '/group', 'POST', 'route_column_group' );
		$add( '/tags/create', 'POST', 'route_create_tag' );
		$add( '/tags/' . $id . '/update', 'POST', 'route_update_tag' );
		$add( '/tags/' . $id . '/delete', 'POST', 'route_delete_tag' );
		$add( '/tickets/' . $id . '/tags/add', 'POST', 'route_add_ticket_tag' );
		$add( '/tickets/' . $id . '/tags/remove', 'POST', 'route_remove_ticket_tag' );
		$add( '/search', 'GET', 'route_search' );
		$add( '/archived', 'GET', 'route_archived' );
		$add( '/tickets/' . $id . '/archive', 'POST', 'route_archive' );
		$add( '/tickets/' . $id . '/delete', 'POST', 'route_delete_ticket' );
		$add( '/tickets/' . $id . '/seen', 'POST', 'route_seen' );
		$add( '/tickets/' . $id . '/mentionable', 'GET', 'route_mentionable' );
		$add( '/mentions', 'GET', 'route_mentions' );
		$add( '/notifications', 'GET', 'route_notifications' );
		$add( '/notifications/count', 'GET', 'route_notification_count' );
		$add( '/notifications/read', 'POST', 'route_notifications_read' );
		$add( '/archive-done', 'POST', 'route_archive_done' );
	}

	/**
	 * A UUID from a request value (lowercase), or ''.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function uuid( $value ) {
		return ( is_string( $value ) && Eh_Feedback_Store::is_uuid( $value ) ) ? strtolower( $value ) : '';
	}

	/**
	 * A user ID from a request value (JSON number or digits), or 0.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	private static function user_id_of( $value ) {
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $value ) ) {
			$value = (int) $value;
		}
		return ( is_int( $value ) && $value > 0 ) ? $value : 0;
	}

	/**
	 * SQL condition for the comments a person may read (the alias must be `c`). The ticket itself is
	 * already limited by ticket_where(): team reads every comment, a client only the shared ones.
	 *
	 * @param int $uid User ID.
	 * @return string
	 */
	private static function comment_cond( $uid ) {
		return Eh_Feedback_Permissions::is_team( $uid ) ? '1=1' : "c.visibility = 'client'";
	}

	/**
	 * Writes a person's folded state or "seen" time with no duplicate rows (the tables have a unique key).
	 *
	 * @param string              $table      Table key: 'ticket_reads' or 'column_group_prefs'.
	 * @param string              $subject    Column holding the ticket or group ID.
	 * @param int                 $uid        User ID.
	 * @param string              $subject_id Ticket or group UUID.
	 * @param array<string,mixed> $extra      Other columns to set: name => value (collapsed).
	 * @throws RuntimeException If the row cannot be saved.
	 */
	private static function upsert_own( $table, $subject, $uid, $subject_id, array $extra ) {
		global $wpdb;
		$now  = Eh_Feedback_Store::now();
		$cols = array_merge(
			array(
				'id'         => wp_generate_uuid4(),
				'user_id'    => (int) $uid,
				$subject     => $subject_id,
				'seen_at'    => $now,
				'created_at' => $now,
				'updated_at' => $now,
			),
			$extra
		);
		$set  = array_merge(
			array(
				'seen_at'    => $now,
				'updated_at' => $now,
			),
			$extra
		);
		$names  = array();
		$places = array();
		$args   = array( Eh_Feedback_Schema::table( $table ) );
		foreach ( $cols as $name => $value ) {
			$names[]  = '`' . str_replace( '`', '', $name ) . '`';
			$places[] = is_int( $value ) ? '%d' : '%s';
			$args[]   = $value;
		}
		$sets = array();
		foreach ( $set as $name => $value ) {
			$sets[] = '`' . str_replace( '`', '', $name ) . '` = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[] = $value;
		}
		// Column names come from the fixed lists above, values are placeholders.
		$sql = 'INSERT INTO %i (' . implode( ', ', $names ) . ') VALUES (' . implode( ', ', $places ) . ') ON DUPLICATE KEY UPDATE ' . implode( ', ', $sets );
		if ( false === $wpdb->query( $wpdb->prepare( $sql, $args ) ) ) { // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Prepared in the same call.
			throw new RuntimeException( 'Could not save that.' );
		}
	}

	/**
	 * A group of the site's project, or a 404.
	 *
	 * @param mixed $id Group UUID.
	 * @return array<string,mixed>
	 * @throws Eh_Feedback_Http_Error 404.
	 */
	private static function group( $id ) {
		$group = Eh_Feedback_Store::get( 'column_groups', self::uuid( $id ) );
		if ( null === $group || Eh_Feedback_Board::project()['id'] !== $group['project_id'] ) {
			throw new Eh_Feedback_Http_Error( 404, 'not_found' );
		}
		return $group;
	}

	/**
	 * A group in the dashboard's shape.
	 *
	 * @param array<string,mixed> $g Group row.
	 * @return array<string,mixed>
	 */
	private static function group_shape( $g ) {
		return array(
			'id'                => $g['id'],
			'project_id'        => $g['project_id'],
			'name'              => (string) $g['name'],
			'position'          => (int) $g['position'],
			'collapsed_default' => ! empty( $g['collapsed_default'] ),
		);
	}

	/**
	 * A tag of the site's project, or a 404.
	 *
	 * @param mixed $id Tag UUID.
	 * @return array<string,mixed>
	 * @throws Eh_Feedback_Http_Error 404.
	 */
	private static function tag( $id ) {
		$tag = Eh_Feedback_Store::get( 'tags', self::uuid( $id ) );
		if ( null === $tag || Eh_Feedback_Board::project()['id'] !== $tag['project_id'] ) {
			throw new Eh_Feedback_Http_Error( 404, 'not_found' );
		}
		return $tag;
	}

	/**
	 * A tag in the dashboard's shape.
	 *
	 * @param array<string,mixed> $t Tag row.
	 * @return array<string,mixed>
	 */
	private static function tag_shape( $t ) {
		return array(
			'id'         => $t['id'],
			'project_id' => $t['project_id'],
			'name'       => (string) $t['name'],
		);
	}

	/**
	 * Whether the project already has a tag with this name (capitals do not count).
	 *
	 * @param string $name      Name.
	 * @param string $except_id A tag to leave out.
	 * @return bool
	 */
	private static function tag_name_taken( $name, $except_id = '' ) {
		foreach ( self::all_tags() as $t ) {
			if ( $t['id'] !== $except_id && 0 === strcasecmp( mb_strtolower( (string) $t['name'] ), mb_strtolower( $name ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every tag of the project, by name.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function all_tags() {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %s ORDER BY name ASC LIMIT %d', Eh_Feedback_Schema::table( 'tags' ), Eh_Feedback_Board::project()['id'], self::MAX_TAGS + 1 ),
			ARRAY_A
		);
	}

	/**
	 * Placeholders and values for an IN (...) list of UUIDs. Anything that is not a UUID is dropped.
	 *
	 * @param array<int,mixed> $ids IDs.
	 * @return array{0:string,1:string[]} Example: array( '%s,%s', array( 'a', 'b' ) ).
	 */
	private static function in_list( array $ids ) {
		$clean = array();
		foreach ( $ids as $one ) {
			$one = self::uuid( $one );
			if ( '' !== $one ) {
				$clean[ $one ] = $one;
			}
		}
		$clean = array_values( $clean );
		return array( implode( ',', array_fill( 0, count( $clean ), '%s' ) ), $clean );
	}
}
