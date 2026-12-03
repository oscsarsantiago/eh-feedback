<?php
/**
 * REST routes for the dashboard (W3), namespace eh-feedback/v1. The WordPress data layer behind
 * dashboard/src/api-wp.ts.
 *
 *   GET  /project                          The site's project, your role (member/client), who you are.
 *   GET  /board                            Columns, column groups, ticket types, the tickets YOU may see.
 *   GET  /people                           Names for assignee/reviewer pickers and "who wrote this" (no emails).
 *   GET  /tickets/<id>                     One ticket with its capture details (guest contact: team only).
 *   GET  /tickets/number/<n>               Which ticket has number n: { id, project_id } (the address #/t/<n>).
 *   POST /tickets/<id>                     Visibility, priority, assignee, reviewer, deadline (team only).
 *   POST /tickets/<id>/text                Edit the ticket's text (team, or the client who reported it).
 *   POST /tickets/<id>/title               Edit the ticket's title (the same people).
 *   GET  /tickets/<id>/comments            Comments you may see.      POST: add one.
 *   POST /tickets/<id>/comments/<cid>/update  Edit a comment's text (its author; owners: any).
 *   POST /tickets/<id>/comments/<cid>/split   Make a new ticket from a comment (team; a client: own comment).
 *   POST /tickets/<id>/comments/<cid>/delete  Delete a comment (the people who may edit it; not step markers).
 *   GET  /tickets/<id>/activity            History.
 *   POST /tickets/<id>/signoff             Approve / reopen a ticket in a Done column.
 *   POST /tickets/<id>/review              "Ready for review" / "Done" / "Needs more work" (0.11.0).
 *   POST /ticket-moves                     Move / reorder tickets (team only).
 *   POST /columns, /columns/<id>, /columns/<id>/delete, /column-moves   Column CRUD (team only).
 *
 * The W4 routes (groups, tags, search, archive, delete, mentions, notifications, unread) are in
 * Eh_Feedback_Features and follow the same rules (it calls run() below).
 *
 * Rules on every route (the same as the widget routes in Eh_Feedback_Rest):
 * - logged in AND a valid REST nonce, else refused (never silently treated as someone else);
 * - writes must come from this site (Origin) and are rate limited per person;
 * - the person must be allowed to use the dashboard (Eh_Feedback_Permissions::can_use_dashboard);
 * - every ticket row goes through Eh_Feedback_Permissions: lists through ticket_where(), single
 *   tickets through can_view_ticket(), changes through can_edit_ticket(). A ticket that does not
 *   exist and one you may not see answer the same 404;
 * - everything sent is untrusted and checked here; everything returned is plain data (the
 *   dashboard shows it as text, never as HTML); no emails except guest contacts, team only.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard REST routes.
 */
class Eh_Feedback_Board {

	use Eh_Feedback_Board_Reading;
	use Eh_Feedback_Board_Texts;
	use Eh_Feedback_Board_Tickets;
	use Eh_Feedback_Board_Steps;
	use Eh_Feedback_Board_Columns;
	use Eh_Feedback_Board_Stages;

	const MAX_BODY_BYTES    = 65536;
	const MAX_COMMENT_CHARS = 5000;
	const MAX_TICKET_CHARS  = 20000; // The same as the widget's limit (Eh_Feedback_Intake).
	const MAX_TITLE_CHARS   = 200;   // The column's size.

	/** The most comments GET /tickets/<id>/comments sends (the newest ones). */
	const MAX_COMMENTS = 500;

	/**
	 * How a text is stored: 'text' (plain, as typed; everything the widget sends) or 'md' (the
	 * board's rich-text editor: a small Markdown subset). Both are only ever shown as text by the
	 * board's own renderer, never as HTML (see dashboard/src/richtext.ts).
	 */
	const FORMATS = array( 'text', 'md' );
	const MAX_MOVES         = 100;
	const MAX_COLUMNS       = 50;
	const MAX_BOARD_TICKETS = 1000;

	const PRIORITIES = array( 'low', 'normal', 'high', 'urgent' );
	/** What the assignee should do next (the ticket's "Next step"): a fixed list, never free text. */
	const NEXT_ACTIONS = array( 'fix', 'check', 'reply', 'decide', 'write', 'review', 'plan' );
	/** What the pickers offer (board and feedback button): the four short words. The rest stay valid for older tickets. Same list as shared/words.ts ACTION_CHOICES. */
	const NEXT_ACTION_CHOICES = array( 'fix', 'reply', 'review', 'decide' );

	/** Comment markers left by the ticket's handoffs ("Next step"): never free text, the note is the body. */
	const MARKERS = array( 'handoff', 'done', 'changes', 'closed' );

	/** The handoff decisions of POST /tickets/<id>/review (the older ready/approve/rework still work). */
	const STEP_DECISIONS = array( 'handoff', 'done', 'changes', 'close' );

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
		$can = array( 'Eh_Feedback_Rest', 'can_read_files' ); // Logged in + nonce + may use the dashboard; per-row checks follow in the handlers.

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

		$add( '/project', 'GET', 'route_project' );
		$add( '/board', 'GET', 'route_board' );
		$add( '/people', 'GET', 'route_people' );
		$add( '/tickets/create', 'POST', 'route_create_ticket' );
		$add( '/tickets/' . $id, 'GET', 'route_ticket' );
		$add( '/tickets/number/(?P<number>[1-9][0-9]{0,9})', 'GET', 'route_ticket_by_number' );
		$add( '/tickets/' . $id . '/update', 'POST', 'route_update_ticket' );
		$add( '/tickets/' . $id . '/text', 'POST', 'route_edit_ticket_text' );
		$add( '/tickets/' . $id . '/title', 'POST', 'route_edit_title' );
		$add( '/tickets/' . $id . '/comments/(?P<cid>[0-9a-fA-F-]{36})/update', 'POST', 'route_edit_comment' );
		$add( '/tickets/' . $id . '/comments/(?P<cid>[0-9a-fA-F-]{36})/split', 'POST', 'route_split_comment' );
		$add( '/tickets/' . $id . '/comments/(?P<cid>[0-9a-fA-F-]{36})/delete', 'POST', 'route_delete_comment' );
		$add( '/tickets/' . $id . '/comments', 'GET', 'route_comments' );
		$add( '/tickets/' . $id . '/comments/add', 'POST', 'route_add_comment' );
		$add( '/tickets/' . $id . '/activity', 'GET', 'route_activity' );
		$add( '/tickets/' . $id . '/signoff', 'POST', 'route_signoff' );
		$add( '/tickets/' . $id . '/review', 'POST', 'route_review' );
		$add( '/ticket-moves', 'POST', 'route_ticket_moves' );
		$add( '/columns/create', 'POST', 'route_create_column' );
		$add( '/columns/' . $id . '/update', 'POST', 'route_update_column' );
		$add( '/columns/' . $id . '/delete', 'POST', 'route_delete_column' );
		$add( '/column-moves', 'POST', 'route_column_moves' );
	}

	/**
	 * Runs a handler with the checks every dashboard route needs. The handler gets the user ID and
	 * returns array( data, status ).
	 *
	 * @param WP_REST_Request $request Request.
	 * @param bool            $write   A change (POST): Origin must be this site, and it is rate limited.
	 * @param callable        $handler function( int $uid ): array.
	 * @param bool            $count   False for light own-state writes (folded group, "seen", "read"): checked, not counted.
	 * @return WP_REST_Response|WP_Error
	 * @throws Eh_Feedback_Http_Error Raised inside and answered as an error here.
	 */
	public static function run( $request, $write, $handler, $count = true ) {
		try {
			Eh_Feedback_Rest::check_origin( $request, $write );
			$uid = Eh_Feedback_Rest::current_user( $request );
			if ( ! Eh_Feedback_Permissions::can_use_dashboard( $uid ) ) {
				throw new Eh_Feedback_Http_Error( $uid > 0 ? 404 : 401, $uid > 0 ? 'not_found' : 'login_required' );
			}
			if ( $write && $count && ! Eh_Feedback_Guard::hit( 'board_write_10m', 'u' . $uid ) ) {
				throw new Eh_Feedback_Http_Error( 429, 'rate_limited' );
			}
			$out = call_user_func( $handler, $uid );
			return Eh_Feedback_Rest::respond( $out[0], $out[1] );
		} catch ( Eh_Feedback_Http_Error $e ) {
			return Eh_Feedback_Rest::error( $e->status, $e->error_code );
		} catch ( RuntimeException $e ) {
			return Eh_Feedback_Rest::error( 500, 'database_error' );
		}
	}

	/**
	 * The JSON object sent with a change. Size-limited; must be a JSON object.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 * @throws Eh_Feedback_Http_Error Wrong type, too large or not an object.
	 */
	public static function body( $request ) {
		$ct = $request->get_content_type();
		if ( ! is_array( $ct ) || ! isset( $ct['value'] ) || 'application/json' !== $ct['value'] ) {
			throw new Eh_Feedback_Http_Error( 415, 'unsupported_media_type' );
		}
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY_BYTES ) {
			throw new Eh_Feedback_Http_Error( 413, 'too_large' );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_request' );
		}
		return $data;
	}

	/**
	 * Refuses (403) anyone who is not on the team.
	 *
	 * @param int $uid User ID.
	 * @throws Eh_Feedback_Http_Error Not team.
	 */
	public static function require_team( $uid ) {
		if ( ! Eh_Feedback_Permissions::is_team( $uid ) ) {
			throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
		}
	}

	/**
	 * A ticket the user may see. Missing and "not yours" are the same 404.
	 *
	 * @param int             $uid     User ID.
	 * @param WP_REST_Request $request Request (param `id`).
	 * @return array<string,mixed>
	 * @throws Eh_Feedback_Http_Error 404.
	 */
	public static function visible_ticket( $uid, $request ) {
		$ticket = Eh_Feedback_Store::get( 'tickets', strtolower( (string) $request->get_param( 'id' ) ) );
		if ( ! Eh_Feedback_Permissions::can_view_ticket( $uid, $ticket ) ) {
			throw new Eh_Feedback_Http_Error( 404, 'not_found' );
		}
		return $ticket;
	}

	/**
	 * Strict number (JSON number, finite, within a sane range).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_position( $value ) {
		return ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value ) && abs( (float) $value ) <= 1e12;
	}

	/**
	 * Plain text from a person: trimmed, control characters removed, at most $max characters.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Longest allowed.
	 * @return string '' if not a usable string.
	 */
	public static function clean_text( $value, $max ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
			return ''; // Not text, or not valid UTF-8.
		}
		$text = trim( (string) preg_replace( Eh_Feedback_Intake::CONTROL_CHARS, '', $value ) );
		return mb_strlen( $text ) > $max ? '' : $text;
	}

	/**
	 * MySQL UTC time to ISO 8601 ("2026-11-30T10:00:00Z"), or null.
	 *
	 * @param mixed $mysql Value from the database.
	 * @return string|null
	 */
	public static function iso( $mysql ) {
		if ( ! is_string( $mysql ) || '' === $mysql || 0 === strpos( $mysql, '0000' ) ) {
			return null;
		}
		$time = strtotime( $mysql . ' UTC' );
		return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * A user ID as the dashboard wants it (text), or null.
	 *
	 * @param mixed $id User ID from the database.
	 * @return string|null
	 */
	public static function uid_text( $id ) {
		return ( null === $id || '' === $id || (int) $id <= 0 ) ? null : (string) (int) $id;
	}

	/**
	 * Writes one history row. History is nice to have: a failure never blocks the change.
	 *
	 * @param string $ticket_id Ticket UUID.
	 * @param int    $uid       Who did it.
	 * @param string $action    What changed (a column name, as hosted).
	 * @param mixed  $from      Old value.
	 * @param mixed  $to        New value.
	 */
	public static function log( $ticket_id, $uid, $action, $from, $to ) {
		try {
			Eh_Feedback_Store::insert(
				'activity',
				array(
					'ticket_id'  => $ticket_id,
					'actor_id'   => (int) $uid > 0 ? (int) $uid : null, // 0 = the system (auto-archive).
					'action'     => $action,
					'from_value' => null === $from ? null : (string) $from,
					'to_value'   => null === $to ? null : (string) $to,
				)
			);
		} catch ( RuntimeException $e ) {
			unset( $e );
		}
	}

	/**
	 * The site's project in the dashboard's shape.
	 *
	 * @param array<string,mixed> $p Project row.
	 * @return array<string,mixed>
	 */
	public static function project_shape( $p ) {
		$name = trim( (string) $p['name'] );
		return array(
			'id'                 => $p['id'],
			'workspace_id'       => '',
			'name'               => '' !== $name ? $name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'public_key'         => '',
			'ticket_prefix'      => $p['ticket_prefix'],
			'allowed_domains'    => array(),
			'client_visibility'  => 'all_clients' === $p['client_visibility'] ? 'all_clients' : 'own',
			'archive_after_days' => null === $p['archive_after_days'] ? null : (int) $p['archive_after_days'],
		);
	}

	/**
	 * A ticket as a board card. Never includes the screenshot's file name, the full browser string (user
	 * agent) or contacts. The short tech line (browser, system, window size) is what the card shows.
	 *
	 * @param array<string,mixed> $t Ticket row.
	 * @return array<string,mixed>
	 */
	public static function summary( $t ) {
		return array(
			'id'          => $t['id'],
			'project_id'  => $t['project_id'],
			'number'      => (int) $t['number'],
			'column_id'   => $t['column_id'],
			'type_id'     => $t['type_id'],
			'position'    => (float) $t['position'],
			'title'       => (string) $t['title'],
			'body'        => (string) $t['body'],
			'body_format' => self::format_of( $t ),
			'priority'    => in_array( $t['priority'], self::PRIORITIES, true ) ? $t['priority'] : 'normal',
			'assignee_id' => self::uid_text( $t['assignee_id'] ),
			'reviewer_id' => self::uid_text( $t['reviewer_id'] ),
			'next_action' => ( isset( $t['next_action'] ) && in_array( $t['next_action'], self::NEXT_ACTIONS, true ) ) ? $t['next_action'] : null,
			'due_date'    => ( is_string( $t['due_date'] ) && '' !== $t['due_date'] && 0 !== strpos( $t['due_date'], '0000' ) ) ? $t['due_date'] : null,
			'signoff'     => in_array( $t['signoff'], array( 'pending', 'approved', 'reopened' ), true ) ? $t['signoff'] : null,
			'visibility'  => Eh_Feedback_Permissions::VIS_MEMBERS === $t['visibility'] ? 'members' : 'client',
			'guest_name'  => null,
			// A marker only: the file name stays on the server (the picture comes from the protected route).
			'screenshot_key' => '' !== (string) $t['screenshot_file'] ? 'yes' : null,
			'page_url'    => '' !== (string) $t['page_url'] ? (string) $t['page_url'] : null,
			'browser'     => '' !== (string) $t['browser'] ? (string) $t['browser'] : null,
			'os'          => '' !== (string) $t['os'] ? (string) $t['os'] : null,
			'viewport_w'  => null === $t['viewport_w'] ? null : (int) $t['viewport_w'],
			'viewport_h'  => null === $t['viewport_h'] ? null : (int) $t['viewport_h'],
			'archived_at' => self::iso( $t['archived_at'] ),
			'created_at'  => (string) self::iso( $t['created_at'] ),
		);
	}

	/**
	 * A ticket with its capture details. The reporter and the guest contact only for people who may see them.
	 *
	 * @param array<string,mixed> $t   Ticket row.
	 * @param int                 $uid User ID of the viewer.
	 * @return array<string,mixed>
	 */
	private static function detail( $t, $uid ) {
		$custom = json_decode( (string) $t['custom_fields'], true );
		$fields = array();
		if ( is_array( $custom ) ) {
			foreach ( $custom as $key => $value ) {
				if ( is_string( $key ) && is_string( $value ) ) {
					$fields[ $key ] = $value;
				}
			}
		}
		$errors = json_decode( (string) $t['console_errors'], true );
		$team   = Eh_Feedback_Permissions::can_see_contact( $uid, $t );
		$out    = self::summary( $t );
		$extra  = array(
			'edited_at'        => self::iso( isset( $t['edited_at'] ) ? $t['edited_at'] : null ),
			// Only whether to offer "Edit" (the edit route checks again).
			'can_edit_text'    => Eh_Feedback_Permissions::can_edit_ticket_text( $uid, $t ),
			// 0.11.0: who checks the fix (the chosen reviewer, else the reporter, else the assignee), and
			// which big buttons this person gets now (the review route checks again).
			'review_by'        => self::uid_text( Eh_Feedback_Permissions::reviewer_of( $t ) ),
			'review_actions'   => self::review_actions( $t, $uid ),
			// The handoff buttons this person gets now (the review route checks again), and who set the step.
			'step_actions'     => self::step_actions( $t, $uid ),
			'step_by'          => self::uid_text( isset( $t['step_by'] ) ? $t['step_by'] : null ),
			// Tickets made from a comment: only those this person may see are named.
			'split_from'       => self::ticket_ref( isset( $t['split_from'] ) ? $t['split_from'] : null, $uid ),
			'split_into'       => self::split_into( $t['id'], $uid ),
			'reporter_id'      => ( $team || (int) $t['reporter_id'] === (int) $uid ) ? self::uid_text( $t['reporter_id'] ) : null,
			// W4b: a marker only, like the screenshot: the file comes from the protected recording route.
			'recording_key'    => '' !== (string) $t['recording_file'] ? 'yes' : null,
			'element_selector' => '' !== (string) $t['element_selector'] ? (string) $t['element_selector'] : null,
			'pin_x'            => null === $t['pin_x'] ? null : (float) $t['pin_x'],
			'pin_y'            => null === $t['pin_y'] ? null : (float) $t['pin_y'],
			'viewport_w'       => null === $t['viewport_w'] ? null : (int) $t['viewport_w'],
			'viewport_h'       => null === $t['viewport_h'] ? null : (int) $t['viewport_h'],
			'screen_w'         => null === $t['screen_w'] ? null : (int) $t['screen_w'],
			'screen_h'         => null === $t['screen_h'] ? null : (int) $t['screen_h'],
			'device_pixel_ratio' => null === $t['device_pixel_ratio'] ? null : (float) $t['device_pixel_ratio'],
			'browser'          => '' !== (string) $t['browser'] ? (string) $t['browser'] : null,
			'browser_version'  => '' !== (string) $t['browser_version'] ? (string) $t['browser_version'] : null,
			'os'               => '' !== (string) $t['os'] ? (string) $t['os'] : null,
			'device'           => '' !== (string) $t['device'] ? (string) $t['device'] : null,
			'console_errors'   => is_array( $errors ) ? array_values( $errors ) : array(),
			'capture_status'   => (string) $t['capture_status'],
			'capture_reason'   => '' !== (string) $t['capture_reason'] ? (string) $t['capture_reason'] : null,
			'custom_fields'    => (object) $fields,
			'content_before'   => '' !== (string) $t['content_before'] ? (string) $t['content_before'] : null,
			'content_after'    => '' !== (string) $t['content_after'] ? (string) $t['content_after'] : null,
			'content_dynamic'  => ! empty( $t['content_dynamic'] ),
			'code'             => Eh_Feedback_Links::ticket_code( $t ),
			'link'             => Eh_Feedback_Links::ticket_link( $t ),
			'contact'          => null,
			// 0.13.0: files of the ticket's text (anyone who may see the ticket may see these).
			'attachments'      => Eh_Feedback_Attachments::of_ticket( $t['id'] ),
		);
		if ( $team ) {
			$contact = self::contact_of( $t['id'] );
			if ( null !== $contact ) {
				$extra['contact'] = $contact;
			}
		}
		return array_merge( $out, $extra );
	}

	/**
	 * A guest's name and email. The caller must already have checked can_see_contact().
	 *
	 * @param string $ticket_id Ticket UUID.
	 * @return array{name:string,email:string}|null
	 */
	private static function contact_of( $ticket_id ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT name, email FROM %i WHERE ticket_id = %s', Eh_Feedback_Schema::table( 'ticket_contacts' ), $ticket_id ),
			ARRAY_A
		);
		return is_array( $row ) ? array(
			'name'  => (string) $row['name'],
			'email' => (string) $row['email'],
		) : null;
	}

	/**
	 * A column in the dashboard's shape.
	 *
	 * @param array<string,mixed> $c Column row.
	 * @return array<string,mixed>
	 */
	private static function column_shape( $c ) {
		return array(
			'id'         => $c['id'],
			'project_id' => $c['project_id'],
			'group_id'   => '' === (string) $c['group_id'] ? null : $c['group_id'],
			'name'       => (string) $c['name'],
			'position'   => (int) $c['position'],
			'is_done'    => ! empty( $c['is_done'] ),
			// 0.15.0: 'new' | 'work' (In progress) | 'review' | 'done'; see trait-eh-feedback-board-stages.php.
			'stage'      => self::stage_of( $c ),
			// 0.13.5: a column for things that need nothing done (e.g. "Resources"): the board hides Next step.
			'no_action'  => ! empty( $c['no_action'] ),
		);
	}

	/**
	 * A comment in the dashboard's shape. `can_edit` only tells the board whether to offer "Edit":
	 * the edit route checks again.
	 *
	 * @param array<string,mixed>      $c       Comment row.
	 * @param int                      $uid     Viewer.
	 * @param array<string,mixed>      $ticket  The comment's ticket row.
	 * @param array<string,mixed>|null $grouped The ticket's files (Eh_Feedback_Attachments::grouped()), or null to look them up.
	 * @param array<string,mixed>|null $known   The ticket's comment rows by ID (to find parents without a query each), or null.
	 * @return array<string,mixed>
	 */
	private static function comment_shape( $c, $uid, $ticket, $grouped = null, $known = null ) {
		// 0.13.0: the comment's files. The caller showed this comment to this person, so its files too.
		$cid   = (string) $c['id'];
		$files = null === $grouped ? Eh_Feedback_Attachments::of_comment( $cid ) : ( isset( $grouped[ $cid ] ) ? $grouped[ $cid ] : array() );
		return array(
			'attachments' => $files,
			'id'          => $c['id'],
			'ticket_id'   => $c['ticket_id'],
			'parent_id'   => self::parent_shape( $c, $uid, $ticket, $known ),
			'author_id'   => self::uid_text( $c['author_id'] ),
			'body'        => (string) $c['body'],
			'body_format' => self::format_of( $c ),
			'visibility'  => Eh_Feedback_Permissions::VIS_MEMBERS === $c['visibility'] ? 'members' : 'client',
			'marker'      => self::marker_shape( $c ),
			'edited_at'   => self::iso( isset( $c['edited_at'] ) ? $c['edited_at'] : null ),
			'created_at'  => (string) self::iso( $c['created_at'] ),
			'can_edit'    => Eh_Feedback_Permissions::can_edit_comment_text( $uid, $c, $ticket ),
			'can_delete'  => Eh_Feedback_Permissions::can_delete_comment( $uid, $c, $ticket ),
			'can_split'   => Eh_Feedback_Permissions::can_split_comment( $uid, $c, $ticket ),
		);
	}

	/**
	 * The comment a reply hangs under (0.14.0), or null. A parent that was deleted keeps its ID, so
	 * the board can show "deleted comment" above the replies; a parent this person may not see is
	 * never named (null), so nothing about it leaks. (A reply is never more visible than its
	 * parent, so that last case should not happen; this is the second lock.)
	 *
	 * @param array<string,mixed>      $c      Comment row.
	 * @param int                      $uid    Viewer.
	 * @param array<string,mixed>      $ticket The comment's ticket row.
	 * @param array<string,mixed>|null $known  The ticket's comment rows by ID, or null to look the parent up.
	 * @return string|null
	 */
	private static function parent_shape( $c, $uid, $ticket, $known = null ) {
		$pid = isset( $c['parent_id'] ) ? (string) $c['parent_id'] : '';
		if ( '' === $pid ) {
			return null;
		}
		$parent = is_array( $known ) && isset( $known[ $pid ] ) ? $known[ $pid ] : Eh_Feedback_Store::get( 'comments', $pid );
		if ( null === $parent ) {
			return $pid;
		}
		return Eh_Feedback_Permissions::can_view_comment( $uid, $parent, $ticket ) ? $pid : null;
	}

	/**
	 * A handoff marker on a comment: { kind, to, action }, or null for an ordinary comment.
	 *
	 * @param array<string,mixed> $c Comment row.
	 * @return array<string,mixed>|null
	 */
	private static function marker_shape( $c ) {
		$kind = isset( $c['marker'] ) ? (string) $c['marker'] : '';
		if ( ! in_array( $kind, self::MARKERS, true ) ) {
			return null;
		}
		$action = isset( $c['marker_action'] ) ? (string) $c['marker_action'] : '';
		return array(
			'kind'   => $kind,
			'to'     => self::uid_text( isset( $c['marker_to'] ) ? $c['marker_to'] : null ),
			'action' => in_array( $action, self::NEXT_ACTIONS, true ) ? $action : null,
		);
	}

	/**
	 * The stored format of a ticket's or comment's text ('text' for anything unknown or older).
	 *
	 * @param array<string,mixed> $row Ticket or comment row.
	 * @return string
	 */
	public static function format_of( $row ) {
		return isset( $row['body_format'] ) && 'md' === $row['body_format'] ? 'md' : 'text';
	}

	/**
	 * The format sent with a text ('text' when left out: older boards).
	 *
	 * @param array<string,mixed> $data Request body.
	 * @return string
	 * @throws Eh_Feedback_Http_Error 400 for anything else.
	 */
	private static function format_from( $data ) {
		if ( ! array_key_exists( 'format', $data ) ) {
			return 'text';
		}
		if ( ! is_string( $data['format'] ) || ! in_array( $data['format'], self::FORMATS, true ) ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_format' );
		}
		return $data['format'];
	}

	/**
	 * The project row, or an error if the install is broken.
	 *
	 * @return array<string,mixed>
	 * @throws RuntimeException No project.
	 */
	public static function project() {
		$project = Eh_Feedback_Store::default_project();
		if ( null === $project ) {
			throw new RuntimeException( 'No project.' );
		}
		return $project;
	}

	/**
	 * A column of the site's project, or a 404.
	 *
	 * @param mixed $id Column UUID.
	 * @return array<string,mixed>
	 * @throws Eh_Feedback_Http_Error 404 if missing or of another project.
	 */
	public static function column( $id ) {
		$column = is_string( $id ) ? Eh_Feedback_Store::get( 'columns', strtolower( $id ) ) : null;
		if ( null === $column || self::project()['id'] !== $column['project_id'] ) {
			throw new Eh_Feedback_Http_Error( 404, 'not_found' );
		}
		return $column;
	}

	/**
	 * How many columns of the project are still "open" (not Done).
	 *
	 * @param string $project_id Project UUID.
	 * @param string $except_id  A column to leave out.
	 * @return int
	 */
	private static function open_columns( $project_id, $except_id = '' ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE project_id = %s AND is_done = 0 AND id <> %s',
				Eh_Feedback_Schema::table( 'columns' ),
				$project_id,
				$except_id
			)
		);
	}

	/**
	 * How many tickets one board answer holds (the filter is for very big sites and for tests).
	 *
	 * @return int At least 1.
	 */
	public static function board_limit() {
		/**
		 * The most tickets the board loads at once.
		 *
		 * @param int $limit Default 1000.
		 */
		return max( 1, (int) apply_filters( 'eh_feedback_board_limit', self::MAX_BOARD_TICKETS ) );
	}
}
