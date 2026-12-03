<?php
/**
 * Guest → Subscriber (W2b): after a guest's ticket is saved, the guest is emailed a one-time
 * link. Pressing the button behind that link creates their WordPress account, logs them in and
 * opens their ticket, without picking a password.
 *
 * Safety rules (security-critical; humans review this file):
 * - **No WordPress account exists before the link is used.** Until then the sign-up lives only
 *   in our own table (`{prefix}eh_signups`): email, ticket IDs, a keyed hash of the token (never
 *   the token), expiry. So other plugins (newsletters, CRMs, shops) never see an address nobody
 *   has confirmed, and the real owner never meets "email already registered". Unused sign-ups are
 *   deleted after KEEP_SECONDS.
 * - An email that already belongs to an account is NEVER logged in, changed or linked by the
 *   guest flow (anyone could type an admin's email). That person gets a "log in to follow your
 *   feedback" email whose signed claim link only works after their own normal login. On multisite
 *   a network user who is not on this site yet is added to it with the safe guest role only then
 *   (their own login proves the email).
 * - The new account gets the role from Eh_Feedback_Roles::safe_guest_role() (Client, read-only);
 *   if no role is safe, or another plugin changes the account while it is made, nothing is kept
 *   (fail closed).
 * - Login links: 64 random hex characters, only a keyed hash stored, 15 minutes, single use (an
 *   atomic DELETE decides). A new ticket never cancels a link that still works (up to
 *   MAX_LIVE_LINKS at a time), so nobody can keep killing someone else's link. Opening the link
 *   shows a button; only a POST that the browser marks as coming from this site logs in (no login
 *   forgery; email scanners that open links can't use them up).
 * - The widget gets the same answer whether the email is new, known, or rate-limited; "send me a
 *   new link" answers the same whether or not the email is known. Nothing here fails the ticket.
 * - Emails go through the site's own wp_mail(); no outside service. They contain no text typed by
 *   the guest (no name, no title).
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Guest sign-ups and one-time login links.
 */
class Eh_Feedback_Accounts {

	/** Query parameter of the login link. */
	const LOGIN_PARAM = 'eh-login';

	/** Query parameter of the "log in to follow your ticket" link for existing accounts. */
	const CLAIM_PARAM = 'eh-claim';

	/** Query parameter of the "send me a new link" page. */
	const NEW_LINK_PARAM = 'eh-new-link';

	/** A login link works this long (seconds). */
	const LOGIN_SECONDS = 900;

	/** An unused sign-up is kept this long (seconds): 7 days, for "send me a new link". */
	const KEEP_SECONDS = 604800;

	/** A claim link works this long (seconds): 14 days, as the person must log in normally. */
	const CLAIM_SECONDS = 1209600;

	/** At most this many working links per email at once; more tickets just join the sign-up. */
	const MAX_LIVE_LINKS = 3;

	/** At most this many tickets wait in one sign-up. */
	const MAX_TICKETS = 20;

	/** Login token in a link: 64 hex. */
	const LOGIN_PATTERN = '/^[0-9a-f]{64}$/';

	/** Claim token: hex JSON claims . signature. */
	const CLAIM_PATTERN = '/^([0-9a-f]{20,600})\.([0-9a-f]{64})$/';

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_request' ), 0 );
	}

	/**
	 * Whether guests get sign-ups right now: guests on, accounts on, and a safe role exists.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) Eh_Feedback_Settings::get( 'guests_enabled' )
			&& (bool) Eh_Feedback_Settings::get( 'guest_accounts' )
			&& '' !== Eh_Feedback_Roles::safe_guest_role();
	}

	// ---------------------------------------------------------------- sign-up rows

	/**
	 * Our table.
	 *
	 * @return string
	 */
	private static function table() {
		return Eh_Feedback_Schema::table( 'signups' );
	}

	/**
	 * Keyed hash of an email (lookup key).
	 *
	 * @param string $email Email.
	 * @return string
	 */
	private static function email_hash( $email ) {
		return Eh_Feedback_Guard::sign( 'signup-email', strtolower( trim( (string) $email ) ) );
	}

	/**
	 * Keyed hash of a login token (what is stored; never the token itself).
	 *
	 * @param string $token Token.
	 * @return string
	 */
	private static function token_hash( $token ) {
		return Eh_Feedback_Guard::sign( 'signup', (string) $token );
	}

	/**
	 * Sign-up rows of an email that are still kept, newest first.
	 *
	 * @param string $email Email.
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows( $email ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE email_hash = %s AND keep_until >= %d ORDER BY created_at DESC, expires_at DESC', self::table(), self::email_hash( $email ), time() ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Ticket IDs of a row.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return string[]
	 */
	private static function tickets_of( $row ) {
		$ids = json_decode( (string) $row['ticket_ids'], true );
		return is_array( $ids ) ? array_values( array_filter( $ids, array( 'Eh_Feedback_Store', 'is_uuid' ) ) ) : array();
	}

	/**
	 * How many links of this email still work.
	 *
	 * @param string $email Email.
	 * @return int
	 */
	public static function live_links( $email ) {
		$now  = time();
		$live = 0;
		foreach ( self::rows( $email ) as $row ) {
			if ( (int) $row['expires_at'] >= $now ) {
				++$live;
			}
		}
		return $live;
	}

	/**
	 * Remembers a ticket for the email's sign-up (newest row, or a new row without a usable link).
	 *
	 * @param string $email     Email.
	 * @param string $ticket_id Ticket UUID.
	 */
	private static function remember( $email, $ticket_id ) {
		$rows = self::rows( $email );
		if ( array() === $rows ) {
			Eh_Feedback_Store::insert( 'signups', self::new_row( $email, array( $ticket_id ), bin2hex( random_bytes( 32 ) ), 0 ) );
			return;
		}
		$ids = self::tickets_of( $rows[0] );
		if ( ! in_array( $ticket_id, $ids, true ) ) {
			$ids[] = (string) $ticket_id;
		}
		Eh_Feedback_Store::update(
			'signups',
			$rows[0]['id'],
			array(
				'ticket_ids' => (string) wp_json_encode( array_slice( $ids, -self::MAX_TICKETS ) ),
				'keep_until' => time() + self::KEEP_SECONDS,
			)
		);
	}

	/**
	 * Values of a new row.
	 *
	 * @param string   $email      Email.
	 * @param string[] $ticket_ids Tickets.
	 * @param string   $token      Token (only its hash is stored).
	 * @param int      $expires_at When the link stops working (0 = never usable).
	 * @return array<string,mixed>
	 */
	private static function new_row( $email, array $ticket_ids, $token, $expires_at ) {
		return array(
			'email'      => strtolower( trim( (string) $email ) ),
			'email_hash' => self::email_hash( $email ),
			'token_hash' => self::token_hash( $token ),
			'ticket_ids' => (string) wp_json_encode( array_values( $ticket_ids ) ),
			'expires_at' => (int) $expires_at,
			'keep_until' => time() + self::KEEP_SECONDS,
		);
	}

	/**
	 * A new working link for the email. Earlier links keep working.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function issue_login_link( $email ) {
		$token = bin2hex( random_bytes( 32 ) );
		Eh_Feedback_Store::insert( 'signups', self::new_row( $email, array(), $token, time() + self::LOGIN_SECONDS ) );
		return add_query_arg( self::LOGIN_PARAM, $token, home_url( '/' ) );
	}

	/**
	 * Deletes sign-ups past keep_until (called now and then, like the rate-limit clean-up).
	 */
	public static function cleanup() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE keep_until < %d LIMIT 1000', self::table(), time() ) );
	}

	// ---------------------------------------------------------------- after a guest ticket

	/**
	 * Called after a guest ticket is saved. Never throws, never fails the ticket.
	 *
	 * @param array<string,mixed>             $ticket Ticket row.
	 * @param array{name:string,email:string} $guest  Checked guest details.
	 * @return string|null 'email' when the widget should say "check your email" (the same for
	 *                     new, existing and rate-limited emails), null when accounts are off.
	 */
	public static function after_guest_ticket( $ticket, $guest ) {
		if ( ! self::enabled() ) {
			return null;
		}
		try {
			self::handle_guest( $ticket, (string) $guest['email'] );
			if ( wp_rand( 1, 20 ) === 1 ) {
				self::cleanup();
			}
		} catch ( Throwable $e ) {
			unset( $e ); // The ticket is saved; the visitor can still ask for a link later.
		}
		return 'email';
	}

	/**
	 * Existing account: a "log in to follow" email, nothing else. New email: the ticket joins
	 * the sign-up, and a new link is sent unless enough working links are already out.
	 *
	 * @param array<string,mixed> $ticket Ticket row.
	 * @param string              $email  Guest email (already checked and lower-cased).
	 */
	private static function handle_guest( $ticket, $email ) {
		$email = strtolower( trim( $email ) );
		if ( ! is_array( $ticket ) || ! is_email( $email ) ) {
			return;
		}
		$ip   = Eh_Feedback_Guard::client_ip();
		$user = get_user_by( 'email', $email ); // Network-wide on multisite.
		if ( $user instanceof WP_User ) {
			if ( self::mail_allowed( $email, $ip ) ) {
				self::send_existing_mail( $user, $ticket );
			}
			return;
		}
		if ( ! Eh_Feedback_Guard::hit( 'signup_ip_day', $ip ) ) {
			return;
		}
		self::remember( $email, $ticket['id'] );
		if ( self::live_links( $email ) >= self::MAX_LIVE_LINKS || ! self::mail_allowed( $email, $ip ) ) {
			return; // Their earlier links still work.
		}
		self::send_login_mail( $email, Eh_Feedback_Links::ticket_code( $ticket ) );
	}

	/**
	 * Rate limits for sending any of our emails (per email and per visitor).
	 *
	 * @param string $email Email.
	 * @param string $ip    Visitor.
	 * @return bool
	 */
	private static function mail_allowed( $email, $ip ) {
		return Eh_Feedback_Guard::hit( 'login_mail_email_hour', $email )
			&& Eh_Feedback_Guard::hit( 'login_mail_email_day', $email )
			&& Eh_Feedback_Guard::hit( 'login_mail_ip_hour', $ip );
	}

	// ---------------------------------------------------------------- using a link

	/**
	 * The sign-up row a login token belongs to, if it works right now (does not use it up).
	 *
	 * @param mixed $raw Token as received.
	 * @return array<string,mixed>|null
	 */
	public static function peek( $raw ) {
		global $wpdb;
		if ( ! is_string( $raw ) || ! preg_match( self::LOGIN_PATTERN, $raw ) ) {
			return null;
		}
		$hash = self::token_hash( $raw );
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s', self::table(), $hash ), ARRAY_A );
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['token_hash'], $hash ) || (int) $row['expires_at'] < time() || (int) $row['keep_until'] < time() ) {
			return null;
		}
		return $row;
	}

	/**
	 * Uses a login token. Pure decision + data change, no cookies or output (tested directly).
	 *
	 * @param mixed $raw         Token as received.
	 * @param int   $current_uid Who is logged in now (0 = nobody).
	 * @return array{action:string,user:int,url:string} action:
	 *         'login'      account made; log in `user`, then go to `url`;
	 *         'existing'   the email got an account meanwhile: never logged in by this; `url` is
	 *                      the login page, then the claim link;
	 *         'other_user' someone is logged in in this browser; nothing used up;
	 *         'failed'     no safe account could be made;
	 *         'expired'    expired, used, forged or malformed.
	 */
	public static function redeem( $raw, $current_uid ) {
		global $wpdb;
		$out = array(
			'action' => 'expired',
			'user'   => 0,
			'url'    => '',
		);

		$row = self::peek( $raw );
		if ( null === $row ) {
			return $out;
		}
		if ( (int) $current_uid > 0 ) {
			$out['action'] = 'other_user';
			return $out;
		}
		// Single use: of two presses at the same moment, only one deletes the row.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %s AND token_hash = %s', self::table(), $row['id'], $row['token_hash'] ) );
		if ( 1 !== $deleted ) {
			return $out;
		}
		$email   = (string) $row['email'];
		$tickets = self::tickets_of( $row );
		foreach ( self::rows( $email ) as $other ) {
			$tickets = array_merge( $tickets, self::tickets_of( $other ) );
		}
		$tickets = array_slice( array_values( array_unique( $tickets ) ), -self::MAX_TICKETS );
		$last    = array() !== $tickets ? (string) end( $tickets ) : '';

		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof WP_User ) {
			$uid = self::create_account( $email, $last );
			if ( $uid > 0 ) {
				$user = get_userdata( $uid );
				self::forget( $email );
				$linked = array();
				foreach ( $tickets as $ticket_id ) {
					if ( self::link_ticket( $user, $ticket_id ) ) {
						$linked[] = $ticket_id;
					}
				}
				$url = array() !== $linked ? Eh_Feedback_Links::ticket_link( Eh_Feedback_Store::get( 'tickets', end( $linked ) ) ) : '';
				return array(
					'action' => 'login',
					'user'   => $uid,
					'url'    => '' !== $url ? $url : home_url( '/' ),
				);
			}
			$user = get_user_by( 'email', $email ); // Lost a race: someone made it meanwhile?
			if ( ! $user instanceof WP_User ) {
				$out['action'] = 'failed';
				return $out;
			}
		}
		// The email has an account now (made meanwhile): never logged in by this link.
		self::forget( $email );
		$back = '' !== $last ? self::claim_link( $user->ID, $last ) : home_url( '/' );
		return array(
			'action' => 'existing',
			'user'   => 0,
			'url'    => wp_login_url( $back ),
		);
	}

	/**
	 * Removes every sign-up row of an email.
	 *
	 * @param string $email Email.
	 */
	private static function forget( $email ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email_hash = %s', self::table(), self::email_hash( $email ) ) );
	}

	/**
	 * Creates the account with the safe guest role. 0 if anything is off (fail closed).
	 *
	 * @param string $email     Confirmed email.
	 * @param string $ticket_id A ticket of theirs (for the display name), or ''.
	 * @return int User ID or 0.
	 */
	private static function create_account( $email, $ticket_id ) {
		$role  = Eh_Feedback_Roles::safe_guest_role();
		$login = self::new_login();
		if ( '' === $role || '' === $login ) {
			return 0;
		}
		$data = array(
			'user_login' => $login,
			'user_email' => $email,
			'user_pass'  => wp_generate_password( 32, true, true ), // Nobody knows it; "Lost your password?" sets one.
			'role'       => $role,
		);
		$name = self::contact_name( $ticket_id, $email );
		if ( '' !== $name ) {
			$data['display_name'] = $name;
			$data['nickname']     = $name;
		}
		// wp_insert_user() works whatever "Anyone can register" says, sends no email itself, and on
		// multisite adds the user to the current site only.
		$uid = wp_insert_user( $data );
		if ( is_wp_error( $uid ) || (int) $uid <= 0 ) {
			return 0;
		}
		$uid = (int) $uid;
		// Fail closed: another plugin may have changed the new account (user_register hooks).
		if ( ! self::role_ok( $uid ) ) {
			self::remove_user( $uid );
			return 0;
		}
		return $uid;
	}

	/**
	 * Name the guest gave on a ticket with this email ('' if none).
	 *
	 * @param string $ticket_id Ticket UUID.
	 * @param string $email     Email.
	 * @return string
	 */
	private static function contact_name( $ticket_id, $email ) {
		global $wpdb;
		if ( ! Eh_Feedback_Store::is_uuid( $ticket_id ) ) {
			return '';
		}
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE ticket_id = %s AND email = %s LIMIT 1', Eh_Feedback_Schema::table( 'ticket_contacts' ), $ticket_id, $email ) );
		return is_string( $name ) ? sanitize_text_field( $name ) : '';
	}

	/**
	 * A random user name that reveals nothing about the email ('' if none found).
	 *
	 * @return string
	 */
	private static function new_login() {
		for ( $i = 0; $i < 5; $i++ ) {
			$login = 'guest-' . strtolower( wp_generate_password( 10, false, false ) );
			if ( ! username_exists( $login ) ) {
				return $login;
			}
		}
		return '';
	}

	/**
	 * Deletes an account this flow just made (and only such).
	 *
	 * @param int $uid User ID.
	 */
	private static function remove_user( $uid ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			wpmu_delete_user( $uid );
		} else {
			wp_delete_user( $uid );
		}
	}

	/**
	 * Whether an account is exactly a safe guest Client here: not a super admin, every role one
	 * that safe_guest_role() accepts.
	 *
	 * @param int $uid User ID.
	 * @return bool
	 */
	public static function role_ok( $uid ) {
		$user = get_userdata( (int) $uid );
		if ( ! $user instanceof WP_User || ! $user->exists() || is_super_admin( $user->ID ) ) {
			return false;
		}
		if ( Eh_Feedback_Roles::CLIENT !== Eh_Feedback_Roles::for_user( $user ) ) {
			return false;
		}
		foreach ( (array) $user->roles as $slug ) {
			if ( Eh_Feedback_Roles::safe_guest_role( $slug ) !== $slug ) {
				return false;
			}
		}
		return array() !== (array) $user->roles;
	}

	/**
	 * Whether a ticket's guest email is this user's email.
	 *
	 * @param WP_User $user      User.
	 * @param string  $ticket_id Ticket UUID.
	 * @return bool
	 */
	private static function contact_matches( $user, $ticket_id ) {
		global $wpdb;
		$found = $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ticket_id = %s AND email = %s', Eh_Feedback_Schema::table( 'ticket_contacts' ), $ticket_id, strtolower( $user->user_email ) )
		);
		return (int) $found > 0;
	}

	/**
	 * Makes a guest ticket the user's own, only if it has no reporter yet and its guest email is
	 * the user's email.
	 *
	 * @param WP_User $user      User.
	 * @param string  $ticket_id Ticket UUID.
	 * @return bool Whether the ticket is now theirs.
	 */
	private static function link_ticket( $user, $ticket_id ) {
		global $wpdb;
		if ( ! $user instanceof WP_User || ! Eh_Feedback_Store::is_uuid( $ticket_id ) ) {
			return false;
		}
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET reporter_id = %d, updated_at = %s WHERE id = %s AND reporter_id IS NULL AND id IN (SELECT c.ticket_id FROM %i c WHERE c.email = %s)',
				Eh_Feedback_Schema::table( 'tickets' ),
				$user->ID,
				Eh_Feedback_Store::now(),
				$ticket_id,
				Eh_Feedback_Schema::table( 'ticket_contacts' ),
				strtolower( $user->user_email )
			)
		);
		$ticket = Eh_Feedback_Store::get( 'tickets', $ticket_id );
		return is_array( $ticket ) && (int) $ticket['reporter_id'] === (int) $user->ID;
	}

	// ---------------------------------------------------------------- claim links (existing accounts)

	/**
	 * A signed claim link: works only for this user, after their own login, for this ticket.
	 *
	 * @param int    $uid       User ID.
	 * @param string $ticket_id Ticket UUID.
	 * @param int    $exp       Expiry (Unix time; 0 = the default 14 days).
	 * @return string
	 */
	public static function claim_link( $uid, $ticket_id, $exp = 0 ) {
		$claims = bin2hex(
			(string) wp_json_encode(
				array(
					'u' => (int) $uid,
					't' => (string) $ticket_id,
					'e' => $exp > 0 ? (int) $exp : time() + self::CLAIM_SECONDS,
				)
			)
		);
		return add_query_arg( self::CLAIM_PARAM, $claims . '.' . Eh_Feedback_Guard::sign( 'claim', $claims ), home_url( '/' ) );
	}

	/**
	 * Uses a claim link. Pure decision + data change (tested directly).
	 *
	 * @param mixed $raw         Token as received.
	 * @param int   $current_uid Who is logged in now.
	 * @return array{action:string,url:string} 'login' (log in first, then back to `url`),
	 *         'redirect' (to the ticket), 'not_found' or 'expired'.
	 */
	public static function claim( $raw, $current_uid ) {
		$current_uid = (int) $current_uid;
		$claims      = null;
		if ( is_string( $raw ) && preg_match( self::CLAIM_PATTERN, $raw, $m ) && 0 === strlen( $m[1] ) % 2
			&& hash_equals( Eh_Feedback_Guard::sign( 'claim', $m[1] ), $m[2] ) ) {
			$claims = json_decode( (string) hex2bin( $m[1] ), true );
		}
		$not_found = array(
			'action' => 'not_found',
			'url'    => '',
		);
		if ( ! is_array( $claims ) || ! isset( $claims['u'], $claims['t'], $claims['e'] ) || (int) $claims['e'] < time() || ! Eh_Feedback_Store::is_uuid( $claims['t'] ) ) {
			return array(
				'action' => 'expired',
				'url'    => '',
			);
		}
		if ( $current_uid <= 0 ) {
			return array(
				'action' => 'login',
				'url'    => wp_login_url( add_query_arg( self::CLAIM_PARAM, $raw, home_url( '/' ) ) ),
			);
		}
		$user = get_userdata( $current_uid );
		if ( (int) $claims['u'] !== $current_uid || ! $user instanceof WP_User || ! self::contact_matches( $user, $claims['t'] ) ) {
			return $not_found;
		}
		// Multisite: a network user who is not on this site yet. Their own login just proved the
		// email, so they join this site with the safe guest role (and nothing more).
		if ( is_multisite() && ! is_user_member_of_blog( $current_uid, get_current_blog_id() ) ) {
			$role = Eh_Feedback_Roles::safe_guest_role();
			if ( '' === $role || true !== add_user_to_blog( get_current_blog_id(), $current_uid, $role ) ) {
				return $not_found;
			}
			clean_user_cache( $current_uid );
			$user = get_userdata( $current_uid );
		}
		if ( ! $user instanceof WP_User || Eh_Feedback_Roles::rank( Eh_Feedback_Roles::for_user( $user ) ) < 1 ) {
			return $not_found;
		}
		self::link_ticket( $user, $claims['t'] );
		$url = Eh_Feedback_Links::ticket_link( Eh_Feedback_Store::get( 'tickets', $claims['t'] ) );
		if ( '' === $url ) {
			return $not_found;
		}
		return array(
			'action' => 'redirect',
			'url'    => $url,
		);
	}

	// ---------------------------------------------------------------- "send me a new link"

	/**
	 * Sends a new link if the email has a kept sign-up and no account. The caller shows the same
	 * page whatever happens (no hint whether the email is known).
	 *
	 * @param mixed $email Email as typed.
	 * @return bool Whether a link was sent (for tests only; never shown).
	 */
	public static function request_new_link( $email ) {
		$email = strtolower( trim( is_string( $email ) ? $email : '' ) );
		$ip    = Eh_Feedback_Guard::client_ip();
		if ( ! Eh_Feedback_Guard::hit( 'new_link_ip_hour', $ip ) || ! self::enabled() || ! is_email( $email ) ) {
			return false;
		}
		if ( get_user_by( 'email', $email ) instanceof WP_User || array() === self::rows( $email ) ) {
			return false;
		}
		if ( self::live_links( $email ) >= self::MAX_LIVE_LINKS || ! self::mail_allowed( $email, $ip ) ) {
			return false;
		}
		self::send_login_mail( $email, '' );
		return true;
	}

	// ---------------------------------------------------------------- emails

	/**
	 * Site name for emails (plain text).
	 *
	 * @return string
	 */
	private static function site_name() {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Subject of the "follow your feedback" emails: the ticket code is in it when there is one, so
	 * a person with several tickets can tell the emails apart.
	 *
	 * @param string $site Site name.
	 * @param string $code Ticket code like EH-12, or ''.
	 * @return string
	 */
	private static function login_subject( $site, $code ) {
		if ( '' === $code ) {
			/* translators: %s: site name */
			return sprintf( __( '[%s] Follow your feedback', 'eh-feedback' ), $site );
		}
		/* translators: 1: site name, 2: ticket code like #12 */
		return sprintf( __( '[%1$s] Follow your feedback %2$s', 'eh-feedback' ), $site, $code );
	}

	/**
	 * Sends a new login link.
	 *
	 * @param string $email Email.
	 * @param string $code  Ticket code like EH-12, or '' (new link asked for by the visitor).
	 */
	private static function send_login_mail( $email, $code ) {
		$link = self::issue_login_link( $email );
		$site = self::site_name();
		if ( '' !== $code ) {
			/* translators: 1: site name, 2: ticket code like #12 */
			$thanks = sprintf( __( 'Thank you for your feedback on %1$s (%2$s).', 'eh-feedback' ), $site, $code );
		} else {
			/* translators: %s: site name */
			$thanks = sprintf( __( 'Here is a new link to follow your feedback on %s.', 'eh-feedback' ), $site );
		}
		$subject = self::login_subject( $site, $code );
		$body    = implode(
			"\n\n",
			array(
				__( 'Hello,', 'eh-feedback' ),
				$thanks,
				__( 'To follow it, open this link and press the button. It creates your account, logs you in, works once and expires in 15 minutes:', 'eh-feedback' ) . "\n" . $link,
				__( 'If it has expired, open it anyway: the page lets you ask for a new one.', 'eh-feedback' ),
				__( 'If you did not send feedback, ignore this email: no account is made unless the link is used.', 'eh-feedback' ),
			)
		);
		wp_mail( $email, $subject, $body );
	}

	/**
	 * Tells an existing account how to follow the ticket (log in first). Nothing else changes.
	 *
	 * @param WP_User             $user   User.
	 * @param array<string,mixed> $ticket Ticket row.
	 */
	private static function send_existing_mail( $user, $ticket ) {
		$code = Eh_Feedback_Links::ticket_code( $ticket );
		$site = self::site_name();
		$subject = self::login_subject( $site, $code );
		$body    = implode(
			"\n\n",
			array(
				__( 'Hello,', 'eh-feedback' ),
				/* translators: 1: site name, 2: ticket code like #12 */
				sprintf( __( 'Thank you for your feedback on %1$s (%2$s).', 'eh-feedback' ), $site, $code ),
				__( 'This email address already has an account. Log in with it, then this link shows your feedback:', 'eh-feedback' ) . "\n" . self::claim_link( $user->ID, $ticket['id'] ),
				__( 'If you did not send feedback, ignore this email: nothing happens unless you log in and open the link.', 'eh-feedback' ),
			)
		);
		wp_mail( $user->user_email, $subject, $body );
	}

	// ---------------------------------------------------------------- pages

	/**
	 * `template_redirect`: the login link (?eh-login=), the claim link (?eh-claim=) and the
	 * "send me a new link" page (?eh-new-link).
	 */
	public static function handle_request() {
		// phpcs:disable WordPress.Security.NonceVerification -- Links from an email: the signed token is the check, and every POST must come from this site (same_site_post).
		if ( isset( $_GET[ self::LOGIN_PARAM ] ) ) {
			$raw = is_string( $_GET[ self::LOGIN_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::LOGIN_PARAM ] ) ) : '';
			$tok = isset( $_POST['eh_login'] ) && is_string( $_POST['eh_login'] ) ? sanitize_text_field( wp_unslash( $_POST['eh_login'] ) ) : '';
			self::headers();
			self::login_page( $raw, $tok );
			return;
		}
		if ( isset( $_GET[ self::NEW_LINK_PARAM ] ) ) {
			$email = isset( $_POST['eh_email'] ) && is_string( $_POST['eh_email'] ) ? sanitize_email( wp_unslash( $_POST['eh_email'] ) ) : '';
			self::headers();
			self::new_link_page( $email );
			return;
		}
		if ( isset( $_GET[ self::CLAIM_PARAM ] ) ) {
			$raw = is_string( $_GET[ self::CLAIM_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::CLAIM_PARAM ] ) ) : '';
			self::headers();
			$res = self::claim( $raw, get_current_user_id() );
			if ( 'login' === $res['action'] || 'redirect' === $res['action'] ) {
				wp_safe_redirect( $res['url'] );
				exit;
			}
			if ( 'not_found' === $res['action'] ) {
				wp_die( esc_html__( 'This feedback link was not found, or you do not have access to it.', 'eh-feedback' ), esc_html__( 'Not found', 'eh-feedback' ), array( 'response' => 404 ) );
			}
			self::expired_page();
		}
		// phpcs:enable
	}

	/**
	 * No caching, no address leaking to other sites.
	 */
	private static function headers() {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Referrer-Policy: same-origin' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
	}

	/**
	 * The request method.
	 *
	 * @return string
	 */
	private static function method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/**
	 * Opening the link shows a button; pressing it (POST) creates the account and logs in.
	 *
	 * @param string $raw Token from the address.
	 * @param string $tok Token from the form ('' when just opened).
	 */
	private static function login_page( $raw, $tok ) {
		if ( 'POST' === self::method() ) {
			if ( ! self::same_site_post() || ! Eh_Feedback_Guard::hit( 'login_click_ip_10m', Eh_Feedback_Guard::client_ip() ) ) {
				self::expired_page();
				return;
			}
			$res = self::redeem( $tok, get_current_user_id() );
			if ( 'login' === $res['action'] ) {
				$user = get_userdata( $res['user'] );
				wp_set_current_user( $res['user'] );
				wp_set_auth_cookie( $res['user'], false, is_ssl() );
				do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress' own login action, so security and log plugins see this login.
				wp_safe_redirect( $res['url'] );
				exit;
			}
			if ( 'existing' === $res['action'] ) {
				wp_safe_redirect( $res['url'] );
				exit;
			}
			if ( 'other_user' === $res['action'] ) {
				self::other_user_page();
				return;
			}
			if ( 'failed' === $res['action'] ) {
				wp_die( esc_html__( 'Your account could not be made on this website. Please contact the site owner.', 'eh-feedback' ), esc_html__( 'Something went wrong', 'eh-feedback' ), array( 'response' => 500 ) );
			}
			self::expired_page();
			return;
		}
		if ( null === self::peek( $raw ) ) {
			self::expired_page();
			return;
		}
		$action = add_query_arg( self::LOGIN_PARAM, $raw, home_url( '/' ) );
		$html   = '<p>' . esc_html__( 'Press the button to log in and see your feedback.', 'eh-feedback' ) . '</p>'
			. '<form method="post" action="' . esc_url( $action ) . '">'
			. '<input type="hidden" name="eh_login" value="' . esc_attr( $raw ) . '" />'
			. '<p><button type="submit" class="button button-primary">' . esc_html__( 'Log in and open my feedback', 'eh-feedback' ) . '</button></p>'
			. '</form>';
		wp_die( $html, esc_html__( 'Follow your feedback', 'eh-feedback' ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above.
	}

	/**
	 * A POST must say it comes from a page of this site: the browser's Sec-Fetch-Site and/or
	 * Origin must be present, and each one present must point to this site. Old browsers that
	 * send neither are refused (no login forgery from other sites).
	 *
	 * @return bool
	 */
	public static function same_site_post() {
		$fetch  = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		if ( '' === $fetch && '' === $origin ) {
			return false;
		}
		if ( '' !== $fetch && 'same-origin' !== $fetch ) {
			return false;
		}
		return '' === $origin || in_array( Eh_Feedback_Intake::origin_of( $origin ), Eh_Feedback_Rest::site_origins(), true );
	}

	/**
	 * "Send me a new link": a form (GET) and the same answer after sending (POST).
	 *
	 * @param string $email Email from the form.
	 */
	private static function new_link_page( $email ) {
		if ( 'POST' === self::method() ) {
			if ( self::same_site_post() ) {
				self::request_new_link( $email );
			}
			$html = '<p>' . esc_html__( 'If we have feedback from this email address waiting, a new link is on its way. It works once, for 15 minutes.', 'eh-feedback' ) . '</p>';
			wp_die( $html, esc_html__( 'Check your email', 'eh-feedback' ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above.
		}
		wp_die( self::new_link_form(), esc_html__( 'Get a new link', 'eh-feedback' ), array( 'response' => 200 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
	}

	/**
	 * The small "send me a new link" form.
	 *
	 * @return string HTML.
	 */
	private static function new_link_form() {
		return '<form method="post" action="' . esc_url( add_query_arg( self::NEW_LINK_PARAM, '1', home_url( '/' ) ) ) . '">'
			. '<p><label for="eh-email">' . esc_html__( 'Your email address', 'eh-feedback' ) . '</label><br />'
			. '<input type="email" id="eh-email" name="eh_email" required autocomplete="email" /></p>'
			. '<p><button type="submit" class="button">' . esc_html__( 'Send me a new link', 'eh-feedback' ) . '</button></p>'
			. '</form>';
	}

	/**
	 * The one answer for expired, used, forged and malformed links.
	 */
	private static function expired_page() {
		$html = '<p>' . esc_html__( 'This link has expired or was already used.', 'eh-feedback' ) . '</p>'
			. '<p><a href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Log in', 'eh-feedback' ) . '</a> '
			. esc_html__( 'if you already have an account, or ask for a new link:', 'eh-feedback' ) . '</p>'
			. self::new_link_form();
		wp_die( $html, esc_html__( 'Link expired', 'eh-feedback' ), array( 'response' => 410 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above.
	}

	/**
	 * Someone is logged in in this browser.
	 */
	private static function other_user_page() {
		$html = '<p>' . esc_html__( 'You are logged in with an account. Log out, then open the link from your email again.', 'eh-feedback' ) . '</p>'
			. '<p><a href="' . esc_url( wp_logout_url() ) . '">' . esc_html__( 'Log out', 'eh-feedback' ) . '</a></p>';
		wp_die( $html, esc_html__( 'Already logged in', 'eh-feedback' ), array( 'response' => 409 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above.
	}
}
