<?php
/**
 * REST routes for the widget (namespace eh-feedback/v1). The WordPress variant of docs/widget-api.md.
 *
 *   GET  /session                  Who is sending, ticket types, the guest form token. Public on purpose.
 *   POST /tickets                  Create a ticket (logged-in: REST nonce + Eh_Feedback_Permissions::can_submit;
 *                                  guests: only when switched on, plus the spam checks in Eh_Feedback_Guard).
 *   POST /uploads/<signed link>    The screenshot or the recording for a ticket just created (link valid
 *                                  5 minutes, one file each).
 *   GET  /tickets/<id>/screenshot  The screenshot, only after Eh_Feedback_Permissions::can_view_ticket.
 *   GET  /tickets/<id>/recording   The screen recording (W4b), same check. Played only by /player.
 *   GET  /player                   The sandboxed recording player page (no data in it; W4b).
 *
 * Rules on every route: logged-in callers need the WordPress REST nonce (else refused, never
 * silently treated as someone else); requests from a browser must come from this site (Origin);
 * everything sent is untrusted and checked by Eh_Feedback_Intake; errors are { code, message,
 * data.status } with stable codes and plain-language messages; nothing is cached.
 *
 * The dashboard's routes (board, tickets, comments, columns) are in Eh_Feedback_Board and follow the same rules.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Widget REST routes.
 */
class Eh_Feedback_Rest {

	const NS = 'eh-feedback/v1';

	/** Upload links are good for this long (seconds), as hosted. */
	const UPLOAD_SECONDS = 300;

	/** Signed upload link: hex-encoded JSON claims + "." + signature. */
	const UPLOAD_TOKEN_PATTERN = '/^([0-9a-f]{20,1200})\.([0-9a-f]{64})$/';

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_file' ), 10, 2 );
	}

	/**
	 * Registers the routes.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/session',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'session' ),
				// Public on purpose: tells the widget whether to ask for name + email. Reveals only
				// the caller's own display name (and only to a logged-in caller with a valid nonce).
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/tickets',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create_ticket' ),
				'permission_callback' => array( __CLASS__, 'can_submit' ),
			)
		);
		register_rest_route(
			self::NS,
			'/uploads/(?P<token>[0-9a-f]{20,1200}\.[0-9a-f]{64})',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'upload' ),
				'permission_callback' => array( __CLASS__, 'can_upload' ),
			)
		);
		register_rest_route(
			self::NS,
			'/tickets/(?P<id>[0-9a-fA-F-]{36})/screenshot',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'screenshot' ),
				'permission_callback' => array( __CLASS__, 'can_read_files' ),
			)
		);
		register_rest_route(
			self::NS,
			'/tickets/(?P<id>[0-9a-fA-F-]{36})/recording',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'recording' ),
				'permission_callback' => array( __CLASS__, 'can_read_files' ),
			)
		);
		register_rest_route(
			self::NS,
			'/player',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'player' ),
				'permission_callback' => array( __CLASS__, 'can_read_files' ),
			)
		);
	}

	// ---------------------------------------------------------------- helpers

	/**
	 * Plain-language text for an error code (the widget has its own wording; this is for anyone else).
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	public static function message( $code ) {
		$messages = array(
			'origin_not_allowed'        => __( 'Feedback can only be sent from this website.', 'eh-feedback' ),
			'rate_limited'              => __( 'Too many messages in a short time. Please wait a few minutes and try again.', 'eh-feedback' ),
			'login_required'            => __( 'Please log in to leave feedback.', 'eh-feedback' ),
			'no_project_access'         => __( 'Your account cannot send feedback on this website.', 'eh-feedback' ),
			'rest_cookie_invalid_nonce' => __( 'Your login has expired. Please reload the page and try again.', 'eh-feedback' ),
			'spam_suspected'            => __( 'This message looked automatic, so it was not sent. Please reload the page and try again.', 'eh-feedback' ),
			'too_fast'                  => __( 'That was very quick. Please wait a few seconds and send again.', 'eh-feedback' ),
			'form_expired'              => __( 'The form was open for a long time. Please send again.', 'eh-feedback' ),
			'too_large'                 => __( 'That is too large to send.', 'eh-feedback' ),
			'not_a_recording'           => __( 'That is not a screen recording made by the feedback button.', 'eh-feedback' ),
			'not_found'                 => __( 'Not found.', 'eh-feedback' ),
		);
		return isset( $messages[ $code ] ) ? $messages[ $code ] : __( 'The feedback could not be accepted. Please check it and try again.', 'eh-feedback' );
	}

	/**
	 * A REST error with a stable code.
	 *
	 * @param int    $status HTTP status.
	 * @param string $code   Error code.
	 * @return WP_Error
	 */
	public static function error( $status, $code ) {
		return new WP_Error( $code, self::message( $code ), array( 'status' => (int) $status ) );
	}

	/**
	 * Whether the request carries a valid WordPress REST nonce (header X-WP-Nonce or _wpnonce).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function nonce_ok( $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! is_string( $nonce ) || '' === $nonce ) {
			$nonce = $request->get_param( '_wpnonce' );
		}
		return is_string( $nonce ) && '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * The calling user (0 = guest). A logged-in caller without a valid nonce is refused: a page on
	 * another site must never be able to act with the visitor's login (cross-site request forgery).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int
	 * @throws Eh_Feedback_Http_Error Logged in without a valid nonce.
	 */
	public static function current_user( $request ) {
		$uid = get_current_user_id();
		if ( $uid > 0 && ! self::nonce_ok( $request ) ) {
			throw new Eh_Feedback_Http_Error( 403, 'rest_cookie_invalid_nonce' );
		}
		return $uid;
	}

	/**
	 * Origins (scheme://host[:port]) the widget may send from: this site's home and WordPress
	 * addresses, plus any added with the filter `eh_feedback_allowed_origins` (a site served under
	 * several host names: www and non-www without a redirect, a domain per language, multisite
	 * domain aliases). Used for the request's Origin and, through it, for the page address.
	 *
	 * @return string[]
	 */
	public static function site_origins() {
		$defaults = array( home_url( '/' ), site_url( '/' ) );
		/**
		 * Addresses the feedback widget may send from. Only list addresses that serve THIS site.
		 *
		 * @param string[] $origins Addresses or origins (scheme, host and optional port).
		 */
		$list = apply_filters( 'eh_feedback_allowed_origins', $defaults );
		$out  = array();
		foreach ( is_array( $list ) ? $list : $defaults as $item ) {
			$origin = Eh_Feedback_Intake::origin_of( is_string( $item ) ? $item : '' );
			if ( '' !== $origin ) {
				$out[] = $origin;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The request's Origin must be this site. $required: a browser always sends Origin on POST;
	 * on GET it is only sent cross-site, so there a missing Origin is fine but a foreign one is not.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param bool            $required Origin must be present.
	 * @return string The origin ('' when absent and not required).
	 * @throws Eh_Feedback_Http_Error Foreign or missing origin.
	 */
	public static function check_origin( $request, $required = true ) {
		$raw = $request->get_header( 'Origin' );
		if ( ! $required && ( null === $raw || '' === $raw ) ) {
			return '';
		}
		$origin = Eh_Feedback_Intake::origin_of( (string) $raw );
		if ( '' === $origin || ! in_array( $origin, self::site_origins(), true ) ) {
			throw new Eh_Feedback_Http_Error( 403, 'origin_not_allowed' );
		}
		return $origin;
	}

	/**
	 * Counts a hit; refuses with 429 over the limit.
	 *
	 * @param string $kind Limit kind (Eh_Feedback_Guard::limits()).
	 * @param string $who  Who is counted.
	 * @throws Eh_Feedback_Http_Error Over the limit.
	 */
	private static function limit( $kind, $who ) {
		if ( ! Eh_Feedback_Guard::hit( $kind, $who ) ) {
			throw new Eh_Feedback_Http_Error( 429, 'rate_limited' );
		}
	}

	/**
	 * An answer nobody may cache.
	 *
	 * @param mixed $data   Data.
	 * @param int   $status Status.
	 * @return WP_REST_Response
	 */
	public static function respond( $data, $status = 200 ) {
		$res = new WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store, private' );
		$res->header( 'X-Content-Type-Options', 'nosniff' );
		return $res;
	}

	/**
	 * Ticket types and their questions, for the widget's form.
	 *
	 * @param string $project_id Project UUID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function types_for_widget( $project_id ) {
		global $wpdb;
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT type_key, name, icon, fields FROM %i WHERE project_id = %s ORDER BY position ASC', Eh_Feedback_Schema::table( 'ticket_types' ), $project_id ),
			ARRAY_A
		);
		$types = array();
		foreach ( (array) $rows as $row ) {
			if ( ! in_array( $row['type_key'], Eh_Feedback_Intake::type_keys(), true ) ) {
				continue;
			}
			$types[] = array(
				'key'    => $row['type_key'],
				'name'   => $row['name'],
				'icon'   => '' !== $row['icon'] ? $row['icon'] : null,
				'fields' => Eh_Feedback_Intake::field_schema( $row['fields'] ),
			);
		}
		return $types;
	}

	// ---------------------------------------------------------------- permission callbacks

	/**
	 * POST /tickets: logged in with a nonce and allowed to send feedback, or a guest while guests are on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_submit( $request ) {
		try {
			$uid = self::current_user( $request );
		} catch ( Eh_Feedback_Http_Error $e ) {
			return self::error( $e->status, $e->error_code );
		}
		if ( Eh_Feedback_Permissions::can_submit( $uid ) ) {
			return true;
		}
		return $uid > 0 ? self::error( 403, 'no_project_access' ) : self::error( 401, 'login_required' );
	}

	/**
	 * POST /uploads/<link>: the signed link is the permission. It must be valid, not expired, and
	 * made for this same caller (a logged-in sender needs their nonce again).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_upload( $request ) {
		$claims = self::read_upload_token( (string) $request->get_param( 'token' ) );
		if ( null === $claims ) {
			return self::error( 403, 'invalid_upload_link' );
		}
		try {
			$uid = self::current_user( $request );
		} catch ( Eh_Feedback_Http_Error $e ) {
			return self::error( $e->status, $e->error_code );
		}
		return $uid === $claims['u'] ? true : self::error( 403, 'invalid_upload_link' );
	}

	/**
	 * GET /tickets/<id>/screenshot: logged in with a nonce and able to use the dashboard. The
	 * per-ticket check (can_view_ticket) is in the callback so "missing" and "not yours" look the same.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function can_read_files( $request ) {
		if ( get_current_user_id() <= 0 ) {
			return self::error( 401, 'login_required' );
		}
		if ( ! self::nonce_ok( $request ) ) {
			return self::error( 403, 'rest_cookie_invalid_nonce' );
		}
		return Eh_Feedback_Permissions::can_use_dashboard( get_current_user_id() ) ? true : self::error( 404, 'not_found' );
	}

	// ---------------------------------------------------------------- routes

	/**
	 * GET /session.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function session( $request ) {
		global $wpdb;
		try {
			self::check_origin( $request, false );
			$uid = self::current_user( $request );
			self::limit( 'session_ip_10m', Eh_Feedback_Guard::client_ip() );
		} catch ( Eh_Feedback_Http_Error $e ) {
			return self::error( $e->status, $e->error_code );
		}
		$can    = Eh_Feedback_Permissions::can_submit( $uid );
		$guests = (bool) Eh_Feedback_Settings::get( 'guests_enabled' );
		$data   = array(
			'logged_in'      => $uid > 0,
			'name'           => $uid > 0 ? (string) wp_get_current_user()->display_name : '',
			'can_submit'     => $can,
			'guests_enabled' => $guests,
			'form_token'     => $uid <= 0 && $guests ? Eh_Feedback_Guard::issue_form_token() : '',
		);
		$project = $can ? Eh_Feedback_Store::default_project() : null;
		if ( null !== $project ) {
			$data['types'] = self::types_for_widget( $project['id'] );
		}
		// 0.13.3: team members get the team's extras in the form (priority, who can see it, who it
		// is for and what to do), so they also need the team's names. Nobody else gets them.
		if ( $can && $uid > 0 && Eh_Feedback_Permissions::is_team( $uid ) ) {
			$people = array();
			$ids    = Eh_Feedback_Board::team_user_ids();
			if ( array() !== $ids ) {
				foreach ( get_users(
					array(
						'include' => $ids,
						'fields'  => array( 'ID', 'display_name' ),
						'orderby' => 'display_name',
						'number'  => 200,
					)
				) as $u ) {
					$people[] = array(
						'id'   => (string) $u->ID,
						'name' => (string) $u->display_name,
						'you'  => (int) $u->ID === $uid,
					);
				}
			}
			// 0.14.3: the board's columns, for "Status" (same choices as the ticket view).
			$columns = array();
			$project = Eh_Feedback_Store::default_project();
			if ( null !== $project ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, is_done FROM %i WHERE project_id = %s ORDER BY position ASC LIMIT 100', Eh_Feedback_Schema::table( 'columns' ), $project['id'] ), ARRAY_A ) as $col ) {
					$columns[] = array(
						'id'   => (string) $col['id'],
						'name' => (string) $col['name'],
						'done' => (bool) $col['is_done'],
					);
				}
			}
			$data['team'] = array(
				'people'  => $people,
				'actions' => Eh_Feedback_Board::NEXT_ACTION_CHOICES,
				'columns' => $columns,
			);
		}
		return self::respond( $data );
	}

	/**
	 * POST /tickets.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_ticket( $request ) {
		try {
			return self::respond( self::intake( $request ), 201 );
		} catch ( Eh_Feedback_Http_Error $e ) {
			return self::error( $e->status, $e->error_code );
		} catch ( RuntimeException $e ) {
			return self::error( 500, 'database_error' );
		}
	}

	/**
	 * The intake itself, in order: origin, who, rate limits, size + type, schema, spam checks, save,
	 * guest account (W2b).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed> Answer body.
	 * @throws Eh_Feedback_Http_Error On anything refused.
	 * @throws RuntimeException On a database failure.
	 */
	public static function intake( $request ) {
		global $wpdb;
		// 1. From this site, by someone allowed to send (checked again here: never rely on one place).
		$origin = self::check_origin( $request );
		$uid    = self::current_user( $request );
		if ( ! Eh_Feedback_Permissions::can_submit( $uid ) ) {
			throw new Eh_Feedback_Http_Error( $uid > 0 ? 403 : 401, $uid > 0 ? 'no_project_access' : 'login_required' );
		}
		$ip = Eh_Feedback_Guard::client_ip();
		if ( $uid > 0 ) {
			self::limit( 'user_10m', 'u' . $uid );
		} else {
			self::limit( 'guest_ip_10m', $ip );
			self::limit( 'guest_ip_day', $ip );
		}

		// 2. Size, type and schema.
		$ct = $request->get_content_type();
		if ( ! is_array( $ct ) || ! isset( $ct['value'] ) || 'application/json' !== $ct['value'] ) {
			throw new Eh_Feedback_Http_Error( 415, 'unsupported_media_type' );
		}
		$input = Eh_Feedback_Intake::validate( Eh_Feedback_Intake::decode( $request->get_body() ), $origin, home_url( '/' ) );

		// 3. Spam checks (the trap for everyone; token + per-email limits for guests).
		if ( Eh_Feedback_Guard::trapped( $input['hp'] ) ) {
			throw new Eh_Feedback_Http_Error( 400, 'spam_suspected' );
		}
		if ( $uid > 0 ) {
			if ( null !== $input['guest'] ) {
				throw new Eh_Feedback_Http_Error( 400, 'invalid_guest' ); // Logged in: we know who it is.
			}
		} else {
			if ( null === $input['guest'] ) {
				throw new Eh_Feedback_Http_Error( 400, 'guest_required' );
			}
			$token = Eh_Feedback_Guard::check_form_token( $input['form_token'] );
			if ( '' !== $token ) {
				throw new Eh_Feedback_Http_Error( 400, $token ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed error code, never shown as HTML.
			}
			self::limit( 'guest_email_hour', $input['guest']['email'] );
			self::limit( 'guest_email_day', $input['guest']['email'] );
		}

		// 3b. The team's extras (0.13.3): only from someone on the team, and only to someone on the team.
		$team   = $input['team'];
		$person = null;
		if ( null !== $team ) {
			if ( $uid <= 0 || ! Eh_Feedback_Permissions::is_team( $uid ) ) {
				throw new Eh_Feedback_Http_Error( 403, 'no_permission' );
			}
			if ( null !== $team['assignee_id'] ) {
				$person = Eh_Feedback_Board::team_person( $team['assignee_id'] );
			}
			if ( null !== $team['column_id'] ) {
				try {
					Eh_Feedback_Board::column( $team['column_id'] ); // A column of this board.
				} catch ( Eh_Feedback_Http_Error $e ) {
					throw new Eh_Feedback_Http_Error( 400, 'invalid_column' );
				}
			}
		}

		// 4. The type decides which extra questions may be answered (no type = the default, General).
		$project = Eh_Feedback_Store::default_project();
		if ( null === $project ) {
			throw new RuntimeException( 'No project.' );
		}
		$type_row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, fields FROM %i WHERE project_id = %s AND type_key = %s', Eh_Feedback_Schema::table( 'ticket_types' ), $project['id'], null === $input['type'] ? 'general' : $input['type'] ),
			ARRAY_A
		);
		if ( ! is_array( $type_row ) && null !== $input['type'] ) {
			throw new Eh_Feedback_Http_Error( 400, 'invalid_type' );
		}
		$custom = Eh_Feedback_Intake::check_custom_fields( $input['custom_fields'], Eh_Feedback_Intake::field_schema( is_array( $type_row ) ? $type_row['fields'] : array() ) );

		// 5. Save. Guest name + email go to ticket_contacts (team only), never the tickets table.
		$c    = $input['capture'];
		$ua   = (string) preg_replace( Eh_Feedback_Intake::CONTROL_CHARS, '', (string) $request->get_header( 'User-Agent' ) );
		$data = array(
			'project_id'         => $project['id'],
			'title'              => (string) $input['title'],
			'body'               => $input['body'],
			'custom_fields'      => (string) wp_json_encode( (object) $custom ),
			'reporter_id'        => $uid > 0 ? $uid : null,
			// 0.11.0: the person who asked checks the fix (guests have no account: see route_update_ticket).
			'reviewer_id'        => $uid > 0 ? $uid : null,
			'visibility'         => null !== $team && null !== $team['visibility'] ? $team['visibility'] : Eh_Feedback_Permissions::VIS_CLIENT,
			'page_url'           => $c['page_url'],
			'element_selector'   => (string) $c['element_selector'],
			'pin_x'              => $c['pin_x'],
			'pin_y'              => $c['pin_y'],
			'element_offset_x'   => $c['element_offset_x'],
			'element_offset_y'   => $c['element_offset_y'],
			'viewport_w'         => $c['viewport_w'],
			'viewport_h'         => $c['viewport_h'],
			'screen_w'           => $c['screen_w'],
			'screen_h'           => $c['screen_h'],
			'device_pixel_ratio' => $c['device_pixel_ratio'],
			'browser'            => (string) $c['browser'],
			'browser_version'    => (string) $c['browser_version'],
			'os'                 => (string) $c['os'],
			'device'             => (string) $c['device'],
			'user_agent'         => mb_substr( $ua, 0, 1024 ),
			'console_errors'     => (string) wp_json_encode( $c['console_errors'] ),
			'capture_status'     => $c['capture_status'],
			'capture_reason'     => (string) $c['capture_reason'],
			'content_before'     => (string) $c['content_before'],
			'content_after'      => (string) $c['content_after'],
			'content_dynamic'    => $c['content_dynamic'] ? 1 : 0,
		);
		if ( is_array( $type_row ) ) {
			$data['type_id'] = $type_row['id'];
		}
		if ( null !== $team && null !== $team['priority'] ) {
			$data['priority'] = $team['priority'];
		}
		if ( null !== $team && null !== $team['column_id'] ) {
			$data['column_id'] = strtolower( $team['column_id'] );
		}
		if ( null !== $team && null !== $team['due_date'] ) {
			$data['due_date'] = $team['due_date'];
		}
		$ticket_id = Eh_Feedback_Store::create_ticket( $data );
		if ( null !== $input['guest'] ) {
			try {
				Eh_Feedback_Store::insert(
					'ticket_contacts',
					array(
						'ticket_id' => $ticket_id,
						'name'      => $input['guest']['name'],
						'email'     => $input['guest']['email'],
					)
				);
			} catch ( RuntimeException $e ) {
				Eh_Feedback_Store::delete( 'tickets', $ticket_id ); // No half-saved ticket.
				throw $e;
			}
		}
		try {
			Eh_Feedback_Store::insert(
				'activity',
				array(
					'ticket_id' => $ticket_id,
					'actor_id'  => $uid > 0 ? $uid : null,
					'action'    => 'created',
				)
			);
		} catch ( RuntimeException $e ) {
			// History is nice to have; the ticket itself is saved.
			unset( $e );
		}

		$ticket = Eh_Feedback_Store::get( 'tickets', $ticket_id );
		if ( null !== $person && is_array( $ticket ) ) {
			Eh_Feedback_Board::hand_new_ticket( $ticket, $uid, $person, (string) $team['next_action'] );
			$ticket = Eh_Feedback_Store::get( 'tickets', $ticket_id );
		}

		// 5b. New feedback from a client or a guest: tell the team (the bell). Never fails the ticket.
		Eh_Feedback_Features::notify_new_ticket( $ticket, $uid );

		// 6. Guests: an account + one-time login link by email (W2b). Never fails the ticket, and the
		// answer is the same whether the email is new or already has an account.
		$follow = null;
		if ( null !== $input['guest'] ) {
			$follow = Eh_Feedback_Accounts::after_guest_ticket( $ticket, $input['guest'] );
		}

		// 7. One short-lived upload link for exactly one screenshot file, and (W4b) one for the
		// recording, only while recordings are on and for people whose browser may record.
		$upload = null;
		if ( null !== $input['screenshot'] ) {
			$upload = self::upload_link( $ticket_id, $input['screenshot']['content_type'], $input['screenshot']['size'], $uid, 'shot' );
		}
		$rec_upload = null;
		if ( null !== $input['recording'] && Eh_Feedback_Recordings::may_record( $uid ) ) {
			$rec_upload = self::upload_link( $ticket_id, Eh_Feedback_Files::RECORDING_TYPE, $input['recording']['size'], $uid, 'rec' );
		}
		return array(
			'ref'              => Eh_Feedback_Links::ticket_code( $ticket ),
			'number'           => (int) $ticket['number'],
			'upload'           => $upload,
			'follow'           => $follow,
			'recording_upload' => $rec_upload,
			// 0.11.1: the short link (?eh=n) for a "View ticket" button, logged-in senders only.
			// Opening it runs the usual login + "may see this ticket" check; guests get theirs by email.
			'view'             => $uid > 0 ? Eh_Feedback_Links::ticket_link( $ticket ) : null,
		);
	}

	/**
	 * The answer's description of one upload link.
	 *
	 * @param string $ticket_id    Ticket UUID.
	 * @param string $content_type Announced type.
	 * @param int    $size         Announced size (bytes).
	 * @param int    $uid          Caller (0 = guest).
	 * @param string $kind         'shot' or 'rec'.
	 * @return array<string,mixed>
	 */
	private static function upload_link( $ticket_id, $content_type, $size, $uid, $kind ) {
		$exp   = time() + self::UPLOAD_SECONDS;
		$token = self::upload_token( $ticket_id, $content_type, $size, $uid, $exp, $kind );
		return array(
			'url'        => rest_url( self::NS . '/uploads/' . $token ),
			'method'     => 'POST',
			'headers'    => array( 'Content-Type' => $content_type ),
			'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $exp ),
		);
	}

	/**
	 * A signed upload link for one file of one ticket, for one caller.
	 *
	 * @param string $ticket_id    Ticket UUID.
	 * @param string $content_type Announced type.
	 * @param int    $max          Announced size (bytes).
	 * @param int    $uid          Caller (0 = guest).
	 * @param int    $exp          Expiry (Unix time).
	 * @param string $kind         'shot' (screenshot) or 'rec' (recording, W4b).
	 * @return string
	 */
	public static function upload_token( $ticket_id, $content_type, $max, $uid, $exp, $kind = 'shot' ) {
		$claims = array(
			't' => (string) $ticket_id,
			'c' => (string) $content_type,
			'm' => (int) $max,
			'u' => (int) $uid,
			'e' => (int) $exp,
		);
		if ( 'rec' === $kind ) {
			$claims['k'] = 'rec'; // Links without a kind are screenshots (as before W4b).
		}
		$claims = bin2hex( (string) wp_json_encode( $claims ) );
		return $claims . '.' . Eh_Feedback_Guard::sign( 'upload', $claims );
	}

	/**
	 * Claims of a valid, unexpired upload link, or null.
	 *
	 * @param string $token Link token.
	 * @return array{t:string,c:string,m:int,u:int,e:int,k:string}|null
	 */
	public static function read_upload_token( $token ) {
		if ( ! is_string( $token ) || ! preg_match( self::UPLOAD_TOKEN_PATTERN, $token, $m ) || 0 !== strlen( $m[1] ) % 2 ) {
			return null;
		}
		if ( ! hash_equals( Eh_Feedback_Guard::sign( 'upload', $m[1] ), $m[2] ) ) {
			return null;
		}
		$claims = json_decode( (string) hex2bin( $m[1] ), true );
		if ( ! is_array( $claims ) || ! isset( $claims['t'], $claims['c'], $claims['m'], $claims['u'], $claims['e'] ) ) {
			return null;
		}
		$kind = isset( $claims['k'] ) ? $claims['k'] : 'shot';
		if ( 'rec' === $kind ) {
			$types = array( Eh_Feedback_Files::RECORDING_TYPE => 'json.gz' );
		} elseif ( 'shot' === $kind ) {
			$types = Eh_Feedback_Files::types();
		} else {
			return null;
		}
		if ( ! Eh_Feedback_Store::is_uuid( $claims['t'] ) || ! is_string( $claims['c'] ) || ! isset( $types[ $claims['c'] ] ) || (int) $claims['e'] < time() ) {
			return null;
		}
		return array(
			't' => $claims['t'],
			'c' => $claims['c'],
			'm' => (int) $claims['m'],
			'u' => (int) $claims['u'],
			'e' => (int) $claims['e'],
			'k' => $kind,
		);
	}

	/**
	 * POST /uploads/<link>: the screenshot bytes. 204 on success.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 * @throws Eh_Feedback_Http_Error Only internally: every refusal is caught and answered as an error.
	 */
	public static function upload( $request ) {
		global $wpdb;
		try {
			self::check_origin( $request );
			self::limit( 'upload_ip_10m', Eh_Feedback_Guard::client_ip() );
			$claims = self::read_upload_token( (string) $request->get_param( 'token' ) );
			if ( null === $claims ) {
				throw new Eh_Feedback_Http_Error( 403, 'invalid_upload_link' );
			}
			$ct = $request->get_content_type();
			if ( ! is_array( $ct ) || ! isset( $ct['value'] ) || $ct['value'] !== $claims['c'] ) {
				throw new Eh_Feedback_Http_Error( 415, 'unsupported_media_type' );
			}
			$is_rec = 'rec' === $claims['k'];
			$bytes  = (string) $request->get_body();
			if ( '' === $bytes ) {
				throw new Eh_Feedback_Http_Error( 400, 'empty_upload' );
			}
			if ( strlen( $bytes ) > min( $claims['m'], $is_rec ? Eh_Feedback_Recordings::MAX_BYTES : Eh_Feedback_Files::MAX_BYTES ) ) {
				throw new Eh_Feedback_Http_Error( 413, 'too_large' );
			}
			// The real contents decide, not the claimed type.
			if ( $is_rec && ! Eh_Feedback_Recordings::check( $bytes ) ) {
				throw new Eh_Feedback_Http_Error( 415, 'not_a_recording' );
			}
			if ( ! $is_rec && Eh_Feedback_Files::sniff( $bytes ) !== $claims['c'] ) {
				throw new Eh_Feedback_Http_Error( 415, 'not_an_image' );
			}
			$ticket = Eh_Feedback_Store::get( 'tickets', $claims['t'] );
			if ( null === $ticket ) {
				throw new Eh_Feedback_Http_Error( 404, 'ticket_not_found' );
			}
			if ( '' !== $ticket[ $is_rec ? 'recording_file' : 'screenshot_file' ] ) {
				throw new Eh_Feedback_Http_Error( 409, 'already_uploaded' ); // One file per link.
			}
			if ( $is_rec ) {
				$name    = Eh_Feedback_Files::store_recording( $bytes );
				$changed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET recording_file = %s, recording_bytes = %d, updated_at = %s WHERE id = %s AND recording_file = ''",
						Eh_Feedback_Schema::table( 'tickets' ),
						$name,
						strlen( $bytes ),
						Eh_Feedback_Store::now(),
						$claims['t']
					)
				);
			} else {
				$name    = Eh_Feedback_Files::store( $bytes, $claims['c'] );
				$changed = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET screenshot_file = %s, updated_at = %s WHERE id = %s AND screenshot_file = ''",
						Eh_Feedback_Schema::table( 'tickets' ),
						$name,
						Eh_Feedback_Store::now(),
						$claims['t']
					)
				);
			}
			if ( 1 !== $changed ) {
				Eh_Feedback_Files::delete( $name ); // Lost a race (deleted meanwhile, or a second upload).
				throw new Eh_Feedback_Http_Error( 409, 'already_uploaded' );
			}
		} catch ( Eh_Feedback_Http_Error $e ) {
			return self::error( $e->status, $e->error_code );
		} catch ( RuntimeException $e ) {
			return self::error( 500, 'storage_error' );
		}
		return self::respond( null, 204 );
	}

	/**
	 * GET /tickets/<id>/screenshot: the file, only for people who may see the ticket. Missing
	 * ticket, missing file and "not yours" all answer the same 404.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Eh_Feedback_File_Response|WP_Error
	 */
	public static function screenshot( $request ) {
		return self::ticket_file( $request, 'screenshot_file' );
	}

	/**
	 * GET /tickets/<id>/recording (W4b): the recording file (gzip, as uploaded), only for people who
	 * may see the ticket. Same 404 for missing and "not yours". Sent as a download, never as a page:
	 * the dashboard reads it and hands it to the sandboxed player.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Eh_Feedback_File_Response|WP_Error
	 */
	public static function recording( $request ) {
		return self::ticket_file( $request, 'recording_file' );
	}

	/**
	 * One of a ticket's files, after the "may see this ticket" check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $column  'screenshot_file' or 'recording_file'.
	 * @return Eh_Feedback_File_Response|WP_Error
	 */
	private static function ticket_file( $request, $column ) {
		$ticket = Eh_Feedback_Store::get( 'tickets', strtolower( (string) $request->get_param( 'id' ) ) );
		if ( ! Eh_Feedback_Permissions::can_view_ticket( get_current_user_id(), $ticket ) ) {
			return self::error( 404, 'not_found' );
		}
		$name = (string) $ticket[ $column ];
		$path = Eh_Feedback_Files::path( $name );
		$type = Eh_Feedback_Files::type_of( $name );
		$rec  = 'recording_file' === $column;
		// A screenshot column only ever serves pictures, the recording column only recordings.
		if ( '' === $path || '' === $type || ( Eh_Feedback_Files::RECORDING_TYPE === $type ) !== $rec ) {
			return self::error( 404, 'not_found' );
		}
		$res       = new Eh_Feedback_File_Response( null, 200 );
		$res->file = $path;
		$number    = Eh_Feedback_Links::ticket_number( $ticket );
		$code      = $number > 0 ? 'ticket-' . $number : 'ticket'; // No "#" in a file name.
		$res->set_headers(
			array(
				'Content-Type'                 => $type,
				'Content-Length'               => (string) filesize( $path ),
				'Content-Disposition'          => $rec ? 'attachment; filename="' . $code . '-recording.json.gz"' : 'inline; filename="' . $code . '.' . Eh_Feedback_Files::types()[ $type ] . '"',
				'X-Content-Type-Options'       => 'nosniff',
				'Cache-Control'                => 'private, no-store, max-age=0',
				'Content-Security-Policy'      => "default-src 'none'; sandbox",
				'Cross-Origin-Resource-Policy' => 'same-origin',
			)
		);
		return $res;
	}

	/**
	 * GET /player (W4b): the recording player page for the ticket's frame. Contains no data. Its
	 * security policy sandboxes it even when opened on its own (Eh_Feedback_Recordings::player_csp()).
	 *
	 * @return Eh_Feedback_File_Response
	 */
	public static function player() {
		$res       = new Eh_Feedback_File_Response( null, 200 );
		$res->body = Eh_Feedback_Recordings::player_html();
		$res->set_headers(
			array(
				'Content-Type'                 => 'text/html; charset=utf-8',
				'Content-Security-Policy'      => Eh_Feedback_Recordings::player_csp(),
				'X-Content-Type-Options'       => 'nosniff',
				'Cache-Control'                => 'private, no-store, max-age=0',
				'Referrer-Policy'              => 'no-referrer',
				'Cross-Origin-Resource-Policy' => 'same-origin',
			)
		);
		return $res;
	}

	/**
	 * Sends a file answer's bytes instead of JSON (WordPress has already sent the status and our
	 * headers by now). Other answers are left alone.
	 *
	 * @param bool  $served Whether the answer was already sent.
	 * @param mixed $result The answer.
	 * @return bool
	 */
	public static function serve_file( $served, $result ) {
		if ( $served || ! $result instanceof Eh_Feedback_File_Response ) {
			return $served;
		}
		if ( null !== $result->body ) {
			echo $result->body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The player page, built from escaped parts in Eh_Feedback_Recordings::player_html().
			return true;
		}
		if ( '' === $result->file || ! is_readable( $result->file ) ) {
			return $served;
		}
		readfile( $result->file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a checked private file.
		return true;
	}
}
