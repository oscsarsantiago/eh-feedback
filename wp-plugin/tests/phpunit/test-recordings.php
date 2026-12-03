<?php
/**
 * W4b: the 15 s screen recording. Upload link (one-shot, per person), real-content check (gzip +
 * JSON shape), size cap, gzip bomb guard, protected read route (client A vs B), the sandboxed player
 * page, delete with the ticket, "delete older than N months", settings.
 *
 * @package EhFeedback
 */

/**
 * Recording tests.
 */
class Test_Recordings extends Eh_Rest_Test_Case {

	/**
	 * Recording settings.
	 *
	 * @param array<string,mixed> $values Settings to change.
	 */
	private function settings( array $values ) {
		update_option( Eh_Feedback_Settings::OPTION, array_merge( Eh_Feedback_Settings::all(), $values ) );
	}

	/**
	 * A small valid recording's events.
	 *
	 * @param int $start First timestamp (ms).
	 * @return array<int,array<string,mixed>>
	 */
	private function events( $start = 1700000000000 ) {
		return array(
			array(
				'type'      => 4,
				'data'      => array(
					'href'   => self::ORIGIN . '/shop/',
					'width'  => 1280,
					'height' => 800,
				),
				'timestamp' => $start,
			),
			array(
				'type'      => 2,
				'data'      => array(
					'node'          => array(
						'type'       => 0,
						'id'         => 1,
						'childNodes' => array(),
					),
					'initialOffset' => array(
						'top'  => 0,
						'left' => 0,
					),
				),
				'timestamp' => $start + 5,
			),
			array(
				'type'      => 3,
				'data'      => array(
					'source'    => 1,
					'positions' => array(
						array(
							'x'          => 10,
							'y'          => 20,
							'id'         => 1,
							'timeOffset' => 0,
						),
					),
				),
				'timestamp' => $start + 1000,
			),
		);
	}

	/**
	 * A gzip file as the widget makes it.
	 *
	 * @param mixed $data Contents (encoded as JSON unless a string).
	 * @return string
	 */
	private function gz( $data = null ) {
		$json = is_string( $data ) ? $data : (string) wp_json_encode(
			null === $data ? array(
				'v'      => 1,
				'events' => $this->events(),
			) : $data
		);
		return (string) gzencode( $json );
	}

	/**
	 * Creates a ticket announcing a recording; returns array( answer data, ticket row ).
	 *
	 * @param int $size Announced size (0 = the real size of gz()).
	 * @return array{0:array<string,mixed>,1:array<string,mixed>}
	 */
	private function ticket_announcing( $size = 0 ) {
		$res = $this->post_ticket(
			$this->body(
				array(
					'recording' => array(
						'content_type' => 'application/gzip',
						'size'         => $size > 0 ? $size : strlen( $this->gz() ),
					),
				)
			)
		);
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$data = $res->get_data();
		return array( $data, $this->ticket_by_number( $data['number'] ) );
	}

	/**
	 * The recording file of a ticket.
	 *
	 * @param string $id Ticket ID.
	 * @return string
	 */
	private function rec_file( $id ) {
		return (string) Eh_Feedback_Store::get( 'tickets', $id )['recording_file'];
	}

	/**
	 * GET a ticket's recording.
	 *
	 * @param string               $id      Ticket ID.
	 * @param array<string,string> $headers Headers.
	 * @return WP_REST_Response
	 */
	private function get_rec( $id, array $headers = array() ) {
		return $this->request( 'GET', '/eh-feedback/v1/tickets/' . $id . '/recording', null, array_merge( array( 'Origin' => '' ), $headers ) );
	}

	/**
	 * Happy path: the link is offered, works once, stores rec-<random>.json.gz with its size.
	 */
	public function test_upload_happy_path_and_only_once() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		list( $data, $ticket ) = $this->ticket_announcing();
		$this->assertNull( $data['upload'], 'no screenshot announced, no screenshot link' );
		$this->assertSame( 'POST', $data['recording_upload']['method'] );
		$this->assertSame( array( 'Content-Type' => 'application/gzip' ), $data['recording_upload']['headers'] );
		$this->assertSame( 0, strpos( $data['recording_upload']['url'], self::ORIGIN ), 'upload goes to this site' );
		$token = $this->token_of( $data['recording_upload']['url'] );

		$res = $this->upload( $token, $this->gz(), 'application/gzip' );
		$this->assertSame( 204, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$row                = Eh_Feedback_Store::get( 'tickets', $ticket['id'] );
		$this->made_files[] = $row['recording_file'];
		$this->assertMatchesRegularExpression( '/^rec-[0-9a-f]{32}\.json\.gz$/', $row['recording_file'] );
		$this->assertSame( strlen( $this->gz() ), (int) $row['recording_bytes'] );
		$this->assertSame( '', $row['screenshot_file'], 'the screenshot column is untouched' );
		$this->assertSame( $this->gz(), file_get_contents( Eh_Feedback_Files::path( $row['recording_file'] ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$this->assertRefused( 409, 'already_uploaded', $this->upload( $token, $this->gz(), 'application/gzip' ), 'one file per link' );
	}

	/**
	 * Screenshot and recording links are separate: neither can fill the other's place.
	 */
	public function test_links_are_kind_specific() {
		$uid = $this->user( 'subscriber' );
		wp_set_current_user( $uid );
		list( $data, $ticket ) = $this->ticket_announcing();
		$token                 = $this->token_of( $data['recording_upload']['url'] );
		$this->assertRefused( 415, 'unsupported_media_type', $this->upload( $token, $this->png(), 'image/png' ), 'a picture on a recording link' );

		$shot = Eh_Feedback_Rest::upload_token( $ticket['id'], 'image/png', 100000, $uid, time() + 60 );
		$this->assertRefused( 415, 'unsupported_media_type', $this->upload( $shot, $this->gz(), 'application/gzip' ), 'a recording on a screenshot link' );
		$this->assertRefused( 415, 'not_an_image', $this->upload( $shot, $this->gz(), 'image/png' ), 'gzip labelled as a picture' );

		$this->assertNull( Eh_Feedback_Rest::read_upload_token( Eh_Feedback_Rest::upload_token( $ticket['id'], 'image/png', 100, $uid, time() + 60, 'rec' ) ), 'recording link with a picture type' );
		$this->assertNull( Eh_Feedback_Rest::read_upload_token( Eh_Feedback_Rest::upload_token( $ticket['id'], 'application/gzip', 100, $uid, time() + 60 ) ), 'screenshot link with the gzip type' );
		$this->assertSame( 'rec', Eh_Feedback_Rest::read_upload_token( $token )['k'] );
		$this->assertSame( 'shot', Eh_Feedback_Rest::read_upload_token( $shot )['k'] );

		// Someone else, or a logged-out visitor, with the same link.
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 403, 'invalid_upload_link', $this->upload( $token, $this->gz(), 'application/gzip' ) );
		wp_set_current_user( 0 );
		$this->assertRefused( 403, 'invalid_upload_link', $this->upload( $token, $this->gz(), 'application/gzip' ) );
		wp_set_current_user( $uid );
		$expired = Eh_Feedback_Rest::upload_token( $ticket['id'], 'application/gzip', 100000, $uid, time() - 1, 'rec' );
		$this->assertRefused( 403, 'invalid_upload_link', $this->upload( $expired, $this->gz(), 'application/gzip' ) );
		$this->assertSame( '', $this->rec_file( $ticket['id'] ), 'nothing stored' );
	}

	/**
	 * The real contents decide: not gzip, gzip of something else, or JSON of another shape is refused.
	 */
	public function test_wrong_contents_are_refused() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		list( $data, $ticket ) = $this->ticket_announcing( 100000 );
		$token                 = $this->token_of( $data['recording_upload']['url'] );
		$events                = $this->events();

		$bad = array(
			'html'                => '<html><script>alert(1)</script></html>' . str_repeat( ' ', 40 ),
			'gzip of html'        => $this->gz( '<html><script>alert(1)</script></html>' ),
			'gzip of broken JSON' => $this->gz( '{"v":1,"events":[{"type":4' ),
			'other version'       => $this->gz(
				array(
					'v'      => 2,
					'events' => $events,
				)
			),
			'extra top-level key' => $this->gz(
				array(
					'v'      => 1,
					'events' => $events,
					'x'      => 1,
				)
			),
			'custom event kind'   => $this->gz(
				array(
					'v'      => 1,
					'events' => array_merge(
						$events,
						array(
							array(
								'type'      => 5,
								'data'      => array(),
								'timestamp' => 1700000002000,
							),
						)
					),
				)
			),
			'no Meta first'       => $this->gz(
				array(
					'v'      => 1,
					'events' => array_slice( $events, 1 ),
				)
			),
			'no full copy'        => $this->gz(
				array(
					'v'      => 1,
					'events' => array( $events[0], $events[2] ),
				)
			),
			'extra event field'   => $this->gz(
				array(
					'v'      => 1,
					'events' => array( $events[0], $events[1], array_merge( $events[2], array( 'html' => '<b>' ) ) ),
				)
			),
			'too long a span'     => $this->gz(
				array(
					'v'      => 1,
					'events' => array( $events[0], $events[1], array_merge( $events[2], array( 'timestamp' => 1700000000000 + 10 * MINUTE_IN_SECONDS * 1000 ) ) ),
				)
			),
		);
		foreach ( $bad as $what => $bytes ) {
			$this->assertFalse( Eh_Feedback_Recordings::check( $bytes ), $what );
			$this->assertRefused( 415, 'not_a_recording', $this->upload( $token, $bytes, 'application/gzip' ), $what );
		}
		$this->assertRefused( 415, 'unsupported_media_type', $this->upload( $token, $this->gz(), 'text/plain' ) );
		$this->assertRefused( 400, 'empty_upload', $this->upload( $token, '', 'application/gzip' ) );
		$this->assertSame( '', $this->rec_file( $ticket['id'] ), 'nothing stored' );

		$this->assertTrue( Eh_Feedback_Recordings::check( $this->gz() ), 'the real thing passes' );
	}

	/**
	 * Size: more than announced, or more than 2 MB, is refused; announcing more than 2 MB too.
	 */
	public function test_oversize_is_refused() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		list( $data ) = $this->ticket_announcing( 20 );
		$this->assertRefused( 413, 'too_large', $this->upload( $this->token_of( $data['recording_upload']['url'] ), $this->gz(), 'application/gzip' ) );

		$res = $this->post_ticket(
			$this->body(
				array(
					'recording' => array(
						'content_type' => 'application/gzip',
						'size'         => Eh_Feedback_Recordings::MAX_BYTES + 1,
					),
				)
			)
		);
		$this->assertRefused( 400, 'invalid_recording.size', $res );
		$res = $this->post_ticket(
			$this->body(
				array(
					'recording' => array(
						'content_type' => 'text/html',
						'size'         => 10,
					),
				)
			)
		);
		$this->assertRefused( 400, 'invalid_recording.content_type', $res );
		$this->assertFalse( Eh_Feedback_Recordings::check( "\x1f\x8b\x08" . str_repeat( 'x', Eh_Feedback_Recordings::MAX_BYTES ) ) );
	}

	/**
	 * Gzip bomb: a small file that would unpack into far more than 10 MB is refused without being
	 * unpacked in full.
	 */
	public function test_gzip_bomb_is_refused() {
		$json = '{"v":1,"events":[{"type":4,"data":{"x":"' . str_repeat( 'A', Eh_Feedback_Recordings::MAX_EXPANDED + 1024 ) . '"},"timestamp":1}]}';
		$bomb = (string) gzencode( $json, 9 );
		unset( $json );
		$this->assertLessThan( 100000, strlen( $bomb ), 'small on the wire' );
		$this->assertFalse( Eh_Feedback_Recordings::check( $bomb ) );

		wp_set_current_user( $this->user( 'subscriber' ) );
		list( $data ) = $this->ticket_announcing( strlen( $bomb ) );
		$this->assertRefused( 415, 'not_a_recording', $this->upload( $this->token_of( $data['recording_upload']['url'] ), $bomb, 'application/gzip' ) );
	}

	/**
	 * Who gets an upload link: recordings not off, and only people who may send feedback. The
	 * "only after a ?feedback=1 link" part is decided by the widget (the server can't see the link).
	 */
	public function test_link_only_when_recording_is_allowed() {
		$this->assertSame( Eh_Feedback_Recordings::MODE_LINK, Eh_Feedback_Recordings::mode(), 'default: only after a ?feedback=1 link' );
		wp_set_current_user( $this->user( 'subscriber' ) );
		list( $data ) = $this->ticket_announcing();
		$this->assertNotNull( $data['recording_upload'], 'link mode: the widget recorded, so it may upload' );

		$this->settings( array( 'recording_mode' => Eh_Feedback_Recordings::MODE_OFF ) );
		list( $data ) = $this->ticket_announcing();
		$this->assertNull( $data['recording_upload'], 'owner switched recordings off' );

		// Guests: only while guests may send.
		$this->settings( array( 'recording_mode' => Eh_Feedback_Recordings::MODE_LINK ) );
		wp_set_current_user( 0 );
		$this->assertFalse( Eh_Feedback_Recordings::may_record( 0 ), 'guests off' );
		$this->guests( true );
		$announce = array(
			'recording' => array(
				'content_type' => 'application/gzip',
				'size'         => 500,
			),
		);
		$res = $this->post_ticket( $this->guest_body( $announce ) );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertNotNull( $res->get_data()['recording_upload'] );
		$this->assertTrue( Eh_Feedback_Recordings::may_record( 0 ) );

		$this->settings( array( 'recording_mode' => Eh_Feedback_Recordings::MODE_OFF ) );
		$res = $this->post_ticket( $this->guest_body( $announce ) );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertNull( $res->get_data()['recording_upload'], 'off: never a link, even if a widget announces one' );

		$this->settings( array( 'recording_mode' => Eh_Feedback_Recordings::MODE_EVERYONE ) );
		$this->map_roles( array( 'subscriber' => Eh_Feedback_Roles::NONE ) );
		Eh_Feedback_Permissions::flush();
		$this->assertFalse( Eh_Feedback_Recordings::may_record( $this->user( 'subscriber' ) ), '"No access" never records' );
	}

	/**
	 * The widget is told where the recorder is, and in which mode, only when this person may record.
	 */
	public function test_widget_config_names_the_recorder_only_when_allowed() {
		$has_file = file_exists( plugin_dir_path( EH_FEEDBACK_FILE ) . Eh_Feedback_Recordings::RECORDER_FILE );
		$this->assertArrayNotHasKey( 'recorder', Eh_Feedback_Frontend::config(), 'logged out, guests off' );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$cfg = Eh_Feedback_Frontend::config();
		if ( $has_file ) {
			$this->assertSame( 'example.org', wp_parse_url( $cfg['recorder'], PHP_URL_HOST ) );
			$this->assertStringContainsString( 'assets/eh-recorder.js', $cfg['recorder'] );
			$this->assertSame( 'link', $cfg['record'], 'default: the widget records only after a ?feedback=1 link' );
			$this->settings( array( 'recording_mode' => Eh_Feedback_Recordings::MODE_EVERYONE ) );
			$this->assertSame( 'everyone', Eh_Feedback_Frontend::config()['record'] );
		} else {
			$this->assertArrayNotHasKey( 'recorder', $cfg, 'not built: no recorder' );
		}
		$this->settings( array( 'recording_mode' => Eh_Feedback_Recordings::MODE_OFF ) );
		$cfg = Eh_Feedback_Frontend::config();
		$this->assertArrayNotHasKey( 'recorder', $cfg, 'switched off' );
		$this->assertArrayNotHasKey( 'record', $cfg );
	}

	/**
	 * A ticket with a stored recording, made directly.
	 *
	 * @param int $reporter Reporter.
	 * @return array<string,mixed>
	 */
	private function ticket_with_recording( $reporter ) {
		$name               = Eh_Feedback_Files::store_recording( $this->gz() );
		$this->made_files[] = $name;
		return $this->ticket(
			array(
				'reporter_id'     => $reporter,
				'recording_file'  => $name,
				'recording_bytes' => strlen( $this->gz() ),
			)
		);
	}

	/**
	 * Read route: client A (own ticket) yes, client B no, team yes, logged out no, team-only ticket
	 * hidden from its reporter; "missing" and "not yours" look the same. Sent as a download.
	 */
	public function test_read_route_permissions() {
		$client_a = $this->user( 'subscriber' );
		$client_b = $this->user( 'subscriber' );
		$team     = $this->user( 'editor' );
		$ticket   = $this->ticket_with_recording( $client_a );

		wp_set_current_user( $client_a );
		$res = $this->get_rec( $ticket['id'] );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$h = $res->get_headers();
		$this->assertSame( 'application/gzip', $h['Content-Type'] );
		$this->assertSame( 'nosniff', $h['X-Content-Type-Options'] );
		$this->assertStringStartsWith( 'attachment;', $h['Content-Disposition'] );
		$this->assertStringContainsString( 'sandbox', $h['Content-Security-Policy'] );
		$this->assertStringContainsString( 'no-store', $h['Cache-Control'] );
		ob_start();
		$this->assertTrue( Eh_Feedback_Rest::serve_file( false, $res ) );
		$this->assertSame( $this->gz(), ob_get_clean() );

		wp_set_current_user( $client_b );
		$this->assertRefused( 404, 'not_found', $this->get_rec( $ticket['id'] ), 'client B' );
		$this->assertRefused( 404, 'not_found', $this->get_rec( wp_generate_uuid4() ), 'missing looks the same' );

		wp_set_current_user( $team );
		$this->assertSame( 200, $this->get_rec( $ticket['id'] )->get_status() );

		Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'visibility' => 'members' ) );
		wp_set_current_user( $client_a );
		$this->assertRefused( 404, 'not_found', $this->get_rec( $ticket['id'] ), 'team-only ticket' );

		wp_set_current_user( 0 );
		$this->assertRefused( 401, 'login_required', $this->get_rec( $ticket['id'] ) );
		wp_set_current_user( $team );
		$this->assertRefused( 403, 'rest_cookie_invalid_nonce', $this->get_rec( $ticket['id'], array( 'X-WP-Nonce' => '' ) ) );
	}

	/**
	 * Each column only serves its own kind of file, and tampered names never reach other files.
	 */
	public function test_columns_serve_only_their_own_kind() {
		$team = $this->user( 'editor' );
		wp_set_current_user( $team );
		$shot               = Eh_Feedback_Files::store( $this->png(), 'image/png' );
		$this->made_files[] = $shot;
		$rec                = Eh_Feedback_Files::store_recording( $this->gz() );
		$this->made_files[] = $rec;
		$ticket             = $this->ticket(
			array(
				'reporter_id'     => $team,
				'screenshot_file' => $rec,
				'recording_file'  => $shot,
			)
		);
		$this->assertRefused( 404, 'not_found', $this->get_rec( $ticket['id'] ), 'a picture in the recording column' );
		$this->assertRefused( 404, 'not_found', $this->request( 'GET', '/eh-feedback/v1/tickets/' . $ticket['id'] . '/screenshot', null, array( 'Origin' => '' ) ), 'a recording in the screenshot column' );
		foreach ( array( '../../../wp-config.php', 'rec-' . str_repeat( 'a', 32 ) . '.json.gz/../../x', 'rec-' . str_repeat( 'a', 32 ) . '.php', 'rec-' . str_repeat( 'a', 32 ) . '.json.gz' ) as $name ) {
			Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'recording_file' => $name ) );
			$this->assertRefused( 404, 'not_found', $this->get_rec( $ticket['id'] ), $name );
		}
	}

	/**
	 * The player page: no data, a strict policy that sandboxes it even when opened on its own,
	 * only our player file may run, nothing may be fetched. Logged-in board users only.
	 */
	public function test_player_page() {
		wp_set_current_user( 0 );
		$this->assertRefused( 401, 'login_required', $this->request( 'GET', '/eh-feedback/v1/player', null, array( 'Origin' => '' ) ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$res = $this->request( 'GET', '/eh-feedback/v1/player', null, array( 'Origin' => '' ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$h   = $res->get_headers();
		$csp = $h['Content-Security-Policy'];
		$this->assertSame( 'text/html; charset=utf-8', $h['Content-Type'] );
		$this->assertStringEndsWith( 'sandbox allow-scripts', $csp );
		$this->assertStringNotContainsString( 'allow-same-origin', $csp );
		foreach ( array( "default-src 'none'", "connect-src 'none'", "frame-src 'none'", "worker-src 'none'", "object-src 'none'", "base-uri 'none'", "form-action 'none'", 'frame-ancestors http://example.org' ) as $part ) {
			$this->assertStringContainsString( $part, $csp, $part );
		}
		$this->assertMatchesRegularExpression( '#script-src https?://[^ ;]+/assets/eh-player\.js;#', $csp );
		$this->assertStringNotContainsString( 'unsafe-eval', $csp );
		$this->assertSame( 1, preg_match( '#img-src ([^;]+);#', $csp, $m ) );
		$paths = Eh_Feedback_Recordings::media_paths();
		$this->assertContains( (string) wp_parse_url( content_url( '/' ), PHP_URL_PATH ), $paths );
		$this->assertContains( '/wp-includes/', $paths );
		$sources = explode( ' ', $m[1] );
		$this->assertSame( array( 'data:', 'blob:' ), array_slice( $sources, 0, 2 ) );
		foreach ( array_slice( $sources, 2 ) as $src ) {
			$this->assertMatchesRegularExpression( '#^http://example\.org/[A-Za-z0-9._~/%-]*/$#', $src, 'only folders of this site' );
		}
		$this->assertNotContains( 'http://example.org', $sources, 'never the whole site' );
		$this->assertStringNotContainsString( 'wp-admin', $csp );

		ob_start();
		$this->assertTrue( Eh_Feedback_Rest::serve_file( false, $res ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div id="eh-player"></div>', $html );
		$this->assertSame( 1, substr_count( $html, '<script' ), 'one script: our player file' );
		$this->assertMatchesRegularExpression( '#<script src="[^"]+/assets/eh-player\.js\?ver=[^"]+"></script>#', $html );
		$this->assertStringContainsString( 'data-origins="[&quot;http:\/\/example.org&quot;]"', $html );
		$this->assertStringContainsString( 'data-paths="[&quot;', $html );
	}

	/**
	 * Deleting a ticket deletes its recording file too.
	 */
	public function test_delete_ticket_removes_the_recording() {
		$team   = $this->user( 'editor' );
		$ticket = $this->ticket_with_recording( $team );
		$name   = $ticket['recording_file'];
		$this->assertNotSame( '', Eh_Feedback_Files::path( $name ) );
		wp_set_current_user( $team );
		$res = $this->request( 'POST', '/eh-feedback/v1/tickets/' . $ticket['id'] . '/delete', '{}', array( 'Content-Type' => 'application/json' ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertNull( Eh_Feedback_Store::get( 'tickets', $ticket['id'] ) );
		$this->assertSame( '', Eh_Feedback_Files::path( $name ), 'the recording file is gone' );
	}

	/**
	 * "Delete recordings older than N months": off by default; removes old files only, keeps the
	 * tickets; runs when a team member opens the board (the archive-done call).
	 */
	public function test_delete_old_recordings() {
		global $wpdb;
		$team = $this->user( 'editor' );
		$old  = $this->ticket_with_recording( $team );
		$new  = $this->ticket_with_recording( $team );
		$wpdb->update( Eh_Feedback_Schema::table( 'tickets' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ) ), array( 'id' => $old['id'] ) );

		$this->assertSame( 0, Eh_Feedback_Settings::get( 'recording_months' ), 'off by default' );
		$this->assertSame( 0, Eh_Feedback_Recordings::cleanup_old() );
		$this->assertNotSame( '', Eh_Feedback_Files::path( $old['recording_file'] ) );

		$this->settings( array( 'recording_months' => 2 ) );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 403, 'no_permission', $this->request( 'POST', '/eh-feedback/v1/archive-done', '{}', array( 'Content-Type' => 'application/json' ) ), 'clients do not run it' );
		$this->assertNotSame( '', Eh_Feedback_Files::path( $old['recording_file'] ) );

		wp_set_current_user( $team );
		$res = $this->request( 'POST', '/eh-feedback/v1/archive-done', '{}', array( 'Content-Type' => 'application/json' ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( '', Eh_Feedback_Files::path( $old['recording_file'] ), 'old file gone' );
		$row = Eh_Feedback_Store::get( 'tickets', $old['id'] );
		$this->assertNotNull( $row, 'the ticket stays' );
		$this->assertSame( array( '', 0 ), array( $row['recording_file'], (int) $row['recording_bytes'] ) );
		$this->assertNotSame( '', Eh_Feedback_Files::path( $new['recording_file'] ), 'newer recording kept' );
		$this->assertSame( 0, Eh_Feedback_Recordings::cleanup_old(), 'nothing left to do' );
	}

	/**
	 * Settings: on by default (also for sites updated from 0.6.0), months cleaned.
	 */
	public function test_settings() {
		$this->assertSame( 'link', Eh_Feedback_Settings::sanitize( array() )['recording_mode'], 'default' );
		foreach ( array( 'off', 'link', 'everyone' ) as $mode ) {
			$this->assertSame( $mode, Eh_Feedback_Settings::sanitize( array( 'recording_mode' => $mode ) )['recording_mode'] );
		}
		$this->assertSame( 'link', Eh_Feedback_Settings::sanitize( array( 'recording_mode' => 'always' ) )['recording_mode'], 'unknown value' );
		$this->assertSame( 'off', Eh_Feedback_Settings::sanitize( array( 'recording_enabled' => '0' ) )['recording_mode'], 'old on/off switch saved as off' );
		$this->assertSame( 'link', Eh_Feedback_Settings::sanitize( array( 'recording_enabled' => '1' ) )['recording_mode'] );
		foreach ( array(
			'3'    => 3,
			' 12 ' => 12,
			'120'  => 120,
			'121'  => 0,
			'0'    => 0,
			''     => 0,
			'-1'   => 0,
			'2.5'  => 0,
			'abc'  => 0,
		) as $in => $out ) {
			$this->assertSame( $out, Eh_Feedback_Settings::sanitize( array( 'recording_months' => (string) $in ) )['recording_months'], (string) $in );
		}
	}

	/**
	 * Disk use counts our files by kind, and nothing else in the folder.
	 */
	public function test_disk_use() {
		$before             = Eh_Feedback_Files::usage();
		$this->made_files[] = Eh_Feedback_Files::store_recording( $this->gz() );
		$this->made_files[] = Eh_Feedback_Files::store( $this->png(), 'image/png' );
		$after              = Eh_Feedback_Files::usage();
		$this->assertSame( $before['recordings'] + 1, $after['recordings'] );
		$this->assertSame( $before['recording_bytes'] + strlen( $this->gz() ), $after['recording_bytes'] );
		$this->assertSame( $before['shots'] + 1, $after['shots'] );
		$this->assertSame( Eh_Feedback_Files::RECORDING_TYPE, Eh_Feedback_Files::type_of( 'rec-' . str_repeat( 'a', 32 ) . '.json.gz' ) );
	}
}
