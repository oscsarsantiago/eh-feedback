<?php
/**
 * W4: column groups, tags, search, archive, delete, mentions, notifications, unread, history.
 * Every allow and every deny: client A vs client B, team-only comments never leaking through
 * search, mentions, notifications, history or unread dots.
 *
 * @package EhFeedback
 */

/**
 * Eh_Feedback_Features routes.
 */
class Test_Eh_Features extends Eh_Rest_Test_Case {

	const NS = '/eh-feedback/v1';

	/**
	 * GET as the current user.
	 *
	 * @param string $route Route after the namespace.
	 * @return WP_REST_Response
	 */
	private function get( $route ) {
		$parts = explode( '?', $route, 2 );
		$req   = new WP_REST_Request( 'GET', self::NS . $parts[0] );
		$req->set_header( 'Origin', self::ORIGIN );
		if ( get_current_user_id() > 0 ) {
			$req->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}
		if ( isset( $parts[1] ) ) {
			parse_str( $parts[1], $query );
			$req->set_query_params( $query );
		}
		return rest_get_server()->dispatch( $req );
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
	 * Hit titles in a list of cards.
	 *
	 * @param WP_REST_Response $res Answer.
	 * @return string[] Ticket IDs, sorted.
	 */
	private function ids( $res ) {
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$ids = array_column( $res->get_data(), 'id' );
		sort( $ids );
		return $ids;
	}

	/**
	 * History actions of a ticket, newest first.
	 *
	 * @param string $ticket_id Ticket.
	 * @return string[]
	 */
	private function actions( $ticket_id ) {
		global $wpdb;
		return array_map(
			'strval',
			$wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i WHERE ticket_id = %s ORDER BY created_at DESC, id DESC', Eh_Feedback_Schema::table( 'activity' ), $ticket_id ) )
		);
	}

	/**
	 * Number of rows of a table for a ticket.
	 *
	 * @param string $table     Table key.
	 * @param string $ticket_id Ticket.
	 * @return int
	 */
	private function rows_of( $table, $ticket_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ticket_id = %s', Eh_Feedback_Schema::table( $table ), $ticket_id ) );
	}

	/**
	 * Notifications of a user as the bell shows them.
	 *
	 * @param int $user User.
	 * @return array<int,array<string,mixed>>
	 */
	private function bell( $user ) {
		wp_set_current_user( $user );
		$res = $this->get( '/notifications' );
		$this->assertSame( 200, $res->get_status() );
		return $res->get_data();
	}

	// ---------------------------------------------------------------- gatekeeping

	/**
	 * Logged out, bad nonce, no role: refused on every W4 route.
	 */
	public function test_everything_needs_login_nonce_and_a_role() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$id     = $ticket['id'];
		$routes = array(
			array( 'POST', '/groups/create' ),
			array( 'POST', '/groups/' . $id . '/update' ),
			array( 'POST', '/groups/' . $id . '/delete' ),
			array( 'POST', '/groups/' . $id . '/pref' ),
			array( 'POST', '/group-moves' ),
			array( 'POST', '/columns/' . $id . '/group' ),
			array( 'POST', '/tags/create' ),
			array( 'POST', '/tags/' . $id . '/update' ),
			array( 'POST', '/tags/' . $id . '/delete' ),
			array( 'POST', '/tickets/' . $id . '/tags/add' ),
			array( 'POST', '/tickets/' . $id . '/tags/remove' ),
			array( 'GET', '/search?q=x' ),
			array( 'GET', '/archived' ),
			array( 'POST', '/tickets/' . $id . '/archive' ),
			array( 'POST', '/tickets/' . $id . '/delete' ),
			array( 'POST', '/tickets/' . $id . '/seen' ),
			array( 'GET', '/tickets/' . $id . '/mentionable?visibility=client' ),
			array( 'GET', '/mentions?ids=' . $id ),
			array( 'GET', '/notifications' ),
			array( 'GET', '/notifications/count' ),
			array( 'POST', '/notifications/read' ),
			array( 'POST', '/archive-done' ),
		);
		$json   = array( 'Content-Type' => 'application/json' );

		wp_set_current_user( 0 );
		foreach ( $routes as $r ) {
			$res = $this->request( $r[0], self::NS . strtok( $r[1], '?' ), 'POST' === $r[0] ? '{}' : null, $json );
			$this->assertRefused( 401, 'login_required', $res, "logged out: {$r[0]} {$r[1]}" );
		}
		wp_set_current_user( $client );
		foreach ( $routes as $r ) {
			$res = $this->request( $r[0], self::NS . strtok( $r[1], '?' ), 'POST' === $r[0] ? '{}' : null, array_merge( $json, array( 'X-WP-Nonce' => 'bad' ) ) );
			$this->assertRefused( 403, 'rest_cookie_invalid_nonce', $res, "bad nonce: {$r[0]} {$r[1]}" );
		}
		wp_set_current_user( $this->user( '' ) );
		foreach ( $routes as $r ) {
			$res = $this->request( $r[0], self::NS . strtok( $r[1], '?' ), 'POST' === $r[0] ? '{}' : null, $json );
			$this->assertRefused( 404, 'not_found', $res, "no role: {$r[0]} {$r[1]}" );
		}
	}

	/**
	 * Changes must come from this site.
	 */
	public function test_writes_need_this_sites_origin() {
		wp_set_current_user( $this->user( 'editor' ) );
		$res = $this->post( '/tags/create', array( 'name' => 'Bug' ), array( 'Origin' => 'https://evil.example' ) );
		$this->assertRefused( 403, 'origin_not_allowed', $res );
		$res = $this->post( '/archive-done', array(), array( 'Origin' => '' ) );
		$this->assertRefused( 403, 'origin_not_allowed', $res );
	}

	// ---------------------------------------------------------------- column groups

	/**
	 * The team creates, renames, reorders, fills and deletes groups; deleting keeps the columns.
	 */
	public function test_team_manages_groups() {
		wp_set_current_user( $this->user( 'editor' ) );
		$a = $this->post( '/groups/create', array( 'name' => 'Review', 'position' => 1 ) );
		$this->assertSame( 201, $a->get_status() );
		$b = $this->post( '/groups/create', array( 'name' => 'Ship', 'position' => 2 ) );
		$ga = $a->get_data()['id'];
		$gb = $b->get_data()['id'];

		$this->assertSame( 200, $this->post( '/groups/' . $ga . '/update', array( 'name' => 'Checking' ) )->get_status() );
		$this->assertSame( 'Checking', Eh_Feedback_Store::get( 'column_groups', $ga )['name'] );
		$this->assertSame( 200, $this->post( '/group-moves', array( 'moves' => array( array( 'id' => $ga, 'position' => 9 ), array( 'id' => $gb, 'position' => 3 ) ) ) )->get_status() );
		$this->assertSame( 9, (int) Eh_Feedback_Store::get( 'column_groups', $ga )['position'] );

		$col = $this->stage( 'work' ); // 0.15.0: groups hold In progress columns only.
		$this->assertRefused( 409, 'fixed_column', $this->post( '/columns/' . $this->stage( 'new' )['id'] . '/group', array( 'group_id' => $ga ) ) );
		$this->assertSame( 200, $this->post( '/columns/' . $col['id'] . '/group', array( 'group_id' => $ga ) )->get_status() );
		$this->assertSame( $ga, Eh_Feedback_Store::get( 'columns', $col['id'] )['group_id'] );
		$this->assertSame( 200, $this->post( '/columns/' . $col['id'] . '/group', array( 'group_id' => null ) )->get_status() );
		$this->assertNull( Eh_Feedback_Store::get( 'columns', $col['id'] )['group_id'] );

		$this->post( '/columns/' . $col['id'] . '/group', array( 'group_id' => $ga ) );
		$this->assertSame( 200, $this->post( '/groups/' . $ga . '/delete', array() )->get_status() );
		$this->assertNull( Eh_Feedback_Store::get( 'column_groups', $ga ), 'group gone' );
		$kept = Eh_Feedback_Store::get( 'columns', $col['id'] );
		$this->assertNotNull( $kept, 'its column stays' );
		$this->assertNull( $kept['group_id'], 'the column is just not grouped any more' );

		$this->assertRefused( 400, 'invalid_name', $this->post( '/groups/create', array( 'name' => '   ', 'position' => 1 ) ) );
		$this->assertRefused( 404, 'not_found', $this->post( '/columns/' . $col['id'] . '/group', array( 'group_id' => wp_generate_uuid4() ) ), 'unknown group' );
	}

	/**
	 * A client sees the groups but cannot change them or the columns in them.
	 */
	public function test_client_cannot_change_groups() {
		$gid = Eh_Feedback_Store::insert( 'column_groups', array( 'project_id' => $this->project['id'], 'name' => 'Review', 'position' => 1 ) );
		$col = $this->column( false );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$board = $this->get( '/board' )->get_data();
		$this->assertSame( array( $gid ), array_column( $board['groups'], 'id' ), 'clients see the groups' );
		$this->assertRefused( 403, 'no_permission', $this->post( '/groups/create', array( 'name' => 'X', 'position' => 1 ) ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/groups/' . $gid . '/update', array( 'name' => 'X' ) ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/groups/' . $gid . '/delete', array() ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/group-moves', array( 'moves' => array( array( 'id' => $gid, 'position' => 5 ) ) ) ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/columns/' . $col['id'] . '/group', array( 'group_id' => $gid ) ) );
		$this->assertSame( 'Review', Eh_Feedback_Store::get( 'column_groups', $gid )['name'], 'unchanged' );
	}

	/**
	 * Folded state and "last looked" are personal: saved per person, never shown to anyone else.
	 */
	public function test_group_fold_is_personal() {
		$gid    = Eh_Feedback_Store::insert( 'column_groups', array( 'project_id' => $this->project['id'], 'name' => 'Review', 'position' => 1 ) );
		$client = $this->user( 'subscriber' );
		$team   = $this->user( 'editor' );

		wp_set_current_user( $client );
		$this->assertSame( 200, $this->post( '/groups/' . $gid . '/pref', array( 'collapsed' => true ) )->get_status(), 'a client may fold a group for themselves' );
		$this->assertSame( 200, $this->post( '/groups/' . $gid . '/pref', array( 'collapsed' => false ) )->get_status(), 'twice: no duplicate row' );
		$this->assertSame( 200, $this->post( '/groups/' . $gid . '/pref', array( 'collapsed' => true ) )->get_status() );
		$mine = $this->get( '/board' )->get_data()['prefs'];
		$this->assertCount( 1, $mine );
		$this->assertTrue( $mine[0]['collapsed'] );
		$this->assertSame( $gid, $mine[0]['group_id'] );

		wp_set_current_user( $team );
		$this->assertSame( array(), $this->get( '/board' )->get_data()['prefs'], 'the team member sees none of the client’s choices' );
		$this->assertRefused( 400, 'invalid_request', $this->post( '/groups/' . $gid . '/pref', array( 'collapsed' => 'yes' ) ) );
		$this->assertRefused( 404, 'not_found', $this->post( '/groups/' . wp_generate_uuid4() . '/pref', array( 'collapsed' => true ) ) );
	}

	// ---------------------------------------------------------------- tags

	/**
	 * Team: create, no duplicates, rename, assign, remove, delete. History records it.
	 */
	public function test_team_manages_tags_and_history_records_it() {
		wp_set_current_user( $this->user( 'editor' ) );
		$ticket = $this->ticket();
		$res    = $this->post( '/tags/create', array( 'name' => 'Urgent fix' ) );
		$this->assertSame( 201, $res->get_status() );
		$tag = $res->get_data()['id'];
		$this->assertRefused( 409, 'tag_exists', $this->post( '/tags/create', array( 'name' => 'urgent FIX' ) ), 'capitals do not count' );
		$this->assertRefused( 400, 'invalid_name', $this->post( '/tags/create', array( 'name' => str_repeat( 'x', 41 ) ) ) );

		$this->assertSame( 200, $this->post( '/tags/' . $tag . '/update', array( 'name' => 'Fix now' ) )->get_status() );
		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/tags/add', array( 'tag_id' => $tag ) )->get_status() );
		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/tags/add', array( 'tag_id' => $tag ) )->get_status(), 'adding twice is fine' );
		$this->assertSame( 1, $this->rows_of( 'ticket_tags', $ticket['id'] ) );
		$this->assertSame( array( 'tag_added' ), $this->actions( $ticket['id'] ), 'one history line, not two' );

		$board = $this->get( '/board' )->get_data();
		$this->assertSame( array( 'Fix now' ), array_column( $board['tags'], 'name' ) );
		$this->assertSame( array( array( 'ticket_id' => $ticket['id'], 'tag_id' => $tag ) ), $board['ticket_tags'] );

		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/tags/remove', array( 'tag_id' => $tag ) )->get_status() );
		$this->assertEquals( array( 'tag_added' => 1, 'tag_removed' => 1 ), array_count_values( $this->actions( $ticket['id'] ) ) );
		$this->post( '/tickets/' . $ticket['id'] . '/tags/add', array( 'tag_id' => $tag ) );
		$this->assertSame( 200, $this->post( '/tags/' . $tag . '/delete', array() )->get_status() );
		$this->assertSame( 0, $this->rows_of( 'ticket_tags', $ticket['id'] ), 'the tag left the ticket' );
		$this->assertEquals( array( 'tag_added' => 2, 'tag_removed' => 2 ), array_count_values( $this->actions( $ticket['id'] ) ), 'deleting the tag is in the history too' );
	}

	/**
	 * Clients read tags (only on tickets they may see) and cannot change any.
	 */
	public function test_clients_read_tags_but_never_change_them() {
		$a    = $this->user( 'subscriber' );
		$b    = $this->user( 'subscriber' );
		$mine = $this->ticket( array( 'reporter_id' => $a ) );
		$his  = $this->ticket( array( 'reporter_id' => $b ) );
		$tag  = Eh_Feedback_Store::insert( 'tags', array( 'project_id' => $this->project['id'], 'name' => 'Bug' ) );
		foreach ( array( $mine, $his ) as $t ) {
			Eh_Feedback_Store::insert( 'ticket_tags', array( 'ticket_id' => $t['id'], 'tag_id' => $tag ) );
		}
		// W6: a tag only on client B's ticket, and one on no ticket: client A never learns their names.
		$secret = Eh_Feedback_Store::insert( 'tags', array( 'project_id' => $this->project['id'], 'name' => 'Difficult client' ) );
		Eh_Feedback_Store::insert( 'ticket_tags', array( 'ticket_id' => $his['id'], 'tag_id' => $secret ) );
		Eh_Feedback_Store::insert( 'tags', array( 'project_id' => $this->project['id'], 'name' => 'Unused' ) );

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertSame( array( 'Bug', 'Difficult client', 'Unused' ), array_column( $this->get( '/board' )->get_data()['tags'], 'name' ), 'the team gets every tag to pick from' );

		wp_set_current_user( $a );
		$board = $this->get( '/board' )->get_data();
		$this->assertSame( array( 'Bug' ), array_column( $board['tags'], 'name' ), 'only tags on tickets the client may see' );
		$this->assertStringNotContainsString( 'Difficult', wp_json_encode( $board ) );
		$this->assertSame( array( $mine['id'] ), array_column( $board['ticket_tags'], 'ticket_id' ), 'no tag link of client B’s ticket' );

		$this->assertRefused( 403, 'no_permission', $this->post( '/tags/create', array( 'name' => 'Mine' ) ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/tags/' . $tag . '/update', array( 'name' => 'X' ) ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/tags/' . $tag . '/delete', array() ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/tickets/' . $mine['id'] . '/tags/remove', array( 'tag_id' => $tag ) ), 'own ticket, still not allowed' );
		$this->assertRefused( 404, 'not_found', $this->post( '/tickets/' . $his['id'] . '/tags/remove', array( 'tag_id' => $tag ) ), 'someone else’s ticket does not exist for them' );
		$this->assertSame( 1, $this->rows_of( 'ticket_tags', $mine['id'] ) );
		$this->assertSame( 2, $this->rows_of( 'ticket_tags', $his['id'] ), 'Bug + Difficult client, both still there' );
	}

	// ---------------------------------------------------------------- search

	/**
	 * Search finds title, text, answers and visible comments, and never what the person may not see.
	 */
	public function test_search_never_leaks() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$team   = $this->user( 'editor' );
		$mine   = $this->ticket( array( 'reporter_id' => $a, 'title' => 'Logo is blurry', 'body' => 'The header logo looks fuzzy' ) );
		$theirs = $this->ticket( array( 'reporter_id' => $b, 'title' => 'Zebra crossing', 'body' => 'Secret clientb text' ) );
		$secret = $this->ticket( array( 'reporter_id' => $a, 'visibility' => 'members', 'title' => 'Zebra internal', 'body' => 'internal' ) );
		$this->comment( $mine, $team, 'members', 'internal-only discussion about pricing' );
		$this->comment( $mine, $a, 'client', 'shared note about footer' );
		$this->comment( $theirs, $b, 'client', 'clientb comment' );

		wp_set_current_user( $a );
		$this->assertSame( array( $mine['id'] ), $this->ids( $this->get( '/search?q=logo' ) ), 'title + text' );
		$this->assertSame( array( $mine['id'] ), $this->ids( $this->get( '/search?q=footer' ) ), 'a shared comment' );
		$this->assertSame( array(), $this->ids( $this->get( '/search?q=pricing' ) ), 'a team-only comment is never found by a client' );
		$this->assertSame( array(), $this->ids( $this->get( '/search?q=zebra' ) ), 'neither client B’s ticket nor a team-only ticket' );
		$this->assertSame( array(), $this->ids( $this->get( '/search?q=clientb' ) ), 'nor client B’s comment' );

		$this->set_client_visibility( 'all_clients' );
		$this->assertSame( array( $theirs['id'] ), $this->ids( $this->get( '/search?q=zebra' ) ), 'all clients: B’s, but never the team-only one' );
		$this->assertSame( array(), $this->ids( $this->get( '/search?q=pricing' ) ), 'still no team-only comment' );

		wp_set_current_user( $team );
		$this->assertSame( array( $mine['id'] ), $this->ids( $this->get( '/search?q=pricing' ) ), 'the team finds team-only comments' );
		$this->assertSame( $this->sorted_ids( array( $theirs['id'], $secret['id'] ) ), $this->ids( $this->get( '/search?q=zebra' ) ) );
		$this->assertSame( array( $mine['id'] ), $this->ids( $this->get( '/search?q=logo+fuzzy' ) ), 'every word must match' );
		$this->assertSame( array(), $this->ids( $this->get( '/search?q=logo+zebra' ) ) );
	}

	/**
	 * Sorted copy of IDs.
	 *
	 * @param string[] $ids IDs.
	 * @return string[]
	 */
	private function sorted_ids( array $ids ) {
		sort( $ids );
		return $ids;
	}

	/**
	 * Archived tickets are searched; answers and the text change too; LIKE wildcards are plain text.
	 */
	public function test_search_covers_archived_answers_and_treats_wildcards_as_text() {
		wp_set_current_user( $this->user( 'editor' ) );
		$old  = $this->ticket(
			array(
				'title'          => 'Old thing',
				'archived_at'    => Eh_Feedback_Store::now(),
				'custom_fields'  => (string) wp_json_encode( array( 'steps' => 'press the purple button' ) ),
				'content_before' => 'Welcome home',
				'content_after'  => 'Welcome back',
			)
		);
		$this->ticket( array( 'title' => '100% done' ) );
		$this->ticket( array( 'title' => 'Nothing' ) );
		$this->assertSame( array( $old['id'] ), $this->ids( $this->get( '/search?q=purple' ) ), 'answers, archived included' );
		$this->assertSame( array( $old['id'] ), $this->ids( $this->get( '/search?q=back' ) ), 'the text change' );
		$this->assertCount( 1, $this->get( '/search?q=%25' )->get_data(), '% matches only a real percent sign' );
		$this->assertCount( 0, $this->get( '/search?q=_' )->get_data(), '_ is not "any letter"' );
		$this->assertSame( array(), $this->get( '/search?q=' )->get_data() );
		$this->assertSame( array(), $this->get( '/search' )->get_data() );
	}

	// ---------------------------------------------------------------- archive, auto-archive, delete

	/**
	 * Team archives and brings back; the archived list respects visibility; clients cannot archive.
	 */
	public function test_archive_and_restore() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$mine   = $this->ticket( array( 'reporter_id' => $a ) );
		$theirs = $this->ticket( array( 'reporter_id' => $b ) );

		wp_set_current_user( $a );
		$this->assertRefused( 403, 'no_permission', $this->post( '/tickets/' . $mine['id'] . '/archive', array( 'archived' => true ) ) );
		$this->assertRefused( 404, 'not_found', $this->post( '/tickets/' . $theirs['id'] . '/archive', array( 'archived' => true ) ) );

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertSame( 200, $this->post( '/tickets/' . $mine['id'] . '/archive', array( 'archived' => true ) )->get_status() );
		$this->assertSame( 200, $this->post( '/tickets/' . $theirs['id'] . '/archive', array( 'archived' => true ) )->get_status() );
		$this->assertSame( 'archived_at', $this->actions( $mine['id'] )[0] );
		$this->assertNotEmpty( Eh_Feedback_Store::get( 'tickets', $mine['id'] )['archived_at'] );
		$this->assertSame( $this->sorted_ids( array( $mine['id'], $theirs['id'] ) ), $this->ids( $this->get( '/archived' ) ) );
		$this->assertSame( array(), $this->get( '/board' )->get_data()['tickets'], 'archived tickets leave the board' );

		wp_set_current_user( $a );
		$this->assertSame( array( $mine['id'] ), $this->ids( $this->get( '/archived' ) ), 'a client lists only their own archived ticket' );

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertSame( 200, $this->post( '/tickets/' . $mine['id'] . '/archive', array( 'archived' => false ) )->get_status() );
		$this->assertNull( Eh_Feedback_Store::get( 'tickets', $mine['id'] )['archived_at'] );
		$this->assertRefused( 400, 'invalid_request', $this->post( '/tickets/' . $mine['id'] . '/archive', array( 'archived' => 'yes' ) ) );
	}

	/**
	 * Auto-archive: only Done tickets older than N days that are not waiting for sign-off; team only.
	 */
	public function test_auto_archive() {
		global $wpdb;
		$done  = $this->column( true );
		$open  = $this->column( false );
		$old   = $this->ticket( array( 'column_id' => $done['id'] ) );
		$wait  = $this->ticket( array( 'column_id' => $done['id'], 'signoff' => 'pending' ) );
		$fresh = $this->ticket( array( 'column_id' => $done['id'] ) );
		$inbox = $this->ticket( array( 'column_id' => $open['id'] ) );
		$ago   = gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS );
		foreach ( array( $old, $wait, $inbox ) as $t ) {
			$wpdb->update( Eh_Feedback_Schema::table( 'tickets' ), array( 'created_at' => $ago ), array( 'id' => $t['id'] ) );
		}

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertSame( 0, $this->post( '/archive-done', array() )->get_data()['archived'], 'no setting: nothing happens' );
		Eh_Feedback_Store::update( 'projects', $this->project['id'], array( 'archive_after_days' => 7 ) );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 403, 'no_permission', $this->post( '/archive-done', array() ) );

		wp_set_current_user( $this->user( 'editor' ) );
		$this->assertSame( 1, $this->post( '/archive-done', array() )->get_data()['archived'] );
		$this->assertNotEmpty( Eh_Feedback_Store::get( 'tickets', $old['id'] )['archived_at'], 'old Done ticket archived' );
		$this->assertEmpty( Eh_Feedback_Store::get( 'tickets', $wait['id'] )['archived_at'], 'still waiting for the client: stays' );
		$this->assertEmpty( Eh_Feedback_Store::get( 'tickets', $fresh['id'] )['archived_at'], 'recent: stays' );
		$this->assertEmpty( Eh_Feedback_Store::get( 'tickets', $inbox['id'] )['archived_at'], 'not in a Done column: stays' );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id = %s AND action = %s', Eh_Feedback_Schema::table( 'activity' ), $old['id'], 'archived_at' ), ARRAY_A );
		$this->assertNull( $row['actor_id'], 'history says "archived automatically" (no person)' );
		$this->assertSame( 0, $this->post( '/archive-done', array() )->get_data()['archived'], 'second run: nothing left' );
	}

	/**
	 * The owner's "archive after" days are saved from the settings page and cleaned.
	 */
	public function test_settings_page_saves_archive_days() {
		Eh_Feedback_Admin::apply( array(), array(), 'own', '14' );
		$this->assertSame( 14, (int) Eh_Feedback_Store::default_project()['archive_after_days'] );
		Eh_Feedback_Admin::apply( array(), array(), 'own', null );
		$this->assertSame( 14, (int) Eh_Feedback_Store::default_project()['archive_after_days'], 'not sent: unchanged' );
		Eh_Feedback_Admin::apply( array(), array(), 'own', 'abc' );
		$this->assertNull( Eh_Feedback_Store::default_project()['archive_after_days'], 'junk = never' );
		Eh_Feedback_Admin::apply( array(), array(), 'own', '99999' );
		$this->assertNull( Eh_Feedback_Store::default_project()['archive_after_days'], 'out of range = never' );
		Eh_Feedback_Admin::apply( array(), array(), 'own', '' );
		$this->assertNull( Eh_Feedback_Store::default_project()['archive_after_days'] );
	}

	/**
	 * Delete removes the ticket and everything of it, screenshot file included; only the team.
	 */
	public function test_delete_ticket_removes_everything() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$team   = $this->user( 'editor' );
		$stored = Eh_Feedback_Files::store( $this->png(), 'image/png' );
		$this->made_files[] = $stored;
		$ticket = $this->ticket( array( 'reporter_id' => $a, 'screenshot_file' => $stored ) );
		$other  = $this->ticket( array( 'reporter_id' => $b ) );
		$cid    = $this->comment( $ticket, $team, 'client', 'hi @team' );
		Eh_Feedback_Store::insert( 'mentions', array( 'comment_id' => $cid, 'user_id' => $team ) );
		Eh_Feedback_Store::insert( 'ticket_contacts', array( 'ticket_id' => $ticket['id'], 'name' => 'G', 'email' => 'g@example.com' ) );
		Eh_Feedback_Store::insert( 'notifications', array( 'user_id' => $team, 'ticket_id' => $ticket['id'], 'kind' => 'assigned' ) );
		Eh_Feedback_Store::insert( 'ticket_reads', array( 'user_id' => $team, 'ticket_id' => $ticket['id'], 'seen_at' => Eh_Feedback_Store::now() ) );
		$this->comment( $other, $b, 'client', 'keep me' );
		$path = Eh_Feedback_Files::path( $stored );
		$this->assertNotSame( '', $path );

		wp_set_current_user( $a );
		$this->assertRefused( 403, 'no_permission', $this->post( '/tickets/' . $ticket['id'] . '/delete', array() ), 'a client cannot delete even their own' );
		$this->assertRefused( 404, 'not_found', $this->post( '/tickets/' . $other['id'] . '/delete', array() ) );
		$this->assertNotNull( Eh_Feedback_Store::get( 'tickets', $ticket['id'] ) );

		wp_set_current_user( $team );
		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/delete', array() )->get_status() );
		$this->assertNull( Eh_Feedback_Store::get( 'tickets', $ticket['id'] ) );
		foreach ( array( 'comments', 'activity', 'ticket_contacts', 'notifications', 'ticket_reads', 'ticket_tags' ) as $table ) {
			$this->assertSame( 0, $this->rows_of( $table, $ticket['id'] ), $table );
		}
		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE comment_id = %s', Eh_Feedback_Schema::table( 'mentions' ), $cid ) ), 'mentions' );
		$this->assertSame( '', Eh_Feedback_Files::path( $stored ), 'the screenshot file is gone' );
		$this->assertSame( 1, $this->rows_of( 'comments', $other['id'] ), 'another ticket is untouched' );
		$this->assertRefused( 404, 'not_found', $this->post( '/tickets/' . $ticket['id'] . '/delete', array() ), 'twice' );
	}

	// ---------------------------------------------------------------- history

	/**
	 * Clients read the history of tickets they may see, never of others.
	 */
	public function test_history_follows_ticket_visibility() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$mine   = $this->ticket( array( 'reporter_id' => $a ) );
		$theirs = $this->ticket( array( 'reporter_id' => $b ) );
		wp_set_current_user( $this->user( 'editor' ) );
		$this->post( '/tickets/' . $mine['id'] . '/update', array( 'priority' => 'high' ) );
		$this->post( '/tickets/' . $mine['id'] . '/archive', array( 'archived' => true ) );
		$this->assertEqualsCanonicalizing( array( 'archived_at', 'priority' ), $this->actions( $mine['id'] ) );

		wp_set_current_user( $a );
		$res = $this->get( '/tickets/' . $mine['id'] . '/activity' );
		$this->assertEqualsCanonicalizing( array( 'archived_at', 'priority' ), array_column( $res->get_data(), 'action' ) );
		$this->assertRefused( 404, 'not_found', $this->get( '/tickets/' . $theirs['id'] . '/activity' ) );
		Eh_Feedback_Store::update( 'tickets', $mine['id'], array( 'visibility' => 'members' ) );
		$this->assertRefused( 404, 'not_found', $this->get( '/tickets/' . $mine['id'] . '/activity' ), 'team-only: gone for the client' );
	}

	// ---------------------------------------------------------------- mentions

	/**
	 * Only people who could read that very comment may be mentioned; the whole comment is refused otherwise.
	 */
	public function test_mentions_follow_who_can_read_the_comment() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$team   = $this->user( 'editor' );
		$team2  = $this->user( 'editor' );
		$ticket = $this->ticket( array( 'reporter_id' => $a ) );
		$url    = '/tickets/' . $ticket['id'] . '/comments/add';
		$this->set_client_visibility( 'all_clients' );

		wp_set_current_user( $team );
		$res = $this->post( $url, array( 'body' => 'FYI', 'visibility' => 'members', 'mentions' => array( (string) $a ) ) );
		$this->assertRefused( 400, 'invalid_mention', $res, 'a client cannot be mentioned in a team-only comment' );
		$this->assertSame( 0, $this->rows_of( 'comments', $ticket['id'] ), 'no comment saved' );
		$res = $this->post( $url, array( 'body' => 'FYI', 'visibility' => 'client', 'mentions' => array( 999999 ) ) );
		$this->assertRefused( 400, 'invalid_mention', $res, 'a person who does not exist' );
		$res = $this->post( $url, array( 'body' => 'FYI', 'visibility' => 'client', 'mentions' => 'everyone' ) );
		$this->assertRefused( 400, 'invalid_mention', $res, 'not a list' );
		$res = $this->post( $url, array( 'body' => 'FYI', 'visibility' => 'client', 'mentions' => array_fill( 0, 21, $team2 ) ) );
		$this->assertRefused( 400, 'invalid_mention', $res, 'too many' );

		$res = $this->post( $url, array( 'body' => 'Look', 'visibility' => 'members', 'mentions' => array( $team2, (string) $team, $team2 ) ) );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) . ' (yourself and duplicates are ignored)' );
		$this->assertCount( 1, $this->bell( $team2 ) );
		$this->assertSame( 'mentioned', $this->bell( $team2 )[0]['kind'] );
		wp_set_current_user( $team );
		$this->assertCount( 0, $this->bell( $team ), 'not notified about yourself' );

		wp_set_current_user( $team );
		$res = $this->post( $url, array( 'body' => 'Hi client', 'visibility' => 'client', 'mentions' => array( (string) $a ) ) );
		$this->assertSame( 201, $res->get_status(), 'a client may be mentioned in a shared comment' );
		$this->assertSame( 'mentioned', $this->bell( $a )[0]['kind'] );

		wp_set_current_user( $a );
		$res = $this->post( $url, array( 'body' => 'Hi B', 'visibility' => 'client', 'mentions' => array( (string) $b ) ) );
		$this->assertRefused( 400, 'invalid_mention', $res, 'a client cannot mention another client' );
		$res = $this->post( $url, array( 'body' => 'Hi team', 'visibility' => 'client', 'mentions' => array( (string) $team ) ) );
		$this->assertSame( 201, $res->get_status() );
		$res = $this->post( $url, array( 'body' => 'Hi team', 'visibility' => 'members', 'mentions' => array() ) );
		$this->assertRefused( 403, 'no_permission', $res, 'a client still cannot post team-only' );
	}

	/**
	 * W6: if saving the mentions fails halfway, the comment and every mention saved so far are
	 * removed (before, the first mentions stayed behind, pointing at a deleted comment), and nobody
	 * is notified.
	 */
	public function test_failed_mentions_leave_nothing_behind() {
		global $wpdb;
		$team   = $this->user( 'editor' );
		$team2  = $this->user( 'editor' );
		$team3  = $this->user( 'editor' );
		$ticket = $this->ticket();
		$table  = Eh_Feedback_Schema::table( 'mentions' );
		$seen   = 0;
		$break  = static function ( $query ) use ( $table, &$seen ) {
			if ( 0 === strpos( ltrim( $query ), 'INSERT INTO `' . $table . '`' ) && 2 === ++$seen ) {
				return 'INSERT INTO `' . $table . '` (no_such_column) VALUES (1)'; // The second mention fails.
			}
			return $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );
		wp_set_current_user( $team );
		$res = $this->post( '/tickets/' . $ticket['id'] . '/comments/add', array( 'body' => 'Both of you', 'visibility' => 'members', 'mentions' => array( $team2, $team3 ) ) );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame( 2, $seen, 'the first mention was saved, the second failed' );
		$this->assertRefused( 500, 'database_error', $res );
		$this->assertSame( 0, $this->rows_of( 'comments', $ticket['id'] ), 'no comment' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ), 'no mention left behind' );
		$this->assertCount( 0, $this->bell( $team2 ), 'nobody notified' );
	}

	/**
	 * Who is offered for @mentions, and which mentions a person is shown.
	 */
	public function test_mentionable_and_mentions_lists_never_leak() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$team   = $this->user( 'editor' );
		$ticket = $this->ticket( array( 'reporter_id' => $a ) );
		$this->set_client_visibility( 'all_clients' );
		$shared  = $this->comment( $ticket, $team, 'client', 'shared' );
		$private = $this->comment( $ticket, $team, 'members', 'private' );
		Eh_Feedback_Store::insert( 'mentions', array( 'comment_id' => $shared, 'user_id' => $team ) );
		Eh_Feedback_Store::insert( 'mentions', array( 'comment_id' => $private, 'user_id' => $team ) );
		$names = static function ( $res ) {
			$ids = array_column( $res->get_data(), 'user_id' );
			sort( $ids );
			return $ids;
		};

		wp_set_current_user( $team );
		$res = $this->get( '/tickets/' . $ticket['id'] . '/mentionable?visibility=members' );
		$this->assertNotContains( (string) $a, $names( $res ), 'team-only comment: no clients offered' );
		$this->assertNotContains( (string) $team, $names( $res ), 'never yourself' );
		$res = $this->get( '/tickets/' . $ticket['id'] . '/mentionable?visibility=client' );
		$this->assertContains( (string) $a, $names( $res ) );
		$this->assertContains( (string) $b, $names( $res ), 'all clients: they could read a shared comment' );
		$this->assertArrayNotHasKey( 'email', $res->get_data()[0] );

		wp_set_current_user( $a );
		$res = $this->get( '/tickets/' . $ticket['id'] . '/mentionable?visibility=client' );
		$this->assertContains( (string) $team, $names( $res ), 'a client is offered the team' );
		$this->assertNotContains( (string) $b, $names( $res ), 'but never another client' );
		$this->assertNotContains( (string) $a, $names( $res ), 'nor themselves' );
		$this->assertSame( array(), $this->get( '/tickets/' . $ticket['id'] . '/mentionable?visibility=members' )->get_data(), 'a client cannot post team-only, so nobody is offered' );
		$list = $this->get( '/mentions?ids=' . $shared . ',' . $private )->get_data();
		$this->assertSame( array( $shared ), array_column( $list, 'comment_id' ), 'mentions of a team-only comment are hidden' );

		Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'visibility' => 'members' ) );
		$this->assertSame( array(), $this->get( '/mentions?ids=' . $shared )->get_data(), 'no access to the ticket: nothing' );
		$this->assertRefused( 404, 'not_found', $this->get( '/tickets/' . $ticket['id'] . '/mentionable?visibility=client' ) );

		wp_set_current_user( $team );
		$this->assertCount( 2, $this->get( '/mentions?ids=' . $shared . ',' . $private )->get_data(), 'the team sees both' );
		$this->assertSame( array(), $this->get( '/mentions?ids=not-an-id,' . wp_generate_uuid4() )->get_data() );
	}

	// ---------------------------------------------------------------- notifications

	/**
	 * Assign / review: the person is told, never yourself. Only your own bell, only your own "read".
	 */
	public function test_assign_and_review_notify_and_bells_are_private() {
		$team1  = $this->user( 'editor' );
		$team2  = $this->user( 'editor' );
		$ticket = $this->ticket();

		wp_set_current_user( $team1 );
		$this->post( '/tickets/' . $ticket['id'] . '/update', array( 'assignee_id' => (string) $team2, 'reviewer_id' => (string) $team1 ) );
		$this->assertCount( 0, $this->bell( $team1 ), 'asking yourself to review tells nobody' );
		$mine = $this->bell( $team2 );
		$this->assertSame( array( 'assigned' ), array_column( $mine, 'kind' ) );
		$this->assertSame( (string) $team1, $mine[0]['actor_id'] );
		$this->assertSame( 'EH', $mine[0]['ticket']['project']['ticket_prefix'] );
		$this->assertSame( (int) $ticket['number'], $mine[0]['ticket']['number'] );

		wp_set_current_user( $team2 );
		$this->assertSame( 1, $this->get( '/notifications/count' )->get_data()['count'] );
		wp_set_current_user( $team1 );
		$this->post( '/notifications/read', array( 'id' => $mine[0]['id'] ) ); // Someone else's: nothing happens.
		wp_set_current_user( $team2 );
		$this->assertSame( 1, $this->get( '/notifications/count' )->get_data()['count'], 'cannot mark another person’s as read' );
		$this->assertSame( 200, $this->post( '/notifications/read', array( 'id' => $mine[0]['id'] ) )->get_status() );
		$this->assertSame( 0, $this->get( '/notifications/count' )->get_data()['count'] );
		$this->assertRefused( 400, 'invalid_request', $this->post( '/notifications/read', array( 'id' => 'nope' ) ) );

		wp_set_current_user( $team1 );
		$this->post( '/tickets/' . $ticket['id'] . '/update', array( 'reviewer_id' => (string) $team2 ) );
		wp_set_current_user( $team2 );
		$this->assertSame( 1, $this->get( '/notifications/count' )->get_data()['count'] );
		$this->assertSame( 200, $this->post( '/notifications/read', array() )->get_status(), 'mark all read' );
		$this->assertSame( 0, $this->get( '/notifications/count' )->get_data()['count'] );
	}

	/**
	 * A notification disappears (and stops counting) when the person loses access to its ticket.
	 */
	public function test_notification_disappears_when_access_is_lost() {
		$client = $this->user( 'subscriber' );
		$team   = $this->user( 'editor' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		wp_set_current_user( $team );
		$this->post( '/tickets/' . $ticket['id'] . '/comments/add', array( 'body' => 'Hi', 'visibility' => 'client', 'mentions' => array( (string) $client ) ) );
		$this->assertCount( 1, $this->bell( $client ) );

		Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'visibility' => 'members' ) );
		$this->assertCount( 0, $this->bell( $client ), 'ticket became team-only' );
		wp_set_current_user( $client );
		$this->assertSame( 0, $this->get( '/notifications/count' )->get_data()['count'], 'and it no longer counts' );

		Eh_Feedback_Store::update( 'tickets', $ticket['id'], array( 'visibility' => 'client' ) );
		$this->assertCount( 1, $this->bell( $client ), 'access back: it is back' );
		$this->map_roles( array( 'subscriber' => 'none' ) );
		wp_set_current_user( $client );
		$this->assertRefused( 404, 'not_found', $this->get( '/notifications' ), 'no access at all' );
	}

	/**
	 * Notifications cannot reach someone who cannot see the ticket (it would reveal it exists).
	 */
	public function test_notify_skips_people_who_cannot_see_the_ticket() {
		$client = $this->user( 'subscriber' );
		$other  = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		Eh_Feedback_Features::notify( $other, $ticket, 'mentioned', 0 );
		$this->assertCount( 0, $this->bell( $other ) );
		Eh_Feedback_Features::notify( $client, $ticket, 'mentioned', $client );
		$this->assertCount( 0, $this->bell( $client ), 'never about yourself' );
		Eh_Feedback_Features::notify( $client, $ticket, 'something-else', 0 );
		$this->assertCount( 0, $this->bell( $client ), 'only known kinds' );
	}

	/**
	 * New feedback from a client tells the team (not the client, not other clients); the sign-off
	 * decision of a client tells the assignee.
	 */
	public function test_new_client_ticket_and_signoff_notify_the_team() {
		$client = $this->user( 'subscriber' );
		$other  = $this->user( 'subscriber' );
		$team1  = $this->user( 'editor' );
		$team2  = $this->user( 'editor' );

		wp_set_current_user( $client );
		$res = $this->post_ticket( $this->body() );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( array( 'new_client_ticket' ), array_column( $this->bell( $team1 ), 'kind' ) );
		$this->assertSame( array( 'new_client_ticket' ), array_column( $this->bell( $team2 ), 'kind' ) );
		$this->assertCount( 0, $this->bell( $client ) );
		$this->assertCount( 0, $this->bell( $other ) );

		wp_set_current_user( $team1 );
		$this->post_ticket( $this->body() );
		$this->assertCount( 1, $this->bell( $team1 ), 'a team member’s own ticket tells nobody' );
		$this->assertCount( 1, $this->bell( $team2 ) );

		$ticket = $this->ticket( array( 'reporter_id' => $client, 'column_id' => $this->column( true )['id'], 'signoff' => 'pending', 'assignee_id' => $team2 ) );
		wp_set_current_user( $client );
		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/signoff', array( 'decision' => 'approved' ) )->get_status() );
		$kinds = array_column( $this->bell( $team2 ), 'kind' );
		$this->assertContains( 'approved', $kinds );
		$this->assertNotContains( 'approved', array_column( $this->bell( $team1 ), 'kind' ), 'only the assignee when there is one' );
	}

	// ---------------------------------------------------------------- unread dots

	/**
	 * A change or comment by someone else = blue dot until you open it; own actions and team-only
	 * comments (for a client) never light it.
	 */
	public function test_unread_dots() {
		$client = $this->user( 'subscriber' );
		$team   = $this->user( 'editor' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$old    = '2020-01-01 00:00:00';
		update_user_meta( $client, Eh_Feedback_Features::UNREAD_SINCE_META, $old );
		update_user_meta( $team, Eh_Feedback_Features::UNREAD_SINCE_META, $old );

		wp_set_current_user( $client );
		$this->assertSame( array(), $this->get( '/board' )->get_data()['unread'], 'nothing new' );

		$this->comment( $ticket, $team, 'members', 'team-only note' );
		$this->assertSame( array(), $this->get( '/board' )->get_data()['unread'], 'a team-only comment never lights a client’s dot' );
		$this->comment( $ticket, $team, 'client', 'for you' );
		$this->assertSame( array( $ticket['id'] ), $this->get( '/board' )->get_data()['unread'] );

		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/seen', array() )->get_status() );
		$this->assertSame( 200, $this->post( '/tickets/' . $ticket['id'] . '/seen', array() )->get_status(), 'twice: no duplicate row' );
		$this->assertSame( array(), $this->get( '/board' )->get_data()['unread'], 'opened: dot gone' );

		$this->comment( $ticket, $client, 'client', 'my own comment' );
		$this->assertSame( array(), $this->get( '/board' )->get_data()['unread'], 'own comments never light your dot' );

		global $wpdb;
		$wpdb->update( Eh_Feedback_Schema::table( 'comments' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ), array( 'author_id' => $team, 'visibility' => 'client' ) );
		$this->assertSame( array( $ticket['id'] ), $this->get( '/board' )->get_data()['unread'], 'something newer than the last look' );

		wp_set_current_user( $team );
		$this->assertSame( array( $ticket['id'] ), $this->get( '/board' )->get_data()['unread'], 'the team sees the client’s new comment as new' );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 404, 'not_found', $this->post( '/tickets/' . $ticket['id'] . '/seen', array() ), 'cannot mark a ticket you cannot see' );
	}

	/**
	 * Old tickets do not all show a dot the first time someone opens the board.
	 */
	public function test_first_board_load_starts_the_clock() {
		$team = $this->user( 'editor' );
		$t    = $this->ticket();
		$this->comment( $t, $this->user( 'editor' ), 'members', 'before you ever looked' );
		wp_set_current_user( $team );
		$this->assertSame( array(), $this->get( '/board' )->get_data()['unread'] );
		$this->assertNotEmpty( get_user_option( Eh_Feedback_Features::UNREAD_SINCE_META, $team ) );
	}

	// ---------------------------------------------------------------- ticket types + diff

	/**
	 * The ticket shows its type, the answers and the before/after text for the people who may see it.
	 */
	public function test_ticket_detail_has_type_answers_and_text_change() {
		$a      = $this->user( 'subscriber' );
		$ticket = $this->ticket(
			array(
				'reporter_id'    => $a,
				'custom_fields'  => (string) wp_json_encode( array( 'steps' => 'Click the logo' ) ),
				'content_before' => 'Old words',
				'content_after'  => 'New words',
			)
		);
		wp_set_current_user( $a );
		$data = $this->get( '/tickets/' . $ticket['id'] )->get_data();
		$this->assertSame( $ticket['type_id'], $data['type_id'] );
		$this->assertSame( 'Click the logo', $data['custom_fields']->steps );
		$this->assertSame( 'Old words', $data['content_before'] );
		$this->assertSame( 'New words', $data['content_after'] );
		$types = $this->get( '/board' )->get_data()['types'];
		$this->assertContains( $ticket['type_id'], array_column( $types, 'id' ) );
	}

	// ---------------------------------------------------------------- email subject

	/**
	 * The "follow your feedback" emails carry the ticket code in the subject.
	 */
	public function test_guest_email_subject_has_the_ticket_code() {
		$this->guests( true );
		reset_phpmailer_instance();
		$res = $this->post_ticket( $this->guest_body() );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$mails = tests_retrieve_phpmailer_instance()->mock_sent;
		$this->assertNotEmpty( $mails );
		$code = Eh_Feedback_Links::ticket_code( $this->ticket_by_number( 1 ) );
		$this->assertStringContainsString( 'Follow your feedback ' . $code, $mails[0]['subject'] );
		reset_phpmailer_instance();
	}
}
