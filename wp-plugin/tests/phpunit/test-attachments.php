<?php
/**
 * Attachments (0.13.0): upload checks (real type, size, allowlist), who may see a file (pending:
 * only its uploader; a team-only comment's files: team only; other clients: 404), claiming files
 * when posting, deleting, "New ticket from this" copies, and clean-up with the ticket.
 *
 * @package EhFeedback
 */

/**
 * Attachment tests.
 */
class Test_Eh_Attachments extends Eh_Rest_Test_Case {

	const NS = '/eh-feedback/v1';

	/**
	 * Uploads bytes to a ticket as the current user.
	 *
	 * @param array<string,mixed> $ticket Ticket.
	 * @param string              $bytes  Bytes.
	 * @param string              $type   Content-Type.
	 * @param string              $name   File name.
	 * @param array<string,string> $headers Extra headers.
	 * @return WP_REST_Response
	 */
	private function upload_file( $ticket, $bytes, $type = 'image/png', $name = 'shot.png', array $headers = array() ) {
		$req      = new WP_REST_Request( 'POST', self::NS . '/tickets/' . $ticket['id'] . '/attachments' );
		$defaults = array(
			'Origin'       => self::ORIGIN,
			'Content-Type' => $type,
			'X-WP-Nonce'   => wp_create_nonce( 'wp_rest' ),
		);
		foreach ( array_merge( $defaults, $headers ) as $k => $v ) {
			if ( '' !== $v ) {
				$req->set_header( $k, $v );
			}
		}
		$req->set_query_params( array( 'name' => $name ) );
		$req->set_body( $bytes );
		$res = rest_get_server()->dispatch( $req );
		if ( 201 === $res->get_status() ) {
			$row                = Eh_Feedback_Store::get( 'attachments', $res->get_data()['id'] );
			$this->made_files[] = $row['file'];
		}
		return $res;
	}

	/**
	 * Uploads and returns the new attachment ID (asserting success).
	 *
	 * @param array<string,mixed> $ticket Ticket.
	 * @param string              $bytes  Bytes (default a PNG).
	 * @param string              $type   Type.
	 * @return string
	 */
	private function uploaded( $ticket, $bytes = null, $type = 'image/png' ) {
		$res = $this->upload_file( $ticket, null === $bytes ? $this->png() : $bytes, $type );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		return $res->get_data()['id'];
	}

	/**
	 * GET a file as the current user.
	 *
	 * @param array<string,mixed> $ticket   Ticket.
	 * @param string              $aid      Attachment ID.
	 * @param bool                $download Ask for a download.
	 * @return WP_REST_Response
	 */
	private function fetch( $ticket, $aid, $download = false ) {
		$req = new WP_REST_Request( 'GET', self::NS . '/tickets/' . $ticket['id'] . '/attachments/' . $aid );
		$req->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		if ( $download ) {
			$req->set_query_params( array( 'download' => '1' ) );
		}
		return rest_get_server()->dispatch( $req );
	}

	/**
	 * POST JSON.
	 *
	 * @param string $route Route after the namespace.
	 * @param mixed  $data  Data.
	 * @return WP_REST_Response
	 */
	private function post( $route, $data ) {
		return $this->request( 'POST', self::NS . $route, (string) wp_json_encode( $data ), array( 'Content-Type' => 'application/json' ) );
	}

	/**
	 * Posts a comment with files.
	 *
	 * @param array<string,mixed> $ticket     Ticket.
	 * @param string[]            $ids        Attachment IDs.
	 * @param string              $visibility Visibility.
	 * @return WP_REST_Response
	 */
	private function comment_with( $ticket, $ids, $visibility = 'client' ) {
		return $this->post(
			'/tickets/' . $ticket['id'] . '/comments/add',
			array(
				'body'        => 'See the file ![shot](eh-att:' . ( $ids ? $ids[0] : '' ) . ')',
				'format'      => 'md',
				'visibility'  => $visibility,
				'attachments' => $ids,
			)
		);
	}

	/**
	 * A client, a ticket they reported, and a team member.
	 *
	 * @return array{0:int,1:array<string,mixed>,2:int}
	 */
	private function setup_people() {
		$client = $this->user( 'subscriber' );
		$team   = $this->user( 'editor' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		return array( $client, $ticket, $team );
	}

	/**
	 * Upload, pending (only the uploader sees it), post, then everyone who sees the comment sees it.
	 */
	public function test_upload_claim_and_view() {
		list( $client, $ticket, $team ) = $this->setup_people();
		wp_set_current_user( $client );
		$res = $this->upload_file( $ticket, $this->png(), 'image/png', '../../evil<name>.php' );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$att = $res->get_data();
		$this->assertTrue( $att['image'] );
		$this->assertSame( 'image/png', $att['type'] );
		$this->assertSame( 'evil-name-.png', $att['name'], 'no folders, no odd characters, real extension' );
		$this->assertArrayNotHasKey( 'file', $att, 'the stored name never leaves the server' );
		$row = Eh_Feedback_Store::get( 'attachments', $att['id'] );
		$this->assertMatchesRegularExpression( '/^att-[0-9a-f]{32}\.png$/', $row['file'] );
		$this->assertMatchesRegularExpression( Eh_Feedback_Files::NAME_PATTERN, $row['file'] );

		// Pending: the uploader can see it (the editor shows it), nobody else, not even the team.
		$this->assertSame( 200, $this->fetch( $ticket, $att['id'] )->get_status() );
		wp_set_current_user( $team );
		$this->assertRefused( 404, 'not_found', $this->fetch( $ticket, $att['id'] ) );

		wp_set_current_user( $client );
		$res = $this->comment_with( $ticket, array( $att['id'] ) );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( $att['id'], $res->get_data()['attachments'][0]['id'] );

		wp_set_current_user( $team );
		$file = $this->fetch( $ticket, $att['id'] );
		$this->assertSame( 200, $file->get_status() );
		$this->assertInstanceOf( 'Eh_Feedback_File_Response', $file );
		$h = $file->get_headers();
		$this->assertSame( 'image/png', $h['Content-Type'] );
		$this->assertSame( 'nosniff', $h['X-Content-Type-Options'] );
		$this->assertStringStartsWith( 'inline;', $h['Content-Disposition'] );
		$this->assertStringContainsString( 'sandbox', $h['Content-Security-Policy'] );
		$this->assertStringStartsWith( 'attachment;', $this->fetch( $ticket, $att['id'], true )->get_headers()['Content-Disposition'] );

		$list = $this->request( 'GET', self::NS . '/tickets/' . $ticket['id'] . '/comments' )->get_data();
		$this->assertSame( $att['id'], $list[0]['attachments'][0]['id'] );
	}

	/**
	 * A team-only comment's files are team only: the client gets 404 and never sees them listed.
	 */
	public function test_team_only_comment_files_are_team_only() {
		list( $client, $ticket, $team ) = $this->setup_people();
		wp_set_current_user( $team );
		$aid = $this->uploaded( $ticket, "secret notes\n", 'text/plain' );
		$this->assertSame( 201, $this->comment_with( $ticket, array( $aid ), 'members' )->get_status() );
		$this->assertSame( 200, $this->fetch( $ticket, $aid )->get_status() );

		wp_set_current_user( $client );
		$this->assertRefused( 404, 'not_found', $this->fetch( $ticket, $aid ) );
		$this->assertRefused( 404, 'not_found', $this->fetch( $ticket, $aid, true ) );
		$this->assertSame( array(), $this->request( 'GET', self::NS . '/tickets/' . $ticket['id'] . '/comments' )->get_data() );
		$this->assertSame( array(), $this->request( 'GET', self::NS . '/tickets/' . $ticket['id'] )->get_data()['attachments'] );
		// Nor can the client remove it.
		$this->assertRefused( 404, 'not_found', $this->post( '/tickets/' . $ticket['id'] . '/attachments/' . $aid . '/delete', array() ) );

		// Plain text is only ever a download.
		wp_set_current_user( $team );
		$h = $this->fetch( $ticket, $aid )->get_headers();
		$this->assertSame( 'text/plain; charset=utf-8', $h['Content-Type'] );
		$this->assertStringStartsWith( 'attachment;', $h['Content-Disposition'] );
	}

	/**
	 * Another client gets 404 for files on a ticket they cannot see, and the file must belong to
	 * the ticket in the address.
	 */
	public function test_other_client_and_wrong_ticket_get_404() {
		list( $client, $ticket, $team ) = $this->setup_people();
		wp_set_current_user( $client );
		$aid = $this->uploaded( $ticket );
		$this->assertSame(
			200,
			$this->post(
				'/tickets/' . $ticket['id'] . '/text',
				array(
					'body'        => 'With a picture ![x](eh-att:' . $aid . ')',
					'format'      => 'md',
					'attachments' => array( $aid ),
				)
			)->get_status()
		);
		$this->assertSame( $aid, $this->request( 'GET', self::NS . '/tickets/' . $ticket['id'] )->get_data()['attachments'][0]['id'] );

		$other = $this->user( 'subscriber' );
		wp_set_current_user( $other );
		$this->assertRefused( 404, 'not_found', $this->fetch( $ticket, $aid ) );

		// Their own ticket in the address does not unlock someone else's file.
		$mine = $this->ticket( array( 'reporter_id' => $other ) );
		$this->assertRefused( 404, 'not_found', $this->fetch( $mine, $aid ) );

		// Logged out, or no nonce: refused.
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->fetch( $ticket, $aid )->get_status() );
		wp_set_current_user( $team );
		$req = new WP_REST_Request( 'GET', self::NS . '/tickets/' . $ticket['id'] . '/attachments/' . $aid );
		$this->assertRefused( 403, 'rest_cookie_invalid_nonce', rest_get_server()->dispatch( $req ) );
		$this->assertSame( 200, $this->fetch( $ticket, $aid )->get_status() );
	}

	/**
	 * Wrong types, spoofed labels, empty and oversized files are refused; nothing is stored.
	 */
	public function test_bad_types_and_sizes_are_refused() {
		list( $client, $ticket ) = $this->setup_people();
		wp_set_current_user( $client );
		$before = count( (array) scandir( Eh_Feedback_Files::dir() ) );

		$this->assertRefused( 415, 'file_type_not_allowed', $this->upload_file( $ticket, 'hello', 'image/png' ), 'text pretending to be a picture' );
		$this->assertRefused( 415, 'file_type_not_allowed', $this->upload_file( $ticket, $this->png(), 'application/pdf' ), 'label must match the bytes' );
		$this->assertRefused( 415, 'file_type_not_allowed', $this->upload_file( $ticket, '<svg onload="alert(1)"/>', 'image/svg+xml', 'x.svg' ), 'SVG is not allowed' );
		$this->assertRefused( 415, 'file_type_not_allowed', $this->upload_file( $ticket, "MZ\x90\x00\x03", 'application/octet-stream', 'x.exe' ) );
		$this->assertRefused( 415, 'file_type_not_allowed', $this->upload_file( $ticket, "MZ\x90\x00\x03binary", 'text/plain', 'x.txt' ), 'binary is not text' );
		$this->assertRefused( 400, 'empty_upload', $this->upload_file( $ticket, '', 'text/plain' ) );
		$this->assertRefused( 413, 'file_too_large', $this->upload_file( $ticket, str_repeat( 'a', Eh_Feedback_Attachments::MAX_BYTES + 1 ), 'text/plain' ) );

		$this->assertSame( $before, count( (array) scandir( Eh_Feedback_Files::dir() ) ), 'nothing was stored' );

		// A PDF and a GIF are fine.
		$this->assertSame( 201, $this->upload_file( $ticket, "%PDF-1.4\n%%EOF\n", 'application/pdf', 'a.pdf' )->get_status() );
		$gif = base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Test image.
		$this->assertSame( 201, $this->upload_file( $ticket, $gif, 'image/gif', 'a.gif' )->get_status() );
	}

	/**
	 * Storage cap: a client may upload at most daily_bytes() in 24 hours; the team is not limited.
	 */
	public function test_daily_upload_limit_for_clients() {
		list( $client, $ticket, $team ) = $this->setup_people();
		$png   = $this->png();
		$limit = static function () use ( $png ) {
			return strlen( $png ) * 2;
		};
		add_filter( 'eh_feedback_daily_upload_bytes', $limit );
		try {
			wp_set_current_user( $client );
			$this->uploaded( $ticket );
			$this->uploaded( $ticket );
			$this->assertRefused( 413, 'daily_upload_limit', $this->upload_file( $ticket, $png ), 'third file goes over the daily limit' );

			// Files older than a day no longer count.
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s WHERE uploader_id = %d', Eh_Feedback_Schema::table( 'attachments' ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ), $client ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->uploaded( $ticket );

			wp_set_current_user( $team );
			for ( $i = 0; $i < 3; $i++ ) {
				$this->uploaded( $ticket );
			}
		} finally {
			remove_filter( 'eh_feedback_daily_upload_bytes', $limit );
		}
	}

	/**
	 * Only your own pending files of this ticket can be claimed; at most MAX_PER_ITEM.
	 */
	public function test_claim_rules() {
		list( $client, $ticket, $team ) = $this->setup_people();
		wp_set_current_user( $team );
		$team_file = $this->uploaded( $ticket );
		wp_set_current_user( $client );
		$this->assertRefused( 400, 'invalid_attachments', $this->comment_with( $ticket, array( $team_file ) ), 'someone else\'s file' );
		$this->assertSame( 0, $this->comment_count( $ticket ), 'no comment saved' );

		$mine = $this->uploaded( $ticket );
		$this->assertRefused( 400, 'invalid_attachments', $this->comment_with( $ticket, array( 'not-an-id' ) ) );
		$this->assertSame( 201, $this->comment_with( $ticket, array( $mine ) )->get_status() );
		$this->assertRefused( 400, 'invalid_attachments', $this->comment_with( $ticket, array( $mine ) ), 'already used' );

		// A file of another ticket.
		$second = $this->ticket( array( 'reporter_id' => $client ) );
		$there  = $this->uploaded( $second );
		$this->assertRefused( 400, 'invalid_attachments', $this->comment_with( $ticket, array( $there ) ) );

		$this->assertRefused( 400, 'invalid_attachments', $this->comment_with( $ticket, array_fill( 0, 11, $there ) ), 'too many' );
	}

	/**
	 * Deleting: the uploader or the team; a client cannot remove the team's file.
	 */
	public function test_delete() {
		list( $client, $ticket, $team ) = $this->setup_people();
		wp_set_current_user( $team );
		$aid = $this->uploaded( $ticket );
		$this->assertSame( 201, $this->comment_with( $ticket, array( $aid ) )->get_status() );
		$file = Eh_Feedback_Store::get( 'attachments', $aid )['file'];

		wp_set_current_user( $client );
		$this->assertRefused( 403, 'no_permission', $this->post( '/tickets/' . $ticket['id'] . '/attachments/' . $aid . '/delete', array() ) );

		$own = $this->uploaded( $ticket );
		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/attachments/' . $own . '/delete', array() )->get_status() );
		$this->assertNull( Eh_Feedback_Store::get( 'attachments', $own ) );

		wp_set_current_user( $team );
		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/attachments/' . $aid . '/delete', array() )->get_status() );
		$this->assertSame( '', Eh_Feedback_Files::path( $file ), 'file removed from disk' );
	}

	/**
	 * Deleting the ticket removes its files and rows.
	 */
	public function test_deleted_with_ticket() {
		list( $client, $ticket, $team ) = $this->setup_people();
		wp_set_current_user( $client );
		$aid  = $this->uploaded( $ticket );
		$file = Eh_Feedback_Store::get( 'attachments', $aid )['file'];
		$this->assertNotSame( '', Eh_Feedback_Files::path( $file ) );

		wp_set_current_user( $this->user( 'administrator' ) );
		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/delete', array() )->get_status() );
		$this->assertNull( Eh_Feedback_Store::get( 'attachments', $aid ) );
		$this->assertSame( '', Eh_Feedback_Files::path( $file ) );
	}

	/**
	 * "New ticket from this": the comment's files are copied, and the picture points at the copy.
	 */
	public function test_split_copies_files() {
		list( $client, $ticket, $team ) = $this->setup_people();
		wp_set_current_user( $team );
		$aid = $this->uploaded( $ticket );
		$cid = $this->comment_with( $ticket, array( $aid ) )->get_data()['id'];
		$new = $this->post( '/tickets/' . $ticket['id'] . '/comments/' . $cid . '/split', array() )->get_data();
		$this->assertCount( 1, $new['attachments'] );
		$copy = $new['attachments'][0]['id'];
		$this->assertNotSame( $aid, $copy );
		$this->made_files[] = Eh_Feedback_Store::get( 'attachments', $copy )['file'];
		$this->assertStringContainsString( 'eh-att:' . $copy, $new['body'] );
		$this->assertSame( 200, $this->fetch( array( 'id' => $new['id'] ), $copy )->get_status() );
	}

	/**
	 * Pending files nobody used are cleaned up after a day.
	 */
	public function test_old_pending_files_are_removed() {
		global $wpdb;
		list( $client, $ticket ) = $this->setup_people();
		wp_set_current_user( $client );
		$aid  = $this->uploaded( $ticket );
		$file = Eh_Feedback_Store::get( 'attachments', $aid )['file'];
		$wpdb->update( Eh_Feedback_Schema::table( 'attachments' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'id' => $aid ) );
		Eh_Feedback_Attachments::clean_pending();
		$this->assertNull( Eh_Feedback_Store::get( 'attachments', $aid ) );
		$this->assertSame( '', Eh_Feedback_Files::path( $file ) );
	}

	/**
	 * Number of comments on a ticket.
	 *
	 * @param array<string,mixed> $ticket Ticket.
	 * @return int
	 */
	private function comment_count( $ticket ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ticket_id = %s', Eh_Feedback_Schema::table( 'comments' ), $ticket['id'] ) );
	}
}
