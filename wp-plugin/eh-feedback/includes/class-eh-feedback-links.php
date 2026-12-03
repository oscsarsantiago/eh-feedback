<?php
/**
 * Ticket codes (#142) and copy-paste links on the site itself (the site address + /?eh=142). Change
 * the number at the end to open another ticket. Older links (?eh=EH-142) still work.
 *
 * Opening a link:
 * - logged out: WordPress login, then back to the same link;
 * - logged in but not allowed, or no such ticket, or a malformed code: the same plain "not found"
 *   (so links can't be used to find out what exists);
 * - allowed: redirect to the ticket view in the dashboard (Eh_Feedback_Dashboard::ticket_url).
 * The check is Eh_Feedback_Permissions, as everywhere. Nothing here talks to other sites.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Ticket codes and links.
 */
class Eh_Feedback_Links {

	/** Query parameter of the short link. */
	const PARAM = 'eh';

	/**
	 * What a link or a person may type: "23", "#23", or the older "EH-23" (any prefix), so links
	 * already sent keep working. A number without a leading 0.
	 */
	const CODE_PATTERN = '/^(?:#|[A-Z][A-Z0-9]{1,7}-)?([1-9][0-9]{0,9})$/';

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_request' ), 1 );
	}

	/**
	 * Code of a ticket as people see it, for example "#142". '' if the ticket has no number.
	 * A site has one board, so the number alone names the ticket (no "EH-" prefix any more).
	 *
	 * @param array<string,mixed>|null $ticket Ticket row.
	 * @return string
	 */
	public static function ticket_code( $ticket ) {
		$number = self::ticket_number( $ticket );
		return $number > 0 ? '#' . $number : '';
	}

	/**
	 * The ticket's number, or 0 if it has none.
	 *
	 * @param array<string,mixed>|null $ticket Ticket row.
	 * @return int
	 */
	public static function ticket_number( $ticket ) {
		if ( ! is_array( $ticket ) || empty( $ticket['number'] ) ) {
			return 0;
		}
		$number = (int) $ticket['number'];
		return $number > 0 && $number < 10000000000 ? $number : 0;
	}

	/**
	 * Cleans a code typed or pasted by a person: trims, upper-cases, then checks the exact shape.
	 *
	 * @param mixed $code Raw value ("23", "#23" or "EH-23").
	 * @return string The ticket number as text ("23"), or '' if it is not a valid code.
	 */
	public static function clean_code( $code ) {
		if ( ! is_string( $code ) ) {
			return '';
		}
		$code = strtoupper( trim( $code ) );
		if ( strlen( $code ) > 20 || 1 !== preg_match( self::CODE_PATTERN, $code, $m ) ) {
			return '';
		}
		return $m[1];
	}

	/**
	 * The ticket with this code, or null. Does NOT check permissions: callers must.
	 *
	 * @param mixed $code Code like "142", "#142" or "EH-142".
	 * @return array<string,mixed>|null
	 */
	public static function find_ticket_by_code( $code ) {
		global $wpdb;
		$number  = self::clean_code( $code );
		$project = '' !== $number ? Eh_Feedback_Store::default_project() : null;
		if ( null === $project ) {
			return null;
		}
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %s AND number = %d LIMIT 1',
				Eh_Feedback_Schema::table( 'tickets' ),
				$project['id'],
				(int) $number
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Short link to a ticket on this site, for example <site>/?eh=142. Safe to share:
	 * opening it still needs a login and permission.
	 *
	 * @param array<string,mixed>|null $ticket Ticket row.
	 * @return string '' if the ticket has no valid code.
	 */
	public static function ticket_link( $ticket ) {
		$number = self::ticket_number( $ticket );
		return $number > 0 ? self::link_for_code( (string) $number ) : '';
	}

	/**
	 * Short link for a code.
	 *
	 * @param string $code Clean code (the number as text).
	 * @return string
	 */
	private static function link_for_code( $code ) {
		return add_query_arg( self::PARAM, rawurlencode( $code ), home_url( '/' ) );
	}

	/**
	 * Where the ticket opens in the dashboard (the shortcode page for clients when there is one,
	 * else the wp-admin page). Changeable with the filter below.
	 *
	 * @param array<string,mixed> $ticket  Ticket row.
	 * @param int                 $user_id Who is asking (0 = the current user).
	 * @return string
	 */
	public static function view_url( $ticket, $user_id = 0 ) {
		$user_id = (int) $user_id > 0 ? (int) $user_id : get_current_user_id();
		$url     = Eh_Feedback_Dashboard::ticket_url( $ticket, $user_id );
		/**
		 * Address a short ticket link sends an allowed person to.
		 *
		 * @param string              $url     Default: the dashboard, with the ticket open.
		 * @param array<string,mixed> $ticket  Ticket row.
		 * @param int                 $user_id The person who opened the link.
		 */
		return (string) apply_filters( 'eh_feedback_ticket_view_url', $url, $ticket, $user_id );
	}

	/**
	 * Decides what opening a short link does. Pure decision, no output (tested directly).
	 *
	 * @param mixed $raw_code Value of ?eh= as received.
	 * @param int   $user_id  Current user (0 = logged out).
	 * @return array{action:string,url:string} action: 'login', 'not_found' or 'redirect'.
	 */
	public static function resolve( $raw_code, $user_id ) {
		$code = self::clean_code( $raw_code );
		if ( (int) $user_id <= 0 ) {
			// Logged out: always the login, whatever the code (no hint whether it exists).
			// Back to the link afterwards; a malformed code just goes back to the home page.
			$back = '' !== $code ? self::link_for_code( $code ) : home_url( '/' );
			return array(
				'action' => 'login',
				'url'    => wp_login_url( $back ),
			);
		}
		$ticket = '' !== $code ? self::find_ticket_by_code( $code ) : null;
		if ( null === $ticket || ! Eh_Feedback_Permissions::can_view_ticket( $user_id, $ticket ) ) {
			return array(
				'action' => 'not_found',
				'url'    => '',
			);
		}
		return array(
			'action' => 'redirect',
			'url'    => self::view_url( $ticket, $user_id ),
		);
	}

	/**
	 * `template_redirect`: handles ?eh= on the public side of the site.
	 */
	public static function handle_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A plain link; it only reads, and access is checked below.
		if ( ! isset( $_GET[ self::PARAM ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same; the value is strictly validated by clean_code().
		$raw = is_string( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) : '';
		$res = self::resolve( $raw, get_current_user_id() );
		if ( ! headers_sent() ) {
			nocache_headers(); // The answer depends on who is asking: never let a page cache keep it.
		}
		if ( 'not_found' === $res['action'] ) {
			self::not_found();
			return;
		}
		wp_safe_redirect( $res['url'] );
		exit;
	}

	/**
	 * The one "not found" answer for missing, forbidden and malformed links.
	 */
	private static function not_found() {
		wp_die(
			esc_html__( 'This feedback link was not found, or you do not have access to it.', 'eh-feedback' ),
			esc_html__( 'Not found', 'eh-feedback' ),
			array( 'response' => 404 )
		);
	}
}
