<?php
/**
 * W2: the intake route POST /eh-feedback/v1/tickets. Who may send, every field check, spam checks.
 *
 * @package EhFeedback
 */

/**
 * Intake tests.
 */
class Test_Intake extends Eh_Rest_Test_Case {

	/**
	 * Every role that maps to Client or above may send; the ticket records who sent it.
	 */
	public function test_allowed_roles_can_send() {
		foreach ( array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ) as $role ) {
			$uid = $this->user( $role );
			wp_set_current_user( $uid );
			$res = $this->post_ticket( $this->body() );
			$this->assertSame( 201, $res->get_status(), $role . ': ' . wp_json_encode( $res->get_data() ) );
			$data = $res->get_data();
			$this->assertSame( '#' . $data['number'], $data['ref'] );
			$this->assertNull( $data['upload'] );
			$t = $this->ticket_by_number( $data['number'] );
			$this->assertSame( (string) $uid, (string) $t['reporter_id'], $role );
			$this->assertSame( 'client', $t['visibility'] );
			// 0.11.1: the "View ticket" short link, on this site, for this ticket.
			$this->assertSame( add_query_arg( 'eh', (string) $data['number'], home_url( '/' ) ), $data['view'], $role );
		}
	}

	/**
	 * Guests get no "View ticket" link (they have no login yet; they follow the ticket by email).
	 */
	public function test_guests_get_no_view_link() {
		$this->guests( true );
		$res = $this->post_ticket( $this->guest_body() );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertArrayHasKey( 'view', $res->get_data() );
		$this->assertNull( $res->get_data()['view'] );
	}

	/**
	 * A role mapped to "No access" is refused, and nothing is saved.
	 */
	public function test_no_access_role_is_refused() {
		$this->add_test_role( 'eh_blocked', array( 'read' => true ) );
		$this->map_roles( array( 'eh_blocked' => 'none' ) );
		wp_set_current_user( $this->user( 'eh_blocked' ) );
		$before = $this->ticket_count();
		$this->assertRefused( 403, 'no_project_access', $this->post_ticket( $this->body() ) );
		$this->assertSame( $before, $this->ticket_count() );
	}

	/**
	 * Logged in without the REST nonce: refused (never treated as someone else).
	 */
	public function test_logged_in_needs_the_nonce() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 403, 'rest_cookie_invalid_nonce', $this->post_ticket( $this->body(), array( 'X-WP-Nonce' => '' ) ) );
		$this->assertRefused( 403, 'rest_cookie_invalid_nonce', $this->post_ticket( $this->body(), array( 'X-WP-Nonce' => 'abcdef0123' ) ) );
	}

	/**
	 * Logged in with guest details: refused (the account says who it is).
	 */
	public function test_logged_in_may_not_send_guest_details() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 400, 'invalid_guest', $this->post_ticket( $this->guest_body() ) );
	}

	/**
	 * Guests: refused while switched off (the default), accepted when on; name + email only in
	 * ticket_contacts, nowhere in the tickets table.
	 */
	public function test_guests_off_then_on() {
		$this->assertRefused( 401, 'login_required', $this->post_ticket( $this->guest_body() ) );

		$this->guests( true );
		$res = $this->post_ticket( $this->guest_body() );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$t = $this->ticket_by_number( $res->get_data()['number'] );
		$this->assertNull( $t['reporter_id'] );
		$this->assertSame( '', $t['guest_name'] );
		foreach ( $t as $col => $value ) {
			$this->assertStringNotContainsStringIgnoringCase( 'gina@example.com', (string) $value, 'no email in tickets.' . $col );
		}
		global $wpdb;
		$contact = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id = %s', Eh_Feedback_Schema::table( 'ticket_contacts' ), $t['id'] ), ARRAY_A );
		$this->assertSame( 'Gina Guest', $contact['name'] );
		$this->assertSame( 'gina@example.com', $contact['email'] );
	}

	/**
	 * Guests must give name + email.
	 */
	public function test_guest_details_required_and_checked() {
		$this->guests( true );
		$no_guest = $this->guest_body();
		unset( $no_guest['guest'] );
		$this->assertRefused( 400, 'guest_required', $this->post_ticket( $no_guest ) );
		$this->assertRefused( 400, 'invalid_guest.email', $this->post_ticket( $this->guest_body( array( 'guest' => array( 'name' => 'A', 'email' => 'not-an-email' ) ) ) ) );
		$this->assertRefused( 400, 'invalid_guest.name', $this->post_ticket( $this->guest_body( array( 'guest' => array( 'name' => '   ', 'email' => 'a@b.co' ) ) ) ) );
		$this->assertRefused( 400, 'invalid_guest.extra', $this->post_ticket( $this->guest_body( array( 'guest' => array( 'name' => 'A', 'email' => 'a@b.co', 'extra' => 1 ) ) ) ) );
	}

	/**
	 * The hidden trap field must stay empty (guests and logged-in people alike).
	 */
	public function test_trap_field() {
		$this->guests( true );
		$this->assertRefused( 400, 'spam_suspected', $this->post_ticket( $this->guest_body( array( 'hp' => 'http://spam.example' ) ) ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 400, 'spam_suspected', $this->post_ticket( $this->body( array( 'hp' => 'x' ) ) ) );
	}

	/**
	 * "Too fast to be human", expired, forged and missing form tokens.
	 */
	public function test_form_token_checks() {
		$this->guests( true );
		$this->assertRefused( 400, 'too_fast', $this->post_ticket( $this->guest_body( array( 'form_token' => Eh_Feedback_Guard::issue_form_token() ) ) ) );
		$this->assertRefused( 400, 'form_expired', $this->post_ticket( $this->guest_body( array( 'form_token' => Eh_Feedback_Guard::issue_form_token( time() - Eh_Feedback_Guard::MAX_AGE - 5 ) ) ) ) );
		$forged = preg_replace( '/^[0-9]+/', (string) ( time() - 100 ), Eh_Feedback_Guard::issue_form_token( time() - 10 ) );
		$this->assertRefused( 400, 'spam_suspected', $this->post_ticket( $this->guest_body( array( 'form_token' => $forged ) ) ) );
		$this->assertRefused( 400, 'spam_suspected', $this->post_ticket( $this->guest_body( array( 'form_token' => Eh_Feedback_Guard::issue_form_token( time() + 600 ) ) ) ) );
		$missing = $this->guest_body();
		unset( $missing['form_token'] );
		$this->assertRefused( 400, 'spam_suspected', $this->post_ticket( $missing ) );

		// The token check on its own.
		$t = 1700000000;
		$this->assertSame( '', Eh_Feedback_Guard::check_form_token( Eh_Feedback_Guard::issue_form_token( $t ), $t + Eh_Feedback_Guard::MIN_AGE ) );
		$this->assertSame( 'too_fast', Eh_Feedback_Guard::check_form_token( Eh_Feedback_Guard::issue_form_token( $t ), $t + 1 ) );
		$this->assertSame( 'form_expired', Eh_Feedback_Guard::check_form_token( Eh_Feedback_Guard::issue_form_token( $t ), $t + Eh_Feedback_Guard::MAX_AGE + 1 ) );
		$this->assertSame( 'spam_suspected', Eh_Feedback_Guard::check_form_token( array( 'x' ) ) );
	}

	/**
	 * Rate limits per visitor, per email, and for logged-in people.
	 */
	public function test_rate_limits() {
		$this->guests( true );
		$limits = static function ( $l ) {
			$l['guest_ip_10m']     = array( 2, 600 );
			$l['guest_email_hour'] = array( 1, 3600 );
			$l['user_10m']         = array( 2, 600 );
			return $l;
		};
		add_filter( 'eh_feedback_rate_limits', $limits );

		// Per email: the second ticket from the same email (another visitor address) is refused.
		$this->assertSame( 201, $this->post_ticket( $this->guest_body() )->get_status() );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$this->assertRefused( 429, 'rate_limited', $this->post_ticket( $this->guest_body() ) );

		// Per visitor: a third ticket from one address is refused, whatever the email.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.8';
		foreach ( array( 201, 201, 429 ) as $i => $expected ) {
			$other = array(
				'guest' => array(
					'name'  => 'Other',
					'email' => 'other' . $i . '@example.com',
				),
			);
			$this->assertSame( $expected, $this->post_ticket( $this->guest_body( $other ) )->get_status(), 'visitor ticket ' . $i );
		}

		// Logged in: per person.
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertSame( 201, $this->post_ticket( $this->body() )->get_status() );
		$this->assertSame( 201, $this->post_ticket( $this->body() )->get_status() );
		$this->assertRefused( 429, 'rate_limited', $this->post_ticket( $this->body() ) );
		remove_filter( 'eh_feedback_rate_limits', $limits );

		// An unknown limit kind fails closed; counters do not store addresses.
		$this->assertFalse( Eh_Feedback_Guard::hit( 'no_such_kind', 'x' ) );
		global $wpdb;
		$buckets = $wpdb->get_col( $wpdb->prepare( 'SELECT bucket FROM %i', Eh_Feedback_Schema::table( 'rate_limits' ) ) );
		$this->assertNotEmpty( $buckets );
		foreach ( $buckets as $b ) {
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $b );
		}
	}

	/**
	 * IPv6 visitors are counted per /64.
	 */
	public function test_ipv6_counts_per_block() {
		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa::1';
		$a                      = Eh_Feedback_Guard::client_ip();
		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:bbbb::9';
		$this->assertSame( $a, Eh_Feedback_Guard::client_ip() );
		$_SERVER['REMOTE_ADDR'] = 'nonsense';
		$this->assertSame( 'unknown', Eh_Feedback_Guard::client_ip() );
	}

	/**
	 * Requests from other sites, or without an Origin, are refused.
	 */
	public function test_origin_must_be_this_site() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 403, 'origin_not_allowed', $this->post_ticket( $this->body(), array( 'Origin' => 'https://evil.example' ) ) );
		$this->assertRefused( 403, 'origin_not_allowed', $this->post_ticket( $this->body(), array( 'Origin' => '' ) ) );
		$this->assertRefused( 403, 'origin_not_allowed', $this->post_ticket( $this->body(), array( 'Origin' => 'http://example.org.evil.example' ) ) );
	}

	/**
	 * A site served under more host names can allow them with a filter: then the Origin and the
	 * page address may use them; anything not listed is still refused.
	 */
	public function test_extra_allowed_origins() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$www                         = 'http://www.example.org';
		$body                        = $this->body();
		$body['capture']['page_url'] = $www . '/shop/';
		$this->assertRefused( 403, 'origin_not_allowed', $this->post_ticket( $body, array( 'Origin' => $www ) ), 'not allowed by default' );

		$add = static function ( $origins ) use ( $www ) {
			$origins[] = $www . '/';
			$origins[] = 'not a url';
			$origins[] = 42;
			return $origins;
		};
		add_filter( 'eh_feedback_allowed_origins', $add );
		$this->assertSame( array( self::ORIGIN, $www ), Eh_Feedback_Rest::site_origins(), 'cleaned to origins, junk dropped' );
		$this->assertSame( 201, $this->post_ticket( $body, array( 'Origin' => $www ) )->get_status() );
		// The page must still match the Origin it came from.
		$this->assertRefused( 400, 'invalid_capture.page_url', $this->post_ticket( $this->body(), array( 'Origin' => $www ) ) );
		$this->assertRefused( 403, 'origin_not_allowed', $this->post_ticket( $body, array( 'Origin' => 'https://evil.example' ) ) );
		remove_filter( 'eh_feedback_allowed_origins', $add );

		$broken = static function () {
			return 'nonsense';
		};
		add_filter( 'eh_feedback_allowed_origins', $broken );
		$this->assertSame( array( self::ORIGIN ), Eh_Feedback_Rest::site_origins(), 'a broken filter falls back to this site' );
		remove_filter( 'eh_feedback_allowed_origins', $broken );
	}

	/**
	 * No shared cap for all guests together (a few attackers could use it up for everyone).
	 */
	public function test_no_shared_guest_cap() {
		$this->assertArrayNotHasKey( 'guests_site_hour', Eh_Feedback_Guard::limits() );
		$this->guests( true );
		$limits = static function ( $l ) {
			$l['guest_ip_10m'] = array( 1, 600 );
			return $l;
		};
		add_filter( 'eh_feedback_rate_limits', $limits );
		for ( $i = 0; $i < 4; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '192.0.2.' . ( 10 + $i );
			$body                   = $this->guest_body( array( 'guest' => array( 'name' => 'G', 'email' => 'g' . $i . '@example.com' ) ) );
			$this->assertSame( 201, $this->post_ticket( $body )->get_status(), 'different visitors are not blocked by each other' );
		}
		remove_filter( 'eh_feedback_rate_limits', $limits );
	}

	/**
	 * The page must be on this site (same origin, below the home address).
	 */
	public function test_page_must_be_on_this_site() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		foreach ( array( 'https://evil.example/', 'http://example.org:8080/', 'javascript:alert(1)', 'not a url', '//example.org/x' ) as $url ) {
			$body                        = $this->body();
			$body['capture']['page_url'] = $url;
			$this->assertRefused( 400, 'invalid_capture.page_url', $this->post_ticket( $body ), $url );
		}
		$this->assertTrue( Eh_Feedback_Intake::under_home( 'https://a.test/blog/x', 'https://a.test/blog/' ) );
		$this->assertTrue( Eh_Feedback_Intake::under_home( 'https://a.test/blog', 'https://a.test/blog' ) );
		$this->assertFalse( Eh_Feedback_Intake::under_home( 'https://a.test/blogger/x', 'https://a.test/blog' ) );
		$this->assertFalse( Eh_Feedback_Intake::under_home( 'https://a.test/other/', 'https://a.test/blog/' ) );
	}

	/**
	 * Body format: JSON only, size cap, valid JSON, an object.
	 */
	public function test_body_format() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 415, 'unsupported_media_type', $this->post_ticket( $this->body(), array( 'Content-Type' => 'text/plain' ) ) );
		// Broken JSON is refused by WordPress itself before our code runs (its own error code).
		$this->assertRefused( 400, 'rest_invalid_json', $this->post_ticket( '{"type":' ) );
		$this->assertRefused( 400, 'invalid_ticket', $this->post_ticket( '[1,2]' ) );
		$big         = $this->body();
		$big['body'] = str_repeat( 'a', Eh_Feedback_Intake::MAX_JSON_BYTES );
		$this->assertRefused( 413, 'too_large', $this->post_ticket( $big ) );
		$this->assertRefused( 400, 'rest_invalid_json', $this->post_ticket( "{\"body\":\"\xff\xfe\"}" ) );
		// Our own decoder refuses the same things (in case WordPress ever stops checking).
		foreach ( array( '{"type":', "{\"body\":\"\xff\"}", '"text"' ) as $raw ) {
			try {
				Eh_Feedback_Intake::decode( $raw );
				$this->fail( 'decoded: ' . $raw );
			} catch ( Eh_Feedback_Http_Error $e ) {
				$this->assertSame( 400, $e->status );
			}
		}
	}

	/**
	 * Unknown fields, wrong types, lengths, control characters, numbers out of range.
	 */
	public function test_field_checks() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$cases = array(
			'invalid_ticket.admin'               => array( 'admin' => true ),
			'invalid_type'                       => array( 'type' => 'evil' ),
			'invalid_title'                      => array( 'title' => str_repeat( 'x', 201 ) ),
			'invalid_body'                       => array( 'body' => "bad\x07bell" ),
			'invalid_custom_fields'              => array( 'custom_fields' => array( 1, 2 ) ),
			'invalid_capture'                    => array( 'capture' => 'x' ),
			'invalid_screenshot.content_type'    => array(
				'screenshot' => array(
					'content_type' => 'text/html',
					'size'         => 10,
				),
			),
		);
		foreach ( $cases as $code => $over ) {
			$this->assertRefused( 400, $code, $this->post_ticket( $this->body( $over ) ), $code );
		}
		$capture_cases = array(
			'invalid_capture.pin_x'          => array( 'pin_x', 'left' ),
			'invalid_capture.viewport_w'     => array( 'viewport_w', 1.5 ),
			'invalid_capture.screen_w'       => array( 'screen_w', 100001 ),
			'invalid_capture.browser'        => array( 'browser', str_repeat( 'b', 81 ) ),
			'invalid_capture.capture_status' => array( 'capture_status', 'hacked' ),
			'invalid_capture.secret'         => array( 'secret', 'x' ),
			'invalid_console_errors'         => array( 'console_errors', array_fill( 0, 51, array( 'message' => 'x' ) ) ),
			'invalid_console_errors.message' => array( 'console_errors', array( array( 'line' => 3 ) ) ),
		);
		foreach ( $capture_cases as $code => $kv ) {
			$body                      = $this->body();
			$body['capture'][ $kv[0] ] = $kv[1];
			$this->assertRefused( 400, $code, $this->post_ticket( $body ), $code );
		}
		// Something must be said.
		$this->assertRefused( 400, 'invalid_body', $this->post_ticket( $this->body( array( 'body' => '   ' ) ) ) );
		// A screenshot exactly when the capture says one was taken.
		$this->assertRefused( 400, 'invalid_screenshot', $this->post_ticket( $this->body( array( 'screenshot' => array( 'content_type' => 'image/png', 'size' => 10 ) ) ) ) );
		$too_big                              = $this->body(
			array(
				'screenshot' => array(
					'content_type' => 'image/png',
					'size'         => Eh_Feedback_Files::MAX_BYTES + 1,
				),
			)
		);
		$too_big['capture']['capture_status'] = 'ok';
		$this->assertRefused( 400, 'invalid_screenshot.size', $this->post_ticket( $too_big ) );
	}

	/**
	 * Custom fields are checked against the chosen type's questions.
	 */
	public function test_custom_fields_follow_the_type() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$ok = $this->post_ticket(
			$this->body(
				array(
					'type'          => 'bug',
					'body'          => '',
					'custom_fields' => array(
						'what_happened' => 'It crashed',
						'expected'      => '   ',
					),
				)
			)
		);
		$this->assertSame( 201, $ok->get_status(), wp_json_encode( $ok->get_data() ) );
		$t = $this->ticket_by_number( $ok->get_data()['number'] );
		$this->assertSame( array( 'what_happened' => 'It crashed' ), json_decode( $t['custom_fields'], true ), 'blank answers dropped' );

		$this->assertRefused( 400, 'invalid_custom_fields.made_up', $this->post_ticket( $this->body( array( 'type' => 'bug', 'custom_fields' => array( 'made_up' => 'x' ) ) ) ) );
		$this->assertRefused( 400, 'invalid_custom_fields.what_happened', $this->post_ticket( $this->body( array( 'type' => 'general', 'custom_fields' => array( 'what_happened' => 'x' ) ) ) ) );
		$this->assertRefused( 400, 'invalid_custom_fields.steps', $this->post_ticket( $this->body( array( 'type' => 'bug', 'custom_fields' => array( 'steps' => str_repeat( 's', 2001 ) ) ) ) ) );
		$this->assertRefused( 400, 'invalid_custom_fields', $this->post_ticket( $this->body( array( 'custom_fields' => array( 'Bad-Key' => 'x' ) ) ) ) );
	}

	/**
	 * Content change: only with that type, both sides needed and different.
	 */
	public function test_content_change_rules() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$cc                              = $this->body(
			array(
				'type' => 'content_change',
				'body' => '',
			)
		);
		$cc['capture']['content_before'] = 'Old text';
		$cc['capture']['content_after']  = 'New text';
		$this->assertSame( 201, $this->post_ticket( $cc )->get_status() );

		$same                            = $cc;
		$same['capture']['content_after'] = 'Old text';
		$this->assertRefused( 400, 'invalid_capture.content_after', $this->post_ticket( $same ) );

		$missing = $cc;
		unset( $missing['capture']['content_before'] );
		$this->assertRefused( 400, 'invalid_capture.content_after', $this->post_ticket( $missing ) );

		$wrong_type         = $cc;
		$wrong_type['type'] = 'bug';
		$this->assertRefused( 400, 'invalid_capture.content_after', $this->post_ticket( $wrong_type ) );
	}

	/**
	 * Console errors and the page address are scrubbed before saving.
	 */
	public function test_captured_details_are_scrubbed() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$body                              = $this->body();
		$body['capture']['page_url']       = self::ORIGIN . '/account/?token=abc123secret&page=2#access_' . 'token=' . implode( '.', array( 'eyJhbGciOiJI', 'eyJzdWIiOiIx', 'c2lnbmF0dXJl' ) );
		$body['capture']['console_errors'] = array(
			array(
				'message' => 'Failed for bob@example.com with api_' . 'key=sk_' . 'live_ABCDEFGH12345678',
				'source'  => self::ORIGIN . '/app.js?session=xyz',
				'line'    => 12,
				'at'      => '2026-11-30T10:00:00.000Z',
			),
		);
		$res = $this->post_ticket( $body );
		$this->assertSame( 201, $res->get_status() );
		$t = $this->ticket_by_number( $res->get_data()['number'] );
		$this->assertStringNotContainsString( 'abc123secret', $t['page_url'] );
		$this->assertStringContainsString( 'page=2', $t['page_url'] );
		$this->assertStringNotContainsString( 'eyJ', $t['page_url'] );
		$errors = json_decode( $t['console_errors'], true );
		$this->assertStringNotContainsString( 'bob@example.com', $errors[0]['message'] );
		$this->assertStringNotContainsString( 'sk_live_', $errors[0]['message'] );
		$this->assertStringNotContainsString( 'xyz', $errors[0]['source'] );
		$this->assertSame( 12, $errors[0]['line'] );
	}

	/**
	 * The scrubber on its own (same results as the Worker's).
	 */
	public function test_scrubber() {
		$this->assertSame( 'sent Bearer [redacted]', Eh_Feedback_Scrub::text( 'sent Bearer abcdefghijklmnop' ) );
		$this->assertSame( 'card [redacted-number]', Eh_Feedback_Scrub::text( 'card 4242 4242 4242 4242' ) );
		$this->assertSame( 'order 1234567890123', Eh_Feedback_Scrub::text( 'order 1234567890123' ) );
		$this->assertSame( '[redacted-email] wrote', Eh_Feedback_Scrub::text( 'ann@example.co.uk wrote' ) );
		$this->assertSame( 'https://a.test/x?email=redacted&q=hat', Eh_Feedback_Scrub::url( 'https://user:pw@a.test/x?email=a%40b.c&q=hat' ) );
		$this->assertSame( 'https://a.test/#top', Eh_Feedback_Scrub::url( 'https://a.test#top' ) );
	}

	/**
	 * A history line is written for the new ticket.
	 */
	public function test_creation_is_logged() {
		$uid = $this->user( 'subscriber' );
		wp_set_current_user( $uid );
		$t = $this->ticket_by_number( $this->post_ticket( $this->body() )->get_data()['number'] );
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id = %s', Eh_Feedback_Schema::table( 'activity' ), $t['id'] ), ARRAY_A );
		$this->assertSame( 'created', $row['action'] );
		$this->assertSame( (string) $uid, (string) $row['actor_id'] );
	}

	/**
	 * GET /session: guests learn whether they may send and get a form token; logged-in people get
	 * their name and the ticket types; a stale nonce is reported (the widget renews it).
	 */
	public function test_session() {
		$res = $this->request( 'GET', '/eh-feedback/v1/session', null, array( 'Origin' => '' ) );
		$this->assertSame( 200, $res->get_status() );
		$d = $res->get_data();
		$this->assertFalse( $d['logged_in'] );
		$this->assertFalse( $d['can_submit'] );
		$this->assertSame( '', $d['form_token'] );
		$this->assertArrayNotHasKey( 'types', $d );

		$this->guests( true );
		$d = $this->request( 'GET', '/eh-feedback/v1/session', null, array( 'Origin' => '' ) )->get_data();
		$this->assertTrue( $d['can_submit'] );
		$this->assertSame( 'too_fast', Eh_Feedback_Guard::check_form_token( $d['form_token'] ) );
		$this->assertSame( '', $d['name'] );

		$uid = $this->user( 'subscriber' );
		wp_update_user(
			array(
				'ID'           => $uid,
				'display_name' => 'Sam Sub',
			)
		);
		wp_set_current_user( $uid );
		$res = $this->request( 'GET', '/eh-feedback/v1/session', null, array( 'Origin' => '' ) );
		$d   = $res->get_data();
		$this->assertTrue( $d['logged_in'] );
		$this->assertSame( 'Sam Sub', $d['name'] );
		$this->assertSame( '', $d['form_token'] );
		$this->assertSame( array( 'general', 'bug', 'content_change', 'design_tweak', 'question' ), wp_list_pluck( $d['types'], 'key' ) );
		$this->assertSame( 'no-store, private', $res->get_headers()['Cache-Control'] );

		$this->assertRefused( 403, 'rest_cookie_invalid_nonce', $this->request( 'GET', '/eh-feedback/v1/session', null, array( 'X-WP-Nonce' => 'abcdef0123' ) ) );
		$this->assertRefused( 403, 'origin_not_allowed', $this->request( 'GET', '/eh-feedback/v1/session', null, array( 'Origin' => 'https://evil.example' ) ) );
	}
}
