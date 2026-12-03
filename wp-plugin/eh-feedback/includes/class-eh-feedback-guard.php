<?php
/**
 * Spam protection without any outside service (no Turnstile: PLAN.md section W, "zero outside
 * connections"). For guests (logged-out visitors) when the owner switched them on:
 *
 * - a hidden trap field: people never see it, bots that fill in every field give themselves away;
 * - "too fast to be human": the widget gets a signed "form opened at" token when the button is
 *   pressed; a ticket sent less than MIN_AGE seconds later, or with a token older than MAX_AGE, or
 *   with a forged token, is refused;
 * - rate limits per visitor (network address) and per email, plus a per-person limit for
 *   logged-in users. (No shared cap for all guests together: a few attackers could use it up and
 *   block every real guest; see DECISIONS.md W2 review fixes.) Counted in our own small table with an atomic upsert.
 *
 * Everything fails closed: if a check can't run (database error), the ticket is refused.
 * Network addresses and emails are never stored as such: buckets are keyed by a salted hash.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Spam checks and rate limits.
 */
class Eh_Feedback_Guard {

	/** A guest needs at least this many seconds between pressing the button and sending. */
	const MIN_AGE = 3;

	/** A form token is good for this long (a form left open longer gets a new one). */
	const MAX_AGE = 7200;

	/** Shape of a form token: issued-at . random . signature. */
	const TOKEN_PATTERN = '/^([0-9]{9,11})\.([A-Za-z0-9]{16})\.([0-9a-f]{64})$/';

	/**
	 * The limits: kind => array( max hits, window seconds ). Changeable with the filter
	 * `eh_feedback_rate_limits` (tests use it; a busy site may want more).
	 *
	 * @return array<string,array{0:int,1:int}>
	 */
	public static function limits() {
		$defaults = array(
			'guest_ip_10m'          => array( 5, 600 ),
			'guest_ip_day'          => array( 30, 86400 ),
			'guest_email_hour'      => array( 5, 3600 ),
			'guest_email_day'       => array( 20, 86400 ),
			'user_10m'              => array( 30, 600 ),
			'session_ip_10m'        => array( 120, 600 ),
			'upload_ip_10m'         => array( 80, 600 ),
			// Changes made in the dashboard (moves, comments, edits), per person (W3).
			'board_write_10m'       => array( 300, 600 ),
			// Attachments uploaded from the dashboard (0.13.0), per person.
			'attachment_10m'        => array( 40, 600 ),
			// Guest accounts and login emails (W2b, Eh_Feedback_Accounts).
			'signup_ip_day'         => array( 10, 86400 ),
			'new_link_ip_hour'      => array( 10, 3600 ),
			'login_mail_email_hour' => array( 3, 3600 ),
			'login_mail_email_day'  => array( 6, 86400 ),
			'login_mail_ip_hour'    => array( 10, 3600 ),
			'login_click_ip_10m'    => array( 20, 600 ),
		);
		/**
		 * Rate limits: kind => array( max, window seconds ).
		 *
		 * @param array<string,array{0:int,1:int}> $defaults Limits.
		 */
		$limits = apply_filters( 'eh_feedback_rate_limits', $defaults );
		return is_array( $limits ) ? $limits : $defaults;
	}

	/**
	 * Secret for signing and hashing. WordPress' own salts (wp-config.php), never sent anywhere.
	 *
	 * @return string
	 */
	private static function secret() {
		return wp_salt( 'nonce' ) . '|eh-feedback';
	}

	/**
	 * Signature of a value for one purpose (form token, upload link). A signature for one purpose
	 * is never valid for another.
	 *
	 * @param string $purpose Purpose, for example 'form' or 'upload'.
	 * @param string $data    Signed text.
	 * @return string 64 hex characters.
	 */
	public static function sign( $purpose, $data ) {
		return hash_hmac( 'sha256', $purpose . '|' . $data, self::secret() );
	}

	/**
	 * A new form token, "opened now".
	 *
	 * @param int|null $now Unix time (tests pass an older time).
	 * @return string
	 */
	public static function issue_form_token( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$payload = $now . '.' . wp_generate_password( 16, false, false );
		return $payload . '.' . self::sign( 'form', $payload );
	}

	/**
	 * Checks a guest's form token. '' when fine, else an error code: spam_suspected (missing or
	 * forged), too_fast, form_expired.
	 *
	 * @param mixed    $token Token from the request.
	 * @param int|null $now   Unix time.
	 * @return string
	 */
	public static function check_form_token( $token, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( ! is_string( $token ) || ! preg_match( self::TOKEN_PATTERN, $token, $m ) ) {
			return 'spam_suspected';
		}
		$expected = self::sign( 'form', $m[1] . '.' . $m[2] );
		if ( ! hash_equals( $expected, $m[3] ) ) {
			return 'spam_suspected';
		}
		$age = $now - (int) $m[1];
		if ( $age < -60 ) {
			return 'spam_suspected'; // From the future: not one of ours.
		}
		if ( $age < self::MIN_AGE ) {
			return 'too_fast';
		}
		if ( $age > self::MAX_AGE ) {
			return 'form_expired';
		}
		return '';
	}

	/**
	 * The trap field must be missing or empty.
	 *
	 * @param mixed $value Trap field value.
	 * @return bool True if a bot filled it in.
	 */
	public static function trapped( $value ) {
		return null !== $value && '' !== $value;
	}

	/**
	 * The visitor's network address as used for limits. REMOTE_ADDR only (forwarded headers are
	 * easy to fake); sites behind a proxy can correct it with the filter `eh_feedback_client_ip`.
	 * IPv6 addresses count per /64 block (one home or phone line usually has a whole block).
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * The visitor's address for rate limits (for example from a trusted proxy header).
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'eh_feedback_client_ip', $ip );
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$bin = inet_pton( $ip );
			return false === $bin ? 'unknown' : bin2hex( substr( $bin, 0, 8 ) ) . '::/64';
		}
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
	}

	/**
	 * Counts one hit and says whether it is still within the limit.
	 *
	 * @param string $kind A key of limits().
	 * @param string $who  Who is counted (address, email, user ID; hashed before storing).
	 * @return bool True = allowed. Unknown kinds and database errors = refused (fail closed).
	 */
	public static function hit( $kind, $who ) {
		global $wpdb;
		$limits = self::limits();
		if ( ! isset( $limits[ $kind ] ) || ! is_array( $limits[ $kind ] ) || count( $limits[ $kind ] ) < 2 ) {
			return false;
		}
		$max    = (int) $limits[ $kind ][0];
		$window = max( 1, (int) $limits[ $kind ][1] );
		$slot   = intdiv( time(), $window );
		$bucket = hash_hmac( 'sha256', $kind . '|' . $window . '|' . $slot . '|' . strtolower( (string) $who ), self::secret() );
		$table  = Eh_Feedback_Schema::table( 'rate_limits' );
		$now    = Eh_Feedback_Store::now();

		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (id, bucket, hits, expires_at, created_at, updated_at) VALUES (%s, %s, 1, %d, %s, %s) ON DUPLICATE KEY UPDATE hits = hits + 1, updated_at = %s',
				$table,
				wp_generate_uuid4(),
				$bucket,
				( $slot + 1 ) * $window,
				$now,
				$now,
				$now
			)
		);
		$hits     = false === $ok ? null : $wpdb->get_var( $wpdb->prepare( 'SELECT hits FROM %i WHERE bucket = %s', $table, $bucket ) );
		$wpdb->suppress_errors( $suppress );

		if ( wp_rand( 1, 50 ) === 1 ) {
			self::cleanup();
		}
		return null !== $hits && (int) $hits <= $max;
	}

	/**
	 * Removes counters whose window has ended.
	 */
	public static function cleanup() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %d LIMIT 1000', Eh_Feedback_Schema::table( 'rate_limits' ), time() ) );
	}
}
