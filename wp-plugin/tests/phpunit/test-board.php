<?php
/**
 * W3: the dashboard's REST routes (Eh_Feedback_Board). Every allow and every deny, client A vs
 * client B, members-only comments, team-only changes.
 *
 * @package EhFeedback
 */

/**
 * Board routes.
 */
class Test_Eh_Board extends Eh_Rest_Test_Case {

	const NS = '/eh-feedback/v1';

	/**
	 * GET as the current user.
	 *
	 * @param string $route Route after the namespace.
	 * @return WP_REST_Response
	 */
	private function get( $route ) {
		return $this->request( 'GET', self::NS . $route );
	}

	/**
	 * POST JSON as the current user.
	 *
	 * @param string $route   Route after the namespace.
	 * @param mixed  $data    Array (encoded here) or raw string.
	 * @param array  $headers Extra headers.
	 * @return WP_REST_Response
	 */
	private function post( $route, $data, array $headers = array() ) {
		return $this->request(
			'POST',
			self::NS . $route,
			is_string( $data ) ? $data : (string) wp_json_encode( $data ),
			array_merge( array( 'Content-Type' => 'application/json' ), $headers )
		);
	}

	/**
	 * IDs of the tickets in a board answer.
	 *
	 * @param WP_REST_Response $res Board answer.
	 * @return string[]
	 */
	private function ids( $res ) {
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$ids = array_column( $res->get_data()['tickets'], 'id' );
		sort( $ids );
		return $ids;
	}

	/**
	 * Sorted IDs.
	 *
	 * @param string[] $ids IDs.
	 * @return string[]
	 */
	private function sorted( array $ids ) {
		sort( $ids );
		return $ids;
	}

	/**
	 * A comment row.
	 *
	 * @param array<string,mixed> $ticket     Ticket.
	 * @param int                 $author     Author.
	 * @param string              $visibility Visibility.
	 * @param string              $body       Text.
	 * @return string Comment ID.
	 */
	private function comment( $ticket, $author, $visibility, $body = 'Hello' ) {
		return Eh_Feedback_Store::insert(
			'comments',
			array(
				'ticket_id'  => $ticket['id'],
				'author_id'  => $author,
				'body'       => $body,
				'visibility' => $visibility,
			)
		);
	}

	/**
	 * The ticket row again from the database.
	 *
	 * @param array<string,mixed> $ticket Ticket.
	 * @return array<string,mixed>
	 */
	private function fresh( $ticket ) {
		return Eh_Feedback_Store::get( 'tickets', $ticket['id'] );
	}

	// ---------------------------------------------------------------- who gets in at all

	/**
	 * Logged out, no nonce, no role: refused on every kind of route.
	 */
	public function test_everything_needs_login_nonce_and_a_role() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$routes = array(
			array( 'GET', '/project' ),
			array( 'GET', '/board' ),
			array( 'GET', '/people' ),
			array( 'GET', '/tickets/' . $ticket['id'] ),
			array( 'GET', '/tickets/' . $ticket['id'] . '/comments' ),
			array( 'GET', '/tickets/' . $ticket['id'] . '/activity' ),
			array( 'POST', '/tickets/' . $ticket['id'] . '/update' ),
			array( 'POST', '/tickets/' . $ticket['id'] . '/comments/add' ),
			array( 'POST', '/tickets/' . $ticket['id'] . '/text' ),
			array( 'POST', '/tickets/' . $ticket['id'] . '/title' ),
			array( 'POST', '/tickets/' . $ticket['id'] . '/comments/' . wp_generate_uuid4() . '/split' ),
			array( 'POST', '/tickets/' . $ticket['id'] . '/comments/' . wp_generate_uuid4() . '/update' ),
			array( 'POST', '/tickets/' . $ticket['id'] . '/signoff' ),
			array( 'POST', '/tickets/create' ),
			array( 'POST', '/ticket-moves' ),
			array( 'POST', '/columns/create' ),
			array( 'POST', '/column-moves' ),
		);

		wp_set_current_user( 0 );
		foreach ( $routes as $r ) {
			$res = $this->request( $r[0], self::NS . $r[1], 'POST' === $r[0] ? '{}' : null, array( 'Content-Type' => 'application/json' ) );
			$this->assertRefused( 401, 'login_required', $res, "logged out: {$r[0]} {$r[1]}" );
		}

		wp_set_current_user( $client );
		foreach ( $routes as $r ) {
			$res = $this->request( $r[0], self::NS . $r[1], 'POST' === $r[0] ? '{}' : null, array( 'Content-Type' => 'application/json', 'X-WP-Nonce' => 'bad' ) );
			$this->assertRefused( 403, 'rest_cookie_invalid_nonce', $res, "no valid nonce: {$r[0]} {$r[1]}" );
		}

		wp_set_current_user( $this->user( '' ) ); // Logged in, but no Eh? role.
		foreach ( $routes as $r ) {
			$res = $this->request( $r[0], self::NS . $r[1], 'POST' === $r[0] ? '{}' : null, array( 'Content-Type' => 'application/json' ) );
			$this->assertRefused( 404, 'not_found', $res, "no role: {$r[0]} {$r[1]}" );
		}

		$this->map_roles( array( 'subscriber' => 'none' ) );
		wp_set_current_user( $client );
		$this->assertRefused( 404, 'not_found', $this->get( '/board' ), 'a role set to "No access" is out at once' );
	}

	/**
	 * A change must come from this site, and is rate limited per person.
	 */
	public function test_writes_need_this_sites_origin_and_are_rate_limited() {
		wp_set_current_user( $this->user( 'editor' ) );
		$col = $this->column( false );
		$res = $this->post( '/column-moves', array( 'moves' => array( array( 'id' => $col['id'], 'position' => 5 ) ) ), array( 'Origin' => 'https://evil.example' ) );
		$this->assertRefused( 403, 'origin_not_allowed', $res );
		$res = $this->post( '/column-moves', array( 'moves' => array( array( 'id' => $col['id'], 'position' => 5 ) ) ), array( 'Origin' => '' ) );
		$this->assertRefused( 403, 'origin_not_allowed', $res, 'a change without Origin is refused' );

		add_filter(
			'eh_feedback_rate_limits',
			static function ( $limits ) {
				$limits['board_write_10m'] = array( 2, 600 );
				return $limits;
			}
		);
		$body = array( 'moves' => array( array( 'id' => $col['id'], 'position' => 7 ) ) );
		$this->assertSame( 200, $this->post( '/column-moves', $body )->get_status() );
		$this->assertSame( 200, $this->post( '/column-moves', $body )->get_status() );
		$this->assertRefused( 429, 'rate_limited', $this->post( '/column-moves', $body ) );
	}

	/**
	 * Project route: role and name, no emails.
	 */
	public function test_project_and_role() {
		$editor = $this->user( 'editor' );
		wp_set_current_user( $editor );
		$data = $this->get( '/project' )->get_data();
		$this->assertSame( 'member', $data['role'] );
		$this->assertSame( (string) $editor, $data['me']['id'] );
		$this->assertSame( $this->project['id'], $data['project']['id'] );
		$this->assertSame( 'EH', $data['project']['ticket_prefix'] );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertSame( 'client', $this->get( '/project' )->get_data()['role'] );
	}

	// ---------------------------------------------------------------- reading

	/**
	 * Client A and client B each see only their own; team-only never; the team sees everything.
	 */
	public function test_board_lists_only_what_each_person_may_see() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$mine   = $this->ticket( array( 'reporter_id' => $a ) );
		$theirs = $this->ticket( array( 'reporter_id' => $b ) );
		$secret = $this->ticket(
			array(
				'reporter_id' => $a,
				'visibility'  => 'members',
			)
		);
		$guest  = $this->ticket();

		wp_set_current_user( $a );
		$this->assertSame( array( $mine['id'] ), $this->ids( $this->get( '/board' ) ), 'client A: own, client-visible only' );
		wp_set_current_user( $b );
		$this->assertSame( array( $theirs['id'] ), $this->ids( $this->get( '/board' ) ), 'client B: only theirs' );

		$this->set_client_visibility( 'all_clients' );
		wp_set_current_user( $a );
		$this->assertSame( $this->sorted( array( $mine['id'], $theirs['id'], $guest['id'] ) ), $this->ids( $this->get( '/board' ) ), 'all clients: still no team-only' );

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertSame( $this->sorted( array( $mine['id'], $theirs['id'], $secret['id'], $guest['id'] ) ), $this->ids( $this->get( '/board' ) ), 'team: all' );
	}

	/**
	 * The board answer has the layout and nothing a client shouldn't have.
	 */
	public function test_board_shape_and_no_private_details() {
		$a   = $this->user( 'subscriber' );
		$t   = $this->ticket(
			array(
				'reporter_id'     => $a,
				'screenshot_file' => 'shot-' . str_repeat( 'a', 32 ) . '.png',
				'user_agent'      => 'SecretAgent/1.0',
			)
		);
		Eh_Feedback_Store::insert(
			'ticket_contacts',
			array(
				'ticket_id' => $t['id'],
				'name'      => 'Guesty',
				'email'     => 'guesty@example.com',
			)
		);
		wp_set_current_user( $a );
		$res  = $this->get( '/board' );
		$data = $res->get_data();
		$this->assertCount( 4, $data['columns'] );
		$this->assertCount( 5, $data['types'] );
		$this->assertSame( array(), $data['groups'] );
		$card = $data['tickets'][0];
		$this->assertSame( 'yes', $card['screenshot_key'], 'a marker, not the file name' );
		$json = (string) wp_json_encode( $data );
		foreach ( array( 'shot-', 'SecretAgent', 'guesty@example.com', 'user_agent', 'screenshot_file' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json, $secret );
		}
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $card['created_at'] );
	}

	/**
	 * One ticket: missing and not-yours are the same 404; guest contact only for the team.
	 */
	public function test_ticket_detail_and_guest_contact() {
		$a     = $this->user( 'subscriber' );
		$b     = $this->user( 'subscriber' );
		$mine  = $this->ticket( array( 'reporter_id' => $a ) );
		$guest = $this->ticket( array( 'reporter_id' => $b ) );
		Eh_Feedback_Store::insert(
			'ticket_contacts',
			array(
				'ticket_id' => $mine['id'],
				'name'      => 'Gina Guest',
				'email'     => 'gina@example.com',
			)
		);
		$secret = $this->ticket(
			array(
				'reporter_id' => $a,
				'visibility'  => 'members',
			)
		);

		wp_set_current_user( $a );
		$res = $this->get( '/tickets/' . $mine['id'] );
		$this->assertSame( 200, $res->get_status() );
		$this->assertNull( $res->get_data()['contact'] );
		$this->assertStringNotContainsString( 'gina@example.com', (string) wp_json_encode( $res->get_data() ) );
		$this->assertSame( (string) $a, $res->get_data()['reporter_id'] );
		$this->assertSame( Eh_Feedback_Links::ticket_link( $mine ), $res->get_data()['link'] );

		$missing = $this->get( '/tickets/' . wp_generate_uuid4() );
		$others  = $this->get( '/tickets/' . $guest['id'] );
		$hidden  = $this->get( '/tickets/' . $secret['id'] );
		foreach ( array( $missing, $others, $hidden ) as $r ) {
			$this->assertRefused( 404, 'not_found', $r );
		}
		$this->assertSame( $missing->get_data(), $others->get_data(), 'missing and forbidden look the same' );

		wp_set_current_user( $this->user( 'editor' ) );
		$res = $this->get( '/tickets/' . $mine['id'] );
		$this->assertSame( 'gina@example.com', $res->get_data()['contact']['email'] );
		$this->assertSame( 200, $this->get( '/tickets/' . $secret['id'] )->get_status() );
	}

	/**
	 * GET /tickets/number/<n> (the board's address #/t/<n>): only { id, project_id }, only for a
	 * ticket you may see; missing and forbidden are the same 404, logged out is refused.
	 */
	public function test_ticket_by_number() {
		$a      = $this->user( 'subscriber' );
		$mine   = $this->ticket( array( 'reporter_id' => $a ) );
		$other  = $this->ticket( array( 'reporter_id' => $this->user( 'subscriber' ) ) );
		$secret = $this->ticket(
			array(
				'reporter_id' => $a,
				'visibility'  => 'members',
			)
		);

		wp_set_current_user( $a );
		$res = $this->get( '/tickets/number/' . $mine['number'] );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame(
			array(
				'id'         => $mine['id'],
				'project_id' => $mine['project_id'],
			),
			$res->get_data()
		);
		$missing = $this->get( '/tickets/number/999999' );
		foreach ( array( $missing, $this->get( '/tickets/number/' . $other['number'] ), $this->get( '/tickets/number/' . $secret['number'] ) ) as $r ) {
			$this->assertRefused( 404, 'not_found', $r );
			$this->assertSame( $missing->get_data(), $r->get_data(), 'missing and forbidden look the same' );
		}
		$this->assertSame( 404, $this->get( '/tickets/number/0' )->get_status(), 'no such route' );

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertSame( $secret['id'], $this->get( '/tickets/number/' . $secret['number'] )->get_data()['id'] );

		wp_set_current_user( 0 );
		$this->assertNotSame( 200, $this->get( '/tickets/number/' . $mine['number'] )->get_status() );
	}

	/**
	 * A client sees the reporter id only when it is themselves.
	 */
	public function test_reporter_id_hidden_from_other_clients() {
		$a = $this->user( 'subscriber' );
		$b = $this->user( 'subscriber' );
		$t = $this->ticket( array( 'reporter_id' => $b ) );
		$this->set_client_visibility( 'all_clients' );
		wp_set_current_user( $a );
		$this->assertNull( $this->get( '/tickets/' . $t['id'] )->get_data()['reporter_id'] );
		wp_set_current_user( $b );
		$this->assertSame( (string) $b, $this->get( '/tickets/' . $t['id'] )->get_data()['reporter_id'] );
	}

	/**
	 * People: names only, never an email; a client gets the team and themselves, not other clients.
	 */
	public function test_people_never_include_emails_or_other_clients_for_clients() {
		$editor = $this->user( 'editor' );
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$this->ticket( array( 'reporter_id' => $b ) );

		wp_set_current_user( $a );
		$res  = $this->get( '/people' );
		$ids  = array_column( $res->get_data(), 'user_id' );
		$this->assertContains( (string) $editor, $ids );
		$this->assertContains( (string) $a, $ids );
		$this->assertNotContains( (string) $b, $ids, 'a client does not learn about other clients' );

		foreach ( array( $a, $editor ) as $viewer ) {
			wp_set_current_user( $viewer );
			$json = (string) wp_json_encode( $this->get( '/people' )->get_data() );
			$this->assertStringNotContainsString( '@', $json, 'no email addresses' );
			$this->assertStringNotContainsString( 'user_email', $json );
		}

		wp_set_current_user( $editor );
		$ids = array_column( $this->get( '/people' )->get_data(), 'user_id' );
		$this->assertContains( (string) $b, $ids, 'the team sees who reported tickets' );
		$roles = array_column( $this->get( '/people' )->get_data(), 'role', 'user_id' );
		$this->assertSame( 'member', $roles[ (string) $editor ] );
		$this->assertSame( 'client', $roles[ (string) $b ] );
	}

	/**
	 * A custom role mapped to Team shows up for the assignee pickers.
	 */
	public function test_people_include_custom_team_roles() {
		$this->add_test_role( 'shop_boss', array( 'read' => true ) );
		$this->map_roles( array( 'shop_boss' => 'team' ) );
		$boss = $this->user( 'shop_boss' );
		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertContains( (string) $boss, array_column( $this->get( '/people' )->get_data(), 'user_id' ) );
	}

	// ---------------------------------------------------------------- comments

	/**
	 * Members-only comments never reach clients; team sees all.
	 */
	public function test_comment_visibility() {
		$a      = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $a ) );
		$open   = $this->comment( $t, $editor, 'client', 'for everyone' );
		$closed = $this->comment( $t, $editor, 'members', 'team only note' );

		wp_set_current_user( $a );
		$res = $this->get( '/tickets/' . $t['id'] . '/comments' );
		$this->assertSame( array( $open ), array_column( $res->get_data(), 'id' ) );
		$this->assertStringNotContainsString( 'team only note', (string) wp_json_encode( $res->get_data() ) );

		wp_set_current_user( $editor );
		$ids = array_column( $this->get( '/tickets/' . $t['id'] . '/comments' )->get_data(), 'id' );
		$this->assertSame( $this->sorted( array( $open, $closed ) ), $this->sorted( $ids ) );
	}

	/**
	 * A very long thread: the newest comments are sent (oldest first), the oldest ones are left out.
	 */
	public function test_long_thread_keeps_the_newest_comments() {
		$editor = $this->user( 'editor' );
		$t      = $this->ticket();
		$ids    = array();
		for ( $i = 0; $i < Eh_Feedback_Board::MAX_COMMENTS + 5; $i++ ) {
			$ids[] = $this->comment( $t, $editor, 'client', 'c' . $i );
		}
		wp_set_current_user( $editor );
		$got = array_column( $this->get( '/tickets/' . $t['id'] . '/comments' )->get_data(), 'id' );
		$this->assertSame( array_slice( $ids, 5 ), $got, 'the newest ones, in order' );
	}

	/**
	 * Comments of a ticket you cannot see: the same 404.
	 */
	public function test_comments_of_other_clients_tickets_are_not_found() {
		$a = $this->user( 'subscriber' );
		$b = $this->user( 'subscriber' );
		$t = $this->ticket( array( 'reporter_id' => $b ) );
		$this->comment( $t, $b, 'client' );
		wp_set_current_user( $a );
		$this->assertRefused( 404, 'not_found', $this->get( '/tickets/' . $t['id'] . '/comments' ) );
		$this->assertRefused( 404, 'not_found', $this->post( '/tickets/' . $t['id'] . '/comments/add', array( 'body' => 'hi', 'visibility' => 'client' ) ) );
		$this->assertSame( 1, $this->comment_count( $t ), 'nothing was added' );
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

	/**
	 * Posting: a client can only post for everyone; the team may choose; text is kept as plain text.
	 */
	public function test_posting_comments() {
		$a = $this->user( 'subscriber' );
		$t = $this->ticket( array( 'reporter_id' => $a ) );

		wp_set_current_user( $a );
		$res = $this->post( '/tickets/' . $t['id'] . '/comments/add', array( 'body' => '  <b>Hi</b> & <script>alert(1)</script>  ', 'visibility' => 'client' ) );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( '<b>Hi</b> & <script>alert(1)</script>', $res->get_data()['body'], 'stored as typed, shown as text' );
		$this->assertSame( (string) $a, $res->get_data()['author_id'] );
		$this->assertRefused( 403, 'no_permission', $this->post( '/tickets/' . $t['id'] . '/comments/add', array( 'body' => 'secret', 'visibility' => 'members' ) ), 'a client cannot write team-only comments' );

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertSame( 201, $this->post( '/tickets/' . $t['id'] . '/comments/add', array( 'body' => 'note', 'visibility' => 'members' ) )->get_status() );

		$bad = array(
			array( 'body' => '', 'visibility' => 'client' ),
			array( 'body' => '   ', 'visibility' => 'client' ),
			array( 'body' => str_repeat( 'x', Eh_Feedback_Board::MAX_COMMENT_CHARS + 1 ), 'visibility' => 'client' ),
			array( 'body' => array( 'x' ), 'visibility' => 'client' ),
			array( 'body' => 'x', 'visibility' => 'everyone' ),
			array( 'body' => 'x' ),
			array( 'body' => 'x', 'visibility' => 'client', 'author_id' => 1 ),
		);
		foreach ( $bad as $data ) {
			$res = $this->post( '/tickets/' . $t['id'] . '/comments/add', $data );
			$this->assertGreaterThanOrEqual( 400, $res->get_status(), wp_json_encode( $data ) );
			$this->assertLessThan( 500, $res->get_status(), wp_json_encode( $data ) );
		}
		$this->assertSame( 2, $this->comment_count( $t ), 'only the two good comments exist' );
		$this->assertRefused( 415, 'unsupported_media_type', $this->post( '/tickets/' . $t['id'] . '/comments/add', '{}', array( 'Content-Type' => 'text/plain' ) ) );
		$this->assertSame( 400, $this->post( '/tickets/' . $t['id'] . '/comments/add', 'not json' )->get_status() ); // WordPress itself answers broken JSON.
	}

	// ---------------------------------------------------------------- ticket fields

	/**
	 * Only the team edits fields; a client is refused on their own ticket (403) and sees a 404 on someone else's.
	 */
	public function test_ticket_fields_team_only() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$mine   = $this->ticket( array( 'reporter_id' => $a ) );
		$theirs = $this->ticket( array( 'reporter_id' => $b ) );

		wp_set_current_user( $a );
		$this->assertRefused( 403, 'no_permission', $this->post( '/tickets/' . $mine['id'] . '/update', array( 'priority' => 'urgent' ) ) );
		$this->assertRefused( 404, 'not_found', $this->post( '/tickets/' . $theirs['id'] . '/update', array( 'priority' => 'urgent' ) ) );
		$this->assertSame( 'normal', $this->fresh( $mine )['priority'] );

		wp_set_current_user( $editor );
		$res = $this->post(
			'/tickets/' . $mine['id'] . '/update',
			array(
				'priority'    => 'high',
				'visibility'  => 'members',
				'assignee_id' => (string) $editor,
				'reviewer_id' => $editor,
				'due_date'    => '2027-03-01',
			)
		);
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$row = $this->fresh( $mine );
		$this->assertSame( array( 'high', 'members', (string) $editor, (string) $editor, '2027-03-01' ), array( $row['priority'], $row['visibility'], $row['assignee_id'], $row['reviewer_id'], $row['due_date'] ) );

		wp_set_current_user( $a );
		$this->assertRefused( 404, 'not_found', $this->get( '/tickets/' . $mine['id'] ), 'made team-only: the client no longer sees it' );

		wp_set_current_user( $editor );
		$this->assertSame( 200, $this->post( '/tickets/' . $mine['id'] . '/update', array( 'assignee_id' => null ) )->get_status() );
		$this->assertNull( $this->fresh( $mine )['assignee_id'] );
		$actions = array_column( $this->get( '/tickets/' . $mine['id'] . '/activity' )->get_data(), 'action' );
		$this->assertContains( 'priority', $actions, 'history was written' );
		$this->assertContains( 'assignee_id', $actions );
	}

	/**
	 * "Next step": the team picks what the assignee should do from a fixed list; clients cannot; null clears it.
	 */
	public function test_next_action() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );

		wp_set_current_user( $client );
		$this->assertRefused( 403, 'no_permission', $this->post( '/tickets/' . $t['id'] . '/update', array( 'next_action' => 'fix' ) ) );
		$this->assertNull( $this->get( '/tickets/' . $t['id'] )->get_data()['next_action'], 'nothing chosen yet' );

		wp_set_current_user( $editor );
		foreach ( array( 'fix', 'check', 'reply', 'decide', 'write' ) as $action ) {
			$this->assertSame( 200, $this->post( '/tickets/' . $t['id'] . '/update', array( 'next_action' => $action ) )->get_status(), $action );
			$this->assertSame( $action, $this->get( '/tickets/' . $t['id'] )->get_data()['next_action'] );
		}
		$this->assertContains( 'next_action', array_column( $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data(), 'action' ), 'history was written' );

		$this->assertSame( 200, $this->post( '/tickets/' . $t['id'] . '/update', array( 'next_action' => null ) )->get_status() );
		$this->assertSame( '', $this->fresh( $t )['next_action'] );
		$this->assertNull( $this->get( '/tickets/' . $t['id'] )->get_data()['next_action'] );

		wp_set_current_user( $client );
		$this->assertNull( $this->get( '/tickets/' . $t['id'] )->get_data()['next_action'], 'the client reads it too (plain word, no secret)' );
	}

	/**
	 * Bad values are refused; the update route cannot move a ticket or change other columns.
	 */
	public function test_ticket_field_validation() {
		$client = $this->user( 'subscriber' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );
		$done   = $this->column( true );
		wp_set_current_user( $this->user( 'editor' ) );
		$bad    = array(
			array( 'priority' => 'critical' ),
			array( 'visibility' => 'public' ),
			array( 'assignee_id' => (string) $client ), // A client cannot be assigned.
			array( 'assignee_id' => 999999 ),
			array( 'assignee_id' => 'abc' ),
			array( 'reviewer_id' => $this->user( 'subscriber' ) ), // Another client (the reporter may review: test-review.php).
			array( 'due_date' => '2027-02-30' ),
			array( 'due_date' => 'tomorrow' ),
			array( 'next_action' => 'delete everything' ), // Only words from the fixed list.
			array( 'next_action' => '<b>fix</b>' ),
			array( 'next_action' => array( 'fix' ) ),
			array( 'column_id' => $done['id'] ),
			array( 'reporter_id' => 1 ),
			array( 'title' => 'x' ),
			array(),
		);
		foreach ( $bad as $data ) {
			$res = $this->post( '/tickets/' . $t['id'] . '/update', $data );
			$this->assertSame( 400, $res->get_status(), wp_json_encode( $data ) );
		}
		$row = $this->fresh( $t );
		$this->assertSame( array( 'normal', 'client', null, null ), array( $row['priority'], $row['visibility'], $row['assignee_id'], $row['reviewer_id'] ) );
		$this->assertNotSame( $done['id'], $row['column_id'] );
	}

	// ---------------------------------------------------------------- moving, sign-off

	/**
	 * Team moves tickets (sign-off asked on entering Done, cleared on leaving); clients cannot.
	 */
	public function test_moving_tickets() {
		$a      = $this->user( 'subscriber' );
		$t      = $this->ticket( array( 'reporter_id' => $a ) );
		$done   = $this->column( true );
		$open   = $this->column( false );
		$move   = array( 'moves' => array( array( 'id' => $t['id'], 'column_id' => $done['id'], 'position' => 1500 ) ) );

		wp_set_current_user( $a );
		$this->assertRefused( 403, 'no_permission', $this->post( '/ticket-moves', $move ), 'a client cannot move tickets, not even their own' );
		$this->assertSame( $open['id'], $this->fresh( $t )['column_id'] );

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertSame( 200, $this->post( '/ticket-moves', $move )->get_status() );
		$row = $this->fresh( $t );
		$this->assertSame( array( $done['id'], 'pending', 1500.0 ), array( $row['column_id'], $row['signoff'], (float) $row['position'] ) );

		$back = array( 'moves' => array( array( 'id' => $t['id'], 'column_id' => $open['id'], 'position' => 10 ) ) );
		$this->assertSame( 200, $this->post( '/ticket-moves', $back )->get_status() );
		$row = $this->fresh( $t );
		$this->assertSame( array( $open['id'], null ), array( $row['column_id'], $row['signoff'] ) );
		$this->assertContains( 'column_id', array_column( $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data(), 'action' ) );
	}

	/**
	 * One bad entry refuses the whole move; nothing is half-applied.
	 */
	public function test_bad_moves_change_nothing() {
		$t    = $this->ticket();
		$done = $this->column( true );
		wp_set_current_user( $this->user( 'editor' ) );
		$cases = array(
			array( 'moves' => array( array( 'id' => $t['id'], 'column_id' => $done['id'], 'position' => 5 ), array( 'id' => wp_generate_uuid4(), 'column_id' => $done['id'], 'position' => 6 ) ) ),
			array( 'moves' => array( array( 'id' => $t['id'], 'column_id' => wp_generate_uuid4(), 'position' => 5 ) ) ),
			array( 'moves' => array( array( 'id' => $t['id'], 'column_id' => $done['id'], 'position' => 'high' ) ) ),
			array( 'moves' => array( array( 'id' => $t['id'], 'column_id' => $done['id'], 'position' => 1, 'extra' => 1 ) ) ),
			array( 'moves' => array() ),
			array( 'moves' => 'x' ),
			array(),
		);
		foreach ( $cases as $case ) {
			$res = $this->post( '/ticket-moves', $case );
			$this->assertContains( $res->get_status(), array( 400, 404 ), wp_json_encode( $case ) );
		}
		$this->assertSame( $t['column_id'], $this->fresh( $t )['column_id'] );
		$this->assertSame( (float) $t['position'], (float) $this->fresh( $t )['position'] );
	}

	/**
	 * Sign-off: anyone who sees the ticket, only in a Done column; reopen goes back to the first open column.
	 */
	public function test_sign_off_approve_and_reopen() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $a ) );
		$done   = $this->column( true );
		$open   = $this->column( false );

		wp_set_current_user( $a );
		$this->assertRefused( 409, 'not_in_done_column', $this->post( '/tickets/' . $t['id'] . '/signoff', array( 'decision' => 'approved' ) ), 'not done yet' );

		wp_set_current_user( $editor );
		$this->post( '/ticket-moves', array( 'moves' => array( array( 'id' => $t['id'], 'column_id' => $done['id'], 'position' => 1 ) ) ) );

		wp_set_current_user( $b );
		$this->assertRefused( 404, 'not_found', $this->post( '/tickets/' . $t['id'] . '/signoff', array( 'decision' => 'approved' ) ), "client B cannot sign off client A's ticket" );
		$this->assertSame( 'pending', $this->fresh( $t )['signoff'] );

		wp_set_current_user( $a );
		$this->assertRefused( 400, 'invalid_request', $this->post( '/tickets/' . $t['id'] . '/signoff', array( 'decision' => 'maybe' ) ) );
		$this->assertSame( 200, $this->post( '/tickets/' . $t['id'] . '/signoff', array( 'decision' => 'approved' ) )->get_status() );
		$this->assertSame( 'approved', $this->fresh( $t )['signoff'] );

		$this->assertSame( 200, $this->post( '/tickets/' . $t['id'] . '/signoff', array( 'decision' => 'reopened' ) )->get_status() );
		$row = $this->fresh( $t );
		$this->assertSame( array( $open['id'], 'reopened' ), array( $row['column_id'], $row['signoff'] ) );
	}

	/**
	 * More tickets than the board loads: it says so instead of dropping them silently.
	 */
	public function test_board_reports_when_it_is_cut_off() {
		add_filter(
			'eh_feedback_board_limit',
			static function () {
				return 2;
			}
		);
		$this->ticket();
		$this->ticket();
		$this->ticket();
		wp_set_current_user( $this->user( 'editor' ) );
		$data = $this->get( '/board' )->get_data();
		$this->assertCount( 2, $data['tickets'] );
		$this->assertSame( 3, $data['total'] );
		$this->assertTrue( $data['truncated'] );

		// A client's total counts only what that client may see.
		$a = $this->user( 'subscriber' );
		$this->ticket( array( 'reporter_id' => $a ) );
		wp_set_current_user( $a );
		$mine = $this->get( '/board' )->get_data();
		$this->assertSame( 1, $mine['total'] );
		$this->assertFalse( $mine['truncated'] );
	}

	/**
	 * 0.13.5: a column can be "No action needed" (e.g. Resources); the board gets the flag, and only true/false is accepted.
	 */
	public function test_a_column_can_need_no_action() {
		wp_set_current_user( $this->user( 'editor' ) );
		$col = $this->post( '/columns/create', array( 'name' => 'Resources', 'position' => 1 ) )->get_data(); // 0.15.1: not New.
		$this->assertSame( 200, $this->post( '/columns/' . $col['id'] . '/update', array( 'no_action' => true ) )->get_status() );
		$this->assertSame( '1', (string) Eh_Feedback_Store::get( 'columns', $col['id'] )['no_action'] );
		$shown = wp_list_filter( $this->get( '/board' )->get_data()['columns'], array( 'id' => $col['id'] ) );
		$this->assertTrue( reset( $shown )['no_action'] );
		$this->assertRefused( 400, 'invalid_request', $this->post( '/columns/' . $col['id'] . '/update', array( 'no_action' => 'yes' ) ) );
		$this->assertSame( 200, $this->post( '/columns/' . $col['id'] . '/update', array( 'no_action' => false ) )->get_status() );
		$this->assertSame( '0', (string) Eh_Feedback_Store::get( 'columns', $col['id'] )['no_action'] );
	}

	/**
	 * Only the team changes a column's settings.
	 */
	public function test_a_client_cannot_set_no_action() {
		$col = $this->column( false );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertSame( 403, $this->post( '/columns/' . $col['id'] . '/update', array( 'no_action' => true ) )->get_status() );
	}

	/**
	 * Marking a column Done asks for sign-off on the tickets in it; unmarking clears it (so nothing is stuck).
	 */
	public function test_changing_a_column_to_or_from_done_updates_sign_off() {
		// 0.15.0: only an In progress column can become Done; add a second one so the stage keeps one.
		wp_set_current_user( $this->user( 'editor' ) );
		$this->post( '/columns/create', array( 'name' => 'Spare', 'position' => 9 ) );
		$col = $this->stage( 'work' );
		$t   = $this->ticket( array( 'column_id' => $col['id'] ) );
		$this->assertSame( 200, $this->post( '/columns/' . $col['id'] . '/update', array( 'is_done' => true ) )->get_status() );
		$this->assertSame( 'pending', $this->fresh( $t )['signoff'] );
		$this->assertContains( 'signoff', array_column( $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data(), 'action' ) );

		$this->assertSame( 200, $this->post( '/columns/' . $col['id'] . '/update', array( 'is_done' => false ) )->get_status() );
		$this->assertNull( $this->fresh( $t )['signoff'] );

		// An approved ticket in a column that stops being Done is cleared too.
		$this->post( '/columns/' . $col['id'] . '/update', array( 'is_done' => true ) );
		Eh_Feedback_Store::update( 'tickets', $t['id'], array( 'signoff' => 'approved' ) );
		$this->post( '/columns/' . $col['id'] . '/update', array( 'is_done' => false ) );
		$this->assertNull( $this->fresh( $t )['signoff'] );

		// A rename alone leaves sign-off alone.
		$this->post( '/columns/' . $col['id'] . '/update', array( 'is_done' => true ) );
		$this->post( '/columns/' . $col['id'] . '/update', array( 'name' => 'Renamed' ) );
		$this->assertSame( 'pending', $this->fresh( $t )['signoff'] );
	}

	// ---------------------------------------------------------------- columns

	/**
	 * Clients cannot touch columns; the team can add, rename, mark Done, reorder and delete empty ones.
	 */
	public function test_column_crud_is_team_only() {
		$col    = $this->column( false );
		$client = $this->user( 'subscriber' );
		wp_set_current_user( $client );
		$this->assertRefused( 403, 'no_permission', $this->post( '/columns/create', array( 'name' => 'Mine', 'position' => 9 ) ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/columns/' . $col['id'] . '/update', array( 'name' => 'Hacked' ) ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/columns/' . $col['id'] . '/delete', array() ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/column-moves', array( 'moves' => array( array( 'id' => $col['id'], 'position' => 9 ) ) ) ) );
		$this->assertSame( $col['name'], Eh_Feedback_Store::get( 'columns', $col['id'] )['name'] );

		wp_set_current_user( $this->user( 'editor' ) );
		$res = $this->post( '/columns/create', array( 'name' => '  Blocked <b>  ', 'position' => 9 ) );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$new = $res->get_data();
		$this->assertSame( 'Blocked <b>', $new['name'] );
		$this->assertFalse( $new['is_done'] );

		$this->assertSame( 200, $this->post( '/columns/' . $new['id'] . '/update', array( 'name' => 'Waiting', 'is_done' => true ) )->get_status() );
		$row = Eh_Feedback_Store::get( 'columns', $new['id'] );
		$this->assertSame( array( 'Waiting', '1' ), array( $row['name'], (string) $row['is_done'] ) );
		// 0.15.0: a column moves only within its stage; asking for the front puts it back after Ready for review.
		$this->assertSame( 200, $this->post( '/column-moves', array( 'moves' => array( array( 'id' => $new['id'], 'position' => -5 ) ) ) )->get_status() );
		$this->assertGreaterThan( (int) Eh_Feedback_Store::get( 'columns', $this->stage( 'review' )['id'] )['position'], (int) Eh_Feedback_Store::get( 'columns', $new['id'] )['position'] );
		$this->assertSame( 0, (int) Eh_Feedback_Store::get( 'columns', $this->stage( 'new' )['id'] )['position'], 'New stays first' );
		$this->assertSame( 200, $this->post( '/columns/' . $new['id'] . '/delete', array() )->get_status() );
		$this->assertNull( Eh_Feedback_Store::get( 'columns', $new['id'] ) );

		foreach ( array( '', '   ', str_repeat( 'x', 81 ), array( 'x' ) ) as $name ) {
			$this->assertSame( 400, $this->post( '/columns/create', array( 'name' => $name, 'position' => 1 ) )->get_status() );
		}
	}

	/**
	 * A column with tickets cannot be deleted, and the board always keeps an open column.
	 */
	public function test_column_safety_rules() {
		global $wpdb;
		$open = $this->column( false );
		$this->ticket();
		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertRefused( 409, 'column_not_empty', $this->post( '/columns/' . $open['id'] . '/delete', array() ) );

		// Leave exactly one open column, then try to remove or close it.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_done = 1 WHERE project_id = %s AND id <> %s', Eh_Feedback_Schema::table( 'columns' ), $this->project['id'], $open['id'] ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET column_id = %s', Eh_Feedback_Schema::table( 'tickets' ), $this->column( true )['id'] ) );
		$this->assertRefused( 409, 'last_open_column', $this->post( '/columns/' . $open['id'] . '/delete', array() ) );
		$this->assertRefused( 409, 'last_open_column', $this->post( '/columns/' . $open['id'] . '/update', array( 'is_done' => true ) ) );
		$this->assertRefused( 404, 'not_found', $this->post( '/columns/' . wp_generate_uuid4() . '/delete', array() ) );
	}

	/**
	 * Moving a ticket into a column that belongs to nothing real is refused (404), not guessed.
	 */
	public function test_columns_of_unknown_ids_are_not_found() {
		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertRefused( 404, 'not_found', $this->post( '/columns/' . wp_generate_uuid4() . '/update', array( 'name' => 'x' ) ) );
		$this->assertRefused( 404, 'not_found', $this->post( '/column-moves', array( 'moves' => array( array( 'id' => wp_generate_uuid4(), 'position' => 1 ) ) ) ) );
	}
}
