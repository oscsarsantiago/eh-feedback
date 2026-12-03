<?php
/**
 * W2b: guest sign-ups, one-time login links (account made only when the link is used), and the
 * "existing email" safety rule.
 *
 * @package EhFeedback
 */

/**
 * Guest account tests.
 */
class Test_Accounts extends Eh_Rest_Test_Case {

	/**
	 * Guests on (accounts are on by default), empty mailbox.
	 */
	public function set_up() {
		parent::set_up();
		$this->guests( true );
		reset_phpmailer_instance();
	}

	/**
	 * Forget request globals a page test set.
	 */
	public function tear_down() {
		unset( $_GET[ Eh_Feedback_Accounts::LOGIN_PARAM ], $_GET[ Eh_Feedback_Accounts::CLAIM_PARAM ], $_GET[ Eh_Feedback_Accounts::NEW_LINK_PARAM ], $_POST['eh_login'], $_POST['eh_email'], $_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_ORIGIN'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		reset_phpmailer_instance();
		parent::tear_down();
	}

	// ---------------------------------------------------------------- helpers

	/**
	 * Changes settings.
	 *
	 * @param array<string,mixed> $over Settings.
	 */
	private function settings( array $over ) {
		update_option( Eh_Feedback_Settings::OPTION, array_merge( Eh_Feedback_Settings::all(), $over ) );
	}

	/**
	 * Sends a guest ticket with this email from a fresh visitor address.
	 *
	 * @param string $email Email.
	 * @return WP_REST_Response
	 */
	private function guest_ticket( $email ) {
		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand( 1, 250 );
		return $this->post_ticket(
			$this->guest_body(
				array(
					'guest' => array(
						'name'  => 'Some Visitor',
						'email' => $email,
					),
				)
			)
		);
	}

	/**
	 * Emails sent so far.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function mails() {
		return tests_retrieve_phpmailer_instance()->mock_sent;
	}

	/**
	 * The login token in an email body ('' if none).
	 *
	 * @param string $body Body.
	 * @return string
	 */
	private function login_token( $body ) {
		return preg_match( '/eh-login=([0-9a-f]{64})/', $body, $m ) ? $m[1] : '';
	}

	/**
	 * The claim token in an email body ('' if none).
	 *
	 * @param string $body Body.
	 * @return string
	 */
	private function claim_token( $body ) {
		return preg_match( '/eh-claim=([0-9a-f]+\.[0-9a-f]{64})/', $body, $m ) ? $m[1] : '';
	}

	/**
	 * Number of users with this email (whole network).
	 *
	 * @param string $email Email.
	 * @return int
	 */
	private function users_with( $email ) {
		return count(
			get_users(
				array(
					'search'         => $email,
					'search_columns' => array( 'user_email' ),
					'blog_id'        => 0,
				)
			)
		);
	}

	/**
	 * Sign-up rows of an email.
	 *
	 * @param string $email Email.
	 * @return array<int,array<string,mixed>>
	 */
	private function signups( $email ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', Eh_Feedback_Schema::table( 'signups' ), $email ), ARRAY_A );
	}

	/**
	 * Everything about a user that this flow must never change.
	 *
	 * @param int $uid User ID.
	 * @return array<string,mixed>
	 */
	private function snapshot( $uid ) {
		clean_user_cache( $uid );
		$u = get_userdata( $uid );
		return array(
			'row'   => $u->to_array(),
			'roles' => $u->roles,
			'meta'  => get_user_meta( $uid ),
		);
	}

	/**
	 * The answer without the parts that differ per ticket.
	 *
	 * @param WP_REST_Response $res Response.
	 * @return array<int,mixed>
	 */
	private function shape( $res ) {
		$data = $res->get_data();
		unset( $data['ref'], $data['number'] );
		return array( $res->get_status(), $data );
	}

	/**
	 * Sets the browser's "where does this POST come from" headers.
	 *
	 * @param string $fetch  Sec-Fetch-Site ('' = absent).
	 * @param string $origin Origin ('' = absent).
	 */
	private function post_from( $fetch, $origin ) {
		unset( $_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_ORIGIN'] );
		if ( '' !== $fetch ) {
			$_SERVER['HTTP_SEC_FETCH_SITE'] = $fetch;
		}
		if ( '' !== $origin ) {
			$_SERVER['HTTP_ORIGIN'] = $origin;
		}
	}

	// ---------------------------------------------------------------- new email

	/**
	 * A new email gets NO WordPress account yet (no user_register for other plugins), only a
	 * sign-up row without the raw token, and one email with a link; "check your email" answer.
	 */
	public function test_new_email_makes_no_account_until_the_link_is_used() {
		update_option( 'users_can_register', 0 );
		$registered = 0;
		$count      = function () use ( &$registered ) {
			++$registered;
		};
		add_action( 'user_register', $count );
		$res = $this->guest_ticket( 'New.Person@Example.com' );
		remove_action( 'user_register', $count );

		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'email', $res->get_data()['follow'] );
		$this->assertSame( 0, $registered, 'no user_register before the email is confirmed' );
		$this->assertSame( 0, $this->users_with( 'new.person@example.com' ) );

		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( 'new.person@example.com', $mails[0]['to'][0][0] );
		$token = $this->login_token( $mails[0]['body'] );
		$this->assertNotSame( '', $token );
		$this->assertStringNotContainsString( 'Some Visitor', $mails[0]['body'], 'no guest-typed text in emails' );
		$this->assertStringNotContainsString( 'button is broken', $mails[0]['body'] );

		$rows = $this->signups( 'new.person@example.com' );
		$this->assertNotEmpty( $rows );
		$this->assertStringNotContainsString( $token, wp_json_encode( $rows ), 'only a hash is stored' );
		$this->assertNull( $this->ticket_by_number( $res->get_data()['number'] )['reporter_id'] );
	}

	/**
	 * Pressing the button makes the account (safe role, guest's name), links the ticket, opens it;
	 * the link works once; the sign-up rows are gone.
	 */
	public function test_link_makes_the_account_once_and_links_the_ticket() {
		$number = $this->guest_ticket( 'once@example.com' )->get_data()['number'];
		$token  = $this->login_token( $this->mails()[0]['body'] );

		$this->assertNotNull( Eh_Feedback_Accounts::peek( $token ), 'peeking does not use it up' );
		$this->assertNotNull( Eh_Feedback_Accounts::peek( $token ) );

		$out = Eh_Feedback_Accounts::redeem( $token, 0 );
		$this->assertSame( 'login', $out['action'] );
		$user = get_userdata( $out['user'] );
		$this->assertSame( 'once@example.com', $user->user_email );
		$this->assertSame( array( 'subscriber' ), array_values( $user->roles ) );
		$this->assertStringStartsWith( 'guest-', $user->user_login, 'user name reveals nothing about the email' );
		$this->assertSame( 'Some Visitor', $user->display_name );
		$this->assertStringContainsString( '?eh=' . $number, $out['url'] );
		$ticket = $this->ticket_by_number( $number );
		$this->assertSame( (string) $user->ID, (string) $ticket['reporter_id'] );
		$this->assertTrue( Eh_Feedback_Permissions::can_view_ticket( $user->ID, $ticket ) );
		$this->assertSame( array(), $this->signups( 'once@example.com' ) );

		$this->assertSame( 'expired', Eh_Feedback_Accounts::redeem( $token, 0 )['action'], 'second use' );
		$this->assertSame( 1, $this->users_with( 'once@example.com' ) );
	}

	/**
	 * After 15 minutes the link no longer works and no account is made.
	 */
	public function test_link_expires() {
		global $wpdb;
		$this->guest_ticket( 'late@example.com' );
		$token = $this->login_token( $this->mails()[0]['body'] );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %d', Eh_Feedback_Schema::table( 'signups' ), time() - 1 ) );
		$this->assertSame( 'expired', Eh_Feedback_Accounts::redeem( $token, 0 )['action'] );
		$this->assertSame( 0, $this->users_with( 'late@example.com' ) );
	}

	/**
	 * Forged and malformed tokens fail; nothing is used up.
	 */
	public function test_forged_tokens_fail() {
		$this->guest_ticket( 'a@example.com' );
		$token  = $this->login_token( $this->mails()[0]['body'] );
		$last   = substr( $token, -1 );
		$forged = substr( $token, 0, -1 ) . ( 'a' === $last ? 'b' : 'a' );
		foreach ( array( $forged, '', 'x', strtoupper( $token ), $token . '0', '1.' . $token, str_repeat( '0', 64 ), array( $token ), null ) as $bad ) {
			$this->assertSame( 'expired', Eh_Feedback_Accounts::redeem( $bad, 0 )['action'], wp_json_encode( $bad ) );
		}
		$this->assertSame( 'login', Eh_Feedback_Accounts::redeem( $token, 0 )['action'], 'the real token still works' );
	}

	/**
	 * Someone logged in in the same browser: refused, and the link is not used up.
	 */
	public function test_logged_in_browser_does_not_use_up_the_link() {
		$this->guest_ticket( 'mine@example.com' );
		$token = $this->login_token( $this->mails()[0]['body'] );
		$other = $this->user( 'subscriber' );
		$this->assertSame( 'other_user', Eh_Feedback_Accounts::redeem( $token, $other )['action'] );
		$this->assertSame( 'login', Eh_Feedback_Accounts::redeem( $token, 0 )['action'] );
	}

	/**
	 * Review fix 2: more tickets never cancel a link that still works. Up to 3 working links;
	 * after that no new email; any one link links every ticket.
	 */
	public function test_more_tickets_never_cancel_a_working_link() {
		$numbers = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$numbers[] = $this->guest_ticket( 'twice@example.com' )->get_data()['number'];
		}
		$mails = $this->mails();
		$this->assertCount( Eh_Feedback_Accounts::MAX_LIVE_LINKS, $mails, 'no 4th link while 3 work' );
		$first = $this->login_token( $mails[0]['body'] );
		foreach ( $mails as $mail ) {
			$this->assertNotNull( Eh_Feedback_Accounts::peek( $this->login_token( $mail['body'] ) ), 'every link still works' );
		}
		$out = Eh_Feedback_Accounts::redeem( $first, 0 );
		$this->assertSame( 'login', $out['action'] );
		foreach ( $numbers as $number ) {
			$this->assertSame( (string) $out['user'], (string) $this->ticket_by_number( $number )['reporter_id'], 'ticket ' . $number );
		}
		$this->assertSame( 'expired', Eh_Feedback_Accounts::redeem( $this->login_token( $mails[1]['body'] ), 0 )['action'], 'the other links end with the sign-up' );
	}

	/**
	 * If the email got an account between the email and the press, the link never logs into it.
	 */
	public function test_email_registered_meanwhile_is_not_logged_in() {
		$this->guest_ticket( 'race@example.com' );
		$token = $this->login_token( $this->mails()[0]['body'] );
		$admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'race@example.com',
			)
		);
		$before = $this->snapshot( $admin );
		$out    = Eh_Feedback_Accounts::redeem( $token, 0 );
		$this->assertSame( 'existing', $out['action'] );
		$this->assertSame( 0, $out['user'] );
		$this->assertStringContainsString( 'wp-login.php', $out['url'] );
		$this->assertSame( $before, $this->snapshot( $admin ) );
		$this->assertSame( 1, $this->users_with( 'race@example.com' ) );
	}

	// ---------------------------------------------------------------- existing email (safety rule)

	/**
	 * An existing account (an admin here) is never logged in, changed or linked; it gets a
	 * different email; the widget's answer is the same as for a new email.
	 */
	public function test_existing_admin_email_is_never_logged_in_or_changed() {
		$admin  = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'boss@example.com',
			)
		);
		$before = $this->snapshot( $admin );

		$new = $this->guest_ticket( 'fresh@example.com' );
		reset_phpmailer_instance();
		$res = $this->guest_ticket( 'BOSS@example.com' );
		$this->assertSame( $this->shape( $new ), $this->shape( $res ), 'same answer: no way to tell who has an account' );

		$this->assertSame( $before, $this->snapshot( $admin ), 'nothing about the admin changed' );
		$this->assertSame( 1, $this->users_with( 'boss@example.com' ), 'no second account' );
		$this->assertSame( array(), $this->signups( 'boss@example.com' ), 'no sign-up for a known email' );
		$this->assertNull( $this->ticket_by_number( $res->get_data()['number'] )['reporter_id'], 'not linked' );

		$mails = $this->mails();
		$this->assertCount( 1, $mails );
		$this->assertSame( 'boss@example.com', $mails[0]['to'][0][0] );
		$this->assertSame( '', $this->login_token( $mails[0]['body'] ), 'no login link for an existing account' );
		$this->assertNotSame( '', $this->claim_token( $mails[0]['body'] ), 'a "log in to follow" link instead' );
		$this->assertStringNotContainsString( 'on this website', $mails[0]['body'] );
	}

	/**
	 * An existing client: the claim link only works after their own login, only for them, and
	 * then makes the ticket theirs.
	 */
	public function test_claim_link_works_only_after_the_owners_own_login() {
		$sub    = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_email' => 'client@example.com',
			)
		);
		$before = $this->snapshot( $sub );
		$number = $this->guest_ticket( 'client@example.com' )->get_data()['number'];
		$this->assertSame( $before, $this->snapshot( $sub ) );
		$claim = $this->claim_token( $this->mails()[0]['body'] );

		$out = Eh_Feedback_Accounts::claim( $claim, 0 );
		$this->assertSame( 'login', $out['action'] );
		$this->assertStringContainsString( 'wp-login.php', $out['url'] );

		$other = $this->user( 'subscriber' );
		$this->assertSame( 'not_found', Eh_Feedback_Accounts::claim( $claim, $other )['action'] );
		$this->assertNull( $this->ticket_by_number( $number )['reporter_id'] );

		$last   = substr( $claim, -1 );
		$forged = substr( $claim, 0, -1 ) . ( 'a' === $last ? 'b' : 'a' );
		$this->assertSame( 'expired', Eh_Feedback_Accounts::claim( $forged, $sub )['action'] );

		$out = Eh_Feedback_Accounts::claim( $claim, $sub );
		$this->assertSame( 'redirect', $out['action'] );
		$this->assertStringContainsString( '?eh=' . $number, $out['url'] );
		$this->assertSame( (string) $sub, (string) $this->ticket_by_number( $number )['reporter_id'] );
	}

	/**
	 * Expired claim links, and claims for tickets with someone else's email, fail.
	 */
	public function test_claim_link_expiry_and_email_match() {
		$sub    = $this->user( 'subscriber' );
		$ticket = $this->ticket();
		$url    = Eh_Feedback_Accounts::claim_link( $sub, $ticket['id'], time() - 1 );
		$this->assertSame( 1, preg_match( '/eh-claim=([0-9a-f.]+)/', $url, $m ) );
		$this->assertSame( 'expired', Eh_Feedback_Accounts::claim( $m[1], $sub )['action'] );

		$url = Eh_Feedback_Accounts::claim_link( $sub, $ticket['id'] );
		$this->assertSame( 1, preg_match( '/eh-claim=([0-9a-f.]+)/', $url, $m ) );
		$this->assertSame( 'not_found', Eh_Feedback_Accounts::claim( $m[1], $sub )['action'], 'ticket has no guest email of theirs' );
		$this->assertNull( Eh_Feedback_Store::get( 'tickets', $ticket['id'] )['reporter_id'] );
	}

	// ---------------------------------------------------------------- role cap, settings, limits

	/**
	 * No safe role (Subscriber mapped to Team, or a role that can write): nothing made or sent.
	 */
	public function test_unsafe_role_stops_sign_ups() {
		$this->map_roles( array( 'subscriber' => 'team' ) );
		$res = $this->guest_ticket( 'team@example.com' );
		$this->assertSame( 201, $res->get_status() );
		$this->assertNull( $res->get_data()['follow'] );
		$this->assertSame( array(), $this->signups( 'team@example.com' ) );
		$this->assertCount( 0, $this->mails() );

		$this->map_roles( array() );
		$this->settings( array( 'guest_account_role' => 'author' ) );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role() );
		$this->guest_ticket( 'author@example.com' );
		$this->assertSame( array(), $this->signups( 'author@example.com' ) );
		$this->assertCount( 0, $this->mails() );
	}

	/**
	 * The role became unsafe between email and press: no account (fail closed).
	 */
	public function test_role_unsafe_at_press_time_makes_no_account() {
		$this->guest_ticket( 'later@example.com' );
		$token = $this->login_token( $this->mails()[0]['body'] );
		$this->map_roles( array( 'subscriber' => 'team' ) );
		$this->assertSame( 'failed', Eh_Feedback_Accounts::redeem( $token, 0 )['action'] );
		$this->assertSame( 0, $this->users_with( 'later@example.com' ) );
	}

	/**
	 * Another plugin changing the new account's role: the account is removed again (fail closed).
	 */
	public function test_account_changed_by_another_plugin_is_removed() {
		$this->guest_ticket( 'hooked@example.com' );
		$token   = $this->login_token( $this->mails()[0]['body'] );
		$promote = function ( $uid ) {
			( new WP_User( $uid ) )->set_role( 'editor' );
		};
		add_action( 'user_register', $promote );
		$out = Eh_Feedback_Accounts::redeem( $token, 0 );
		remove_action( 'user_register', $promote );
		$this->assertSame( 'failed', $out['action'] );
		$this->assertSame( 0, $this->users_with( 'hooked@example.com' ) );
	}

	/**
	 * Setting off: nothing is stored or sent, the widget isn't told to check email.
	 */
	public function test_setting_off_creates_nothing() {
		$this->settings( array( 'guest_accounts' => false ) );
		$res = $this->guest_ticket( 'off@example.com' );
		$this->assertSame( 201, $res->get_status() );
		$this->assertNull( $res->get_data()['follow'] );
		$this->assertSame( array(), $this->signups( 'off@example.com' ) );
		$this->assertCount( 0, $this->mails() );
	}

	/**
	 * Settings: on by default (also for sites updated without the key), off when the form says 0.
	 */
	public function test_setting_default_and_form() {
		$this->assertTrue( Eh_Feedback_Settings::sanitize( array() )['guest_accounts'] );
		$this->assertFalse( Eh_Feedback_Settings::sanitize( array( 'guest_accounts' => '0' ) )['guest_accounts'] );
		$this->assertTrue( Eh_Feedback_Settings::sanitize( array( 'guest_accounts' => '1' ) )['guest_accounts'] );
		Eh_Feedback_Admin::apply( array(), array( 'guests_enabled' => '1', 'guest_accounts' => '0' ), 'own' );
		$this->assertFalse( Eh_Feedback_Accounts::enabled() );
		Eh_Feedback_Admin::apply( array(), array( 'guests_enabled' => '1', 'guest_accounts' => '1' ), 'own' );
		$this->assertTrue( Eh_Feedback_Accounts::enabled() );
		Eh_Feedback_Admin::apply( array(), array( 'guests_enabled' => '0', 'guest_accounts' => '1' ), 'own' );
		$this->assertFalse( Eh_Feedback_Accounts::enabled(), 'guests off = no accounts' );
	}

	/**
	 * Rate limits per email and per visitor: the ticket is still saved, the answer is the same,
	 * only the email or sign-up is skipped.
	 */
	public function test_rate_limits() {
		$limits = function ( $l ) {
			$l['login_mail_email_hour'] = array( 1, 3600 );
			$l['signup_ip_day']         = array( 1, 86400 );
			return $l;
		};
		add_filter( 'eh_feedback_rate_limits', $limits );

		$first  = $this->guest_ticket( 'limit@example.com' );
		$second = $this->guest_ticket( 'limit@example.com' );
		$this->assertSame( $this->shape( $first ), $this->shape( $second ) );
		$this->assertCount( 1, $this->mails(), 'one email per hour per address' );

		reset_phpmailer_instance();
		$_SERVER['REMOTE_ADDR'] = '192.0.2.7';
		$this->post_ticket( $this->guest_body( array( 'guest' => array( 'name' => 'X', 'email' => 'ip1@example.com' ) ) ) );
		$res = $this->post_ticket( $this->guest_body( array( 'guest' => array( 'name' => 'X', 'email' => 'ip2@example.com' ) ) ) );
		remove_filter( 'eh_feedback_rate_limits', $limits );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( 'email', $res->get_data()['follow'] );
		$this->assertNotEmpty( $this->signups( 'ip1@example.com' ) );
		$this->assertSame( array(), $this->signups( 'ip2@example.com' ), 'one sign-up per visitor per day' );
	}

	/**
	 * Whatever goes wrong with the email, the ticket is saved.
	 */
	public function test_trouble_never_fails_the_ticket() {
		$boom = function () {
			throw new RuntimeException( 'boom' );
		};
		add_filter( 'wp_mail', $boom );
		$res = $this->guest_ticket( 'boom@example.com' );
		remove_filter( 'wp_mail', $boom );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( 'email', $res->get_data()['follow'] );
	}

	/**
	 * Logged-in senders: no sign-up, follow is null.
	 */
	public function test_logged_in_sender_gets_no_email() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$res = $this->post_ticket( $this->body() );
		$this->assertSame( 201, $res->get_status() );
		$this->assertNull( $res->get_data()['follow'] );
		$this->assertCount( 0, $this->mails() );
	}

	/**
	 * Unused sign-ups are deleted after a few days.
	 */
	public function test_old_sign_ups_are_cleaned_up() {
		global $wpdb;
		$this->guest_ticket( 'old@example.com' );
		$this->guest_ticket( 'new@example.com' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET keep_until = %d WHERE email = %s', Eh_Feedback_Schema::table( 'signups' ), time() - 1, 'old@example.com' ) );
		Eh_Feedback_Accounts::cleanup();
		$this->assertSame( array(), $this->signups( 'old@example.com' ) );
		$this->assertNotEmpty( $this->signups( 'new@example.com' ) );
	}

	// ---------------------------------------------------------------- "send me a new link"

	/**
	 * A new link only for an email with a waiting sign-up and no account; the page answer is the
	 * same either way; rate-limited per visitor.
	 */
	public function test_new_link_request() {
		$this->guest_ticket( 'again@example.com' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %d', Eh_Feedback_Schema::table( 'signups' ), time() - 1 ) );
		reset_phpmailer_instance();

		$this->assertTrue( Eh_Feedback_Accounts::request_new_link( 'Again@Example.com' ) );
		$this->assertCount( 1, $this->mails() );
		$token = $this->login_token( $this->mails()[0]['body'] );
		$this->assertNotNull( Eh_Feedback_Accounts::peek( $token ) );

		self::factory()->user->create( array( 'user_email' => 'known@example.com' ) );
		$this->assertFalse( Eh_Feedback_Accounts::request_new_link( 'nobody@example.com' ) );
		$this->assertFalse( Eh_Feedback_Accounts::request_new_link( 'known@example.com' ) );
		$this->assertFalse( Eh_Feedback_Accounts::request_new_link( 'not an email' ) );
		$this->assertCount( 1, $this->mails() );

		// The page says the same thing for a known and an unknown email.
		$_GET[ Eh_Feedback_Accounts::NEW_LINK_PARAM ] = '1';
		$_SERVER['REQUEST_METHOD']                    = 'POST';
		$this->post_from( 'same-origin', self::ORIGIN );
		$_POST['eh_email'] = 'again@example.com';
		$known             = $this->page();
		$_POST['eh_email'] = 'nobody@example.com';
		$this->assertSame( $known, $this->page() );

		$limits = function ( $l ) {
			$l['new_link_ip_hour'] = array( 0, 3600 );
			return $l;
		};
		add_filter( 'eh_feedback_rate_limits', $limits );
		$this->assertFalse( Eh_Feedback_Accounts::request_new_link( 'again@example.com' ) );
		remove_filter( 'eh_feedback_rate_limits', $limits );
	}

	// ---------------------------------------------------------------- pages

	/**
	 * Runs the page handler and returns what wp_die() said ('' if it did not die).
	 *
	 * @return string
	 */
	private function page() {
		try {
			Eh_Feedback_Accounts::handle_request();
		} catch ( WPDieException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	/**
	 * Review fix 3: a POST must say it comes from this site (Sec-Fetch-Site and/or Origin).
	 */
	public function test_same_site_post_needs_a_browser_signal() {
		$cases = array(
			array( '', '', false ),
			array( 'cross-site', '', false ),
			array( 'same-site', '', false ),
			array( 'none', '', false ),
			array( '', 'null', false ),
			array( '', 'https://evil.example', false ),
			array( 'same-origin', 'https://evil.example', false ),
			array( 'cross-site', self::ORIGIN, false ),
			array( 'same-origin', '', true ),
			array( '', self::ORIGIN, true ),
			array( 'same-origin', self::ORIGIN, true ),
		);
		foreach ( $cases as $case ) {
			$this->post_from( $case[0], $case[1] );
			$this->assertSame( $case[2], Eh_Feedback_Accounts::same_site_post(), wp_json_encode( $case ) );
		}
	}

	/**
	 * Opening the link shows a button (POST form) and uses nothing up; a bad link shows the
	 * "expired" page with a "new link" form; a POST without a same-site signal uses nothing up.
	 */
	public function test_link_page() {
		$this->guest_ticket( 'page@example.com' );
		$token = $this->login_token( $this->mails()[0]['body'] );

		$_GET[ Eh_Feedback_Accounts::LOGIN_PARAM ] = $token;
		$html = $this->page();
		$this->assertStringContainsString( 'method="post"', $html );
		$this->assertNotNull( Eh_Feedback_Accounts::peek( $token ) );

		$_GET[ Eh_Feedback_Accounts::LOGIN_PARAM ] = 'nonsense';
		$expired = $this->page();
		$this->assertStringContainsString( 'expired', $expired );
		$this->assertStringContainsString( 'eh-new-link', $expired );

		$_GET[ Eh_Feedback_Accounts::LOGIN_PARAM ] = $token;
		$_POST['eh_login']                         = $token;
		$_SERVER['REQUEST_METHOD']                 = 'POST';
		foreach ( array( array( '', '' ), array( 'cross-site', '' ), array( 'same-origin', 'https://evil.example' ) ) as $from ) {
			$this->post_from( $from[0], $from[1] );
			$this->assertStringContainsString( 'expired', $this->page(), wp_json_encode( $from ) );
		}
		$this->assertNotNull( Eh_Feedback_Accounts::peek( $token ), 'a refused POST uses nothing up' );
		$this->assertSame( 0, $this->users_with( 'page@example.com' ) );
	}

	// ---------------------------------------------------------------- multisite

	/**
	 * Multisite: the new account belongs to this site only.
	 */
	public function test_multisite_new_account_is_on_this_site_only() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$other = self::factory()->blog->create();
		$this->guest_ticket( 'ms@example.com' );
		$out = Eh_Feedback_Accounts::redeem( $this->login_token( $this->mails()[0]['body'] ), 0 );
		$this->assertSame( 'login', $out['action'] );
		$this->assertTrue( is_user_member_of_blog( $out['user'], get_current_blog_id() ) );
		$this->assertFalse( is_user_member_of_blog( $out['user'], $other ) );
		$this->assertFalse( is_super_admin( $out['user'] ) );
	}

	/**
	 * Review fix 4: a network user from another site is "existing": not added or changed at
	 * ticket time; after their own login the claim link adds them to this site with the safe
	 * guest role and links the ticket. Someone else's claim does nothing.
	 */
	public function test_multisite_network_user_joins_this_site_on_claim() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$other     = self::factory()->blog->create();
		$elsewhere = self::factory()->user->create( array( 'user_email' => 'net@example.com' ) );
		add_user_to_blog( $other, $elsewhere, 'subscriber' );
		remove_user_from_blog( $elsewhere, get_current_blog_id() );
		$before = $this->snapshot( $elsewhere );

		$number = $this->guest_ticket( 'net@example.com' )->get_data()['number'];
		$this->assertFalse( is_user_member_of_blog( $elsewhere, get_current_blog_id() ), 'not added at ticket time' );
		$this->assertSame( $before, $this->snapshot( $elsewhere ) );
		$body = $this->mails()[0]['body'];
		$this->assertSame( '', $this->login_token( $body ) );
		$claim = $this->claim_token( $body );

		$stranger = $this->user( 'subscriber' );
		$this->assertSame( 'not_found', Eh_Feedback_Accounts::claim( $claim, $stranger )['action'] );
		$this->assertFalse( is_user_member_of_blog( $elsewhere, get_current_blog_id() ) );

		$out = Eh_Feedback_Accounts::claim( $claim, $elsewhere );
		$this->assertSame( 'redirect', $out['action'] );
		$this->assertTrue( is_user_member_of_blog( $elsewhere, get_current_blog_id() ) );
		$this->assertSame( array( 'subscriber' ), array_values( get_userdata( $elsewhere )->roles ) );
		$this->assertSame( (string) $elsewhere, (string) $this->ticket_by_number( $number )['reporter_id'] );
	}
}
