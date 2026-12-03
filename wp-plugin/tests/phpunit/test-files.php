<?php
/**
 * W2: screenshot upload, the private folder, the protected file route, the "reachable from
 * outside?" check.
 *
 * @package EhFeedback
 */

/**
 * File tests.
 */
class Test_Files extends Eh_Rest_Test_Case {

	/**
	 * Creates a ticket that announces a PNG screenshot; returns array( ticket row, upload token ).
	 *
	 * @param int $size Announced size.
	 * @return array{0:array<string,mixed>,1:string}
	 */
	private function ticket_with_upload( $size = 0 ) {
		$body                              = $this->body(
			array(
				'screenshot' => array(
					'content_type' => 'image/png',
					'size'         => $size > 0 ? $size : strlen( $this->png() ),
				),
			)
		);
		$body['capture']['capture_status'] = 'ok';
		$res                               = $this->post_ticket( $body );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$data = $res->get_data();
		$this->assertSame( 'POST', $data['upload']['method'] );
		$this->assertSame( array( 'Content-Type' => 'image/png' ), $data['upload']['headers'] );
		$this->assertSame( 0, strpos( $data['upload']['url'], self::ORIGIN ), 'upload goes to this site' );
		return array( $this->ticket_by_number( $data['number'] ), $this->token_of( $data['upload']['url'] ) );
	}

	/**
	 * Upload: real image accepted once, stored under a random name in the private folder.
	 */
	public function test_upload_happy_path_and_only_once() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		list( $ticket, $token ) = $this->ticket_with_upload();
		$res                    = $this->upload( $token, $this->png() );
		$this->assertSame( 204, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$name                   = Eh_Feedback_Store::get( 'tickets', $ticket['id'] )['screenshot_file'];
		$this->made_files[]     = $name;
		$this->assertMatchesRegularExpression( Eh_Feedback_Files::NAME_PATTERN, $name );
		$this->assertSame( $this->png(), file_get_contents( Eh_Feedback_Files::path( $name ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( 0, strpos( Eh_Feedback_Files::path( $name ), realpath( Eh_Feedback_Files::dir() ) ) );

		$this->assertRefused( 409, 'already_uploaded', $this->upload( $token, $this->png() ) );
	}

	/**
	 * Guests can upload with their link (no login), within limits.
	 */
	public function test_guest_upload() {
		$this->guests( true );
		$body                              = $this->guest_body(
			array(
				'screenshot' => array(
					'content_type' => 'image/png',
					'size'         => strlen( $this->png() ),
				),
			)
		);
		$body['capture']['capture_status'] = 'ok';
		$data                              = $this->post_ticket( $body )->get_data();
		$this->assertSame( 204, $this->upload( $this->token_of( $data['upload']['url'] ), $this->png() )->get_status() );
		$this->made_files[] = $this->ticket_by_number( $data['number'] )['screenshot_file'];
	}

	/**
	 * File type spoofing: the bytes decide, not the label.
	 */
	public function test_file_type_spoofing_is_refused() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		list( $ticket, $token ) = $this->ticket_with_upload( 5000 );
		$html                   = '<html><script>alert(1)</script></html>' . str_repeat( ' ', 20 );
		$this->assertRefused( 415, 'not_an_image', $this->upload( $token, $html ) );
		$this->assertRefused( 415, 'not_an_image', $this->upload( $token, "\x89PNG\r\n\x1a\n" . str_repeat( 'x', 100 ) ), 'PNG signature but not an image' );
		$this->assertRefused( 415, 'unsupported_media_type', $this->upload( $token, $this->png(), 'image/webp' ), 'type differs from the announced one' );
		$this->assertRefused( 415, 'unsupported_media_type', $this->upload( $token, $this->png(), 'text/html' ) );
		$this->assertRefused( 400, 'empty_upload', $this->upload( $token, '' ) );
		$this->assertSame( '', Eh_Feedback_Store::get( 'tickets', $ticket['id'] )['screenshot_file'], 'nothing stored' );

		$this->assertSame( 'image/png', Eh_Feedback_Files::sniff( $this->png() ) );
		$this->assertSame( '', Eh_Feedback_Files::sniff( 'GIF89a' . str_repeat( "\0", 20 ) ) );
		$this->assertSame( '', Eh_Feedback_Files::sniff( "RIFF\0\0\0\0WEBPnot-really" ) );
	}

	/**
	 * Size: more than announced, or more than 2 MB, is refused.
	 */
	public function test_oversize_upload_is_refused() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		list( , $token ) = $this->ticket_with_upload( 10 ); // Announced 10 bytes, the PNG is bigger.
		$this->assertRefused( 413, 'too_large', $this->upload( $token, $this->png() ) );
	}

	/**
	 * Tampered, expired, other person's and other site's upload links are refused.
	 */
	public function test_upload_link_checks() {
		$uid = $this->user( 'subscriber' );
		wp_set_current_user( $uid );
		list( $ticket, $token ) = $this->ticket_with_upload();

		$tampered = substr( $token, 0, -1 ) . ( '0' === substr( $token, -1 ) ? '1' : '0' );
		$this->assertRefused( 403, 'invalid_upload_link', $this->upload( $tampered, $this->png() ) );

		$expired = Eh_Feedback_Rest::upload_token( $ticket['id'], 'image/png', 100, $uid, time() - 1 );
		$this->assertRefused( 403, 'invalid_upload_link', $this->upload( $expired, $this->png() ) );

		$this->assertRefused( 403, 'origin_not_allowed', $this->upload( $token, $this->png(), 'image/png', array( 'Origin' => 'https://evil.example' ) ) );

		wp_set_current_user( $this->user( 'subscriber' ) ); // Someone else with the same link.
		$this->assertRefused( 403, 'invalid_upload_link', $this->upload( $token, $this->png() ) );
		wp_set_current_user( 0 ); // A logged-out visitor with a logged-in person's link.
		$this->assertRefused( 403, 'invalid_upload_link', $this->upload( $token, $this->png() ) );
		wp_set_current_user( $uid );
		$this->assertRefused( 403, 'rest_cookie_invalid_nonce', $this->upload( $token, $this->png(), 'image/png', array( 'X-WP-Nonce' => 'abcdef0123' ) ) );

		$this->assertSame( '', Eh_Feedback_Store::get( 'tickets', $ticket['id'] )['screenshot_file'] );
	}

	/**
	 * A ticket with a stored screenshot, made directly (not through the widget).
	 *
	 * @param int $reporter Reporter user ID.
	 * @return array<string,mixed>
	 */
	private function ticket_with_file( $reporter ) {
		$name               = Eh_Feedback_Files::store( $this->png(), 'image/png' );
		$this->made_files[] = $name;
		return $this->ticket(
			array(
				'reporter_id'     => $reporter,
				'screenshot_file' => $name,
			)
		);
	}

	/**
	 * GET the screenshot route.
	 *
	 * @param string               $id      Ticket ID.
	 * @param array<string,string> $headers Headers.
	 * @return WP_REST_Response
	 */
	private function get_file( $id, array $headers = array() ) {
		return $this->request( 'GET', '/eh-feedback/v1/tickets/' . $id . '/screenshot', null, array_merge( array( 'Origin' => '' ), $headers ) );
	}

	/**
	 * Only people who may see the ticket get the file: client A yes, client B no, team yes,
	 * logged out no; "not yours" and "missing" look the same.
	 */
	public function test_file_route_permissions() {
		$client_a = $this->user( 'subscriber' );
		$client_b = $this->user( 'subscriber' );
		$team     = $this->user( 'editor' );
		$ticket   = $this->ticket_with_file( $client_a );

		wp_set_current_user( $client_a );
		$res = $this->get_file( $ticket['id'] );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertInstanceOf( 'Eh_Feedback_File_Response', $res );
		$h = $res->get_headers();
		$this->assertSame( 'image/png', $h['Content-Type'] );
		$this->assertSame( 'nosniff', $h['X-Content-Type-Options'] );
		$this->assertStringContainsString( 'no-store', $h['Cache-Control'] );
		$this->assertStringContainsString( 'sandbox', $h['Content-Security-Policy'] );
		$this->assertMatchesRegularExpression( '/^inline; filename="ticket-[0-9]+\.png"$/', $h['Content-Disposition'] );

		// The bytes are sent instead of JSON.
		ob_start();
		$served = Eh_Feedback_Rest::serve_file( false, $res );
		$out    = ob_get_clean();
		$this->assertTrue( $served );
		$this->assertSame( $this->png(), $out );
		$this->assertFalse( Eh_Feedback_Rest::serve_file( false, new WP_REST_Response( array( 'a' => 1 ) ) ), 'other answers untouched' );

		wp_set_current_user( $client_b );
		$this->assertRefused( 404, 'not_found', $this->get_file( $ticket['id'] ) );
		$this->assertRefused( 404, 'not_found', $this->get_file( wp_generate_uuid4() ), 'missing looks the same' );

		$this->set_client_visibility( 'all_clients' );
		$this->assertSame( 200, $this->get_file( $ticket['id'] )->get_status(), 'all clients see all client tickets' );
		$this->set_client_visibility( 'own' );

		wp_set_current_user( $team );
		$this->assertSame( 200, $this->get_file( $ticket['id'] )->get_status() );

		Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'visibility' => 'members' ) );
		wp_set_current_user( $client_a );
		$this->assertRefused( 404, 'not_found', $this->get_file( $ticket['id'] ), 'team-only ticket hidden from its own reporter' );

		wp_set_current_user( 0 );
		$this->assertRefused( 401, 'login_required', $this->get_file( $ticket['id'] ) );

		wp_set_current_user( $team );
		$this->assertRefused( 403, 'rest_cookie_invalid_nonce', $this->get_file( $ticket['id'], array( 'X-WP-Nonce' => '' ) ) );
	}

	/**
	 * A tampered file name in the database never reaches another file (path traversal).
	 */
	public function test_path_traversal_is_refused() {
		$team   = $this->user( 'editor' );
		$ticket = $this->ticket_with_file( $team );
		wp_set_current_user( $team );
		$bad = array(
			'../../../wp-config.php',
			'shot-' . str_repeat( 'a', 32 ) . '.png/../../../wp-config.php',
			'..\\..\\wp-config.php',
			'/etc/passwd',
			'shot-' . str_repeat( 'a', 32 ) . '.php',
			'shot-' . str_repeat( 'a', 32 ) . '.png', // Right shape, no such file.
			'.htaccess',
			'index.php',
		);
		foreach ( $bad as $name ) {
			Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'screenshot_file' => $name ) );
			$this->assertRefused( 404, 'not_found', $this->get_file( $ticket['id'] ), $name );
			$this->assertSame( '', Eh_Feedback_Files::path( $name ), $name );
		}
		$this->assertSame( 404, $this->get_file( '../../../../etc/passwd' )->get_status(), 'route refuses odd IDs' );
	}

	/**
	 * The folder is made with its guard files; a folder that is a link is refused.
	 */
	public function test_private_folder_guards() {
		$this->assertTrue( Eh_Feedback_Files::ensure_dir() );
		$dir = Eh_Feedback_Files::dir();
		$this->assertStringEndsWith( '/eh-feedback', str_replace( '\\', '/', $dir ) );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $dir . '/.htaccess' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Deny from all', (string) file_get_contents( $dir . '/.htaccess' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertFileExists( $dir . '/index.php' );
		$this->assertFileExists( $dir . '/web.config' );

		$names = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$names[] = Eh_Feedback_Files::store( $this->png(), 'image/png' );
		}
		$this->made_files = array_merge( $this->made_files, $names );
		$this->assertCount( 3, array_unique( $names ), 'random names' );
	}

	/**
	 * A fake answer for pre_http_request.
	 *
	 * @param int    $code     Status.
	 * @param string $body     Body.
	 * @param string $location Location header.
	 * @return array<string,mixed>
	 */
	private static function answer( $code, $body = '', $location = '' ) {
		return array(
			'headers'  => '' === $location ? array() : array( 'location' => $location ),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Only a clear refusal counts as private; anything else (redirects off-site, server errors,
	 * firewall challenges, other pages) is "unknown", never a green "private".
	 */
	public function test_reachability_statuses() {
		$code = 0;
		$fake = static function () use ( &$code ) {
			return self::answer( $code, 'some page' );
		};
		add_filter( 'pre_http_request', $fake, 10, 3 );
		foreach ( array( 401, 403, 404, 410 ) as $c ) {
			$code = $c;
			$this->assertSame( 'protected', Eh_Feedback_Files::check_reachable()['status'], (string) $c );
		}
		foreach ( array( 200, 204, 301, 302, 400, 429, 500, 502, 503 ) as $c ) {
			$code = $c;
			$this->assertSame( 'unknown', Eh_Feedback_Files::check_reachable()['status'], (string) $c );
		}
		remove_filter( 'pre_http_request', $fake, 10 );
	}

	/**
	 * Redirects are followed by hand, only on this site's own host (http -> https here exposes the
	 * file; a redirect to another host is never requested).
	 */
	public function test_reachability_follows_same_host_redirects_only() {
		$asked = array();
		$to    = '';
		$fake  = static function ( $pre, $args, $url ) use ( &$asked, &$to ) {
			$asked[] = $url;
			if ( 0 !== strpos( $url, 'https://' ) ) {
				return self::answer( 301, '', '' === $to ? str_replace( 'http://', 'https://', $url ) : $to );
			}
			$body = (string) file_get_contents( Eh_Feedback_Files::dir() . '/' . basename( wp_parse_url( $url, PHP_URL_PATH ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return self::answer( 200, $body );
		};
		add_filter( 'pre_http_request', $fake, 10, 3 );

		$this->assertSame( 'exposed', Eh_Feedback_Files::check_reachable()['status'], 'http -> https on the same host' );
		$this->assertCount( 2, $asked );
		$this->assertSame( 0, strpos( $asked[1], 'https://example.org/' ) );

		$asked = array();
		$to    = 'https://evil.example/steal';
		$this->assertSame( 'unknown', Eh_Feedback_Files::check_reachable()['status'], 'redirect to another host' );
		$this->assertCount( 1, $asked, 'the other host is never asked' );

		remove_filter( 'pre_http_request', $fake, 10 );
	}

	/**
	 * The "reachable from outside?" check: asks only this site; reads the answer correctly; makes
	 * no request when uploads live on another host.
	 */
	public function test_reachability_check() {
		$asked = array();
		$serve = null;
		$fake  = static function ( $pre, $args, $url ) use ( &$asked, &$serve ) {
			$asked[] = $url;
			return $serve( $url );
		};
		add_filter( 'pre_http_request', $fake, 10, 3 );

		// The server hands out the file: exposed.
		$serve = static function ( $url ) {
			$body = (string) file_get_contents( Eh_Feedback_Files::dir() . '/' . basename( wp_parse_url( $url, PHP_URL_PATH ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			);
		};
		$this->assertSame( 'exposed', Eh_Feedback_Files::check_reachable()['status'] );
		$this->assertSame( 'example.org', wp_parse_url( $asked[0], PHP_URL_HOST ) );
		$this->assertStringContainsString( '/eh-feedback/probe-', $asked[0] );
		$this->assertSame( array(), glob( Eh_Feedback_Files::dir() . '/probe-*' ), 'test file removed' );

		// The server refuses: protected.
		$serve = static function () {
			return array(
				'headers'  => array(),
				'body'     => 'Forbidden',
				'response' => array(
					'code'    => 403,
					'message' => 'Forbidden',
				),
				'cookies'  => array(),
			);
		};
		$this->assertSame( 'protected', Eh_Feedback_Files::check_reachable()['status'] );
		$this->assertSame( 'protected', Eh_Feedback_Files::last_check()['status'] );

		// The site can't reach itself: unknown.
		$serve = static function () {
			return new WP_Error( 'http_request_failed', 'no loopback' );
		};
		$this->assertSame( 'unknown', Eh_Feedback_Files::check_reachable()['status'] );

		// Uploads on another host (a CDN): no request at all.
		$count = count( $asked );
		$cdn   = static function ( $u ) {
			$u['baseurl'] = 'https://cdn.example.net/uploads';
			return $u;
		};
		add_filter( 'upload_dir', $cdn );
		$this->assertSame( 'unknown', Eh_Feedback_Files::check_reachable()['status'] );
		remove_filter( 'upload_dir', $cdn );
		$this->assertCount( $count, $asked, 'nothing asked of another host' );

		remove_filter( 'pre_http_request', $fake, 10 );
	}
}
