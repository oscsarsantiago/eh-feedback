<?php
/**
 * Editing a ticket's text and comments (0.9.0): who may edit what, the 404 for anything not
 * visible, the stored format, "edited" times and the history (old and new text kept; a
 * team-only comment's edits never reach a client).
 *
 * @package EhFeedback
 */

/**
 * Text and comment edits.
 */
class Test_Eh_Edits extends Eh_Rest_Test_Case {

	const NS = '/eh-feedback/v1';

	/**
	 * POST JSON as the current user.
	 *
	 * @param string $route Route after the namespace.
	 * @param mixed  $data  Array (encoded here) or raw string.
	 * @return WP_REST_Response
	 */
	private function post( $route, $data ) {
		return $this->request( 'POST', self::NS . $route, is_string( $data ) ? $data : (string) wp_json_encode( $data ), array( 'Content-Type' => 'application/json' ) );
	}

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
	 * Edit a ticket's text.
	 *
	 * @param array<string,mixed> $ticket Ticket.
	 * @param string              $text   New text.
	 * @return WP_REST_Response
	 */
	private function edit_ticket( $ticket, $text ) {
		return $this->post(
			'/tickets/' . $ticket['id'] . '/text',
			array(
				'body'   => $text,
				'format' => 'md',
			)
		);
	}

	/**
	 * Edit a comment.
	 *
	 * @param array<string,mixed> $ticket Ticket.
	 * @param string              $cid    Comment ID.
	 * @param string              $text   New text.
	 * @return WP_REST_Response
	 */
	private function edit_comment( $ticket, $cid, $text ) {
		return $this->post(
			'/tickets/' . $ticket['id'] . '/comments/' . $cid . '/update',
			array(
				'body'   => $text,
				'format' => 'md',
			)
		);
	}

	/**
	 * Body of a stored row.
	 *
	 * @param string $table Table.
	 * @param string $id    Row ID.
	 * @return string
	 */
	private function body_of( $table, $id ) {
		return (string) Eh_Feedback_Store::get( $table, $id )['body'];
	}

	/**
	 * The reporter and the team edit a ticket's text; other clients get 404 (not theirs) or 403
	 * (visible to all clients, but not theirs); guests' tickets are team-only for editing.
	 */
	public function test_who_may_edit_ticket_text() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$mine   = $this->ticket(
			array(
				'reporter_id' => $a,
				'body'        => 'Old text',
			)
		);
		$guest  = $this->ticket( array( 'body' => 'From a guest' ) );

		wp_set_current_user( $a );
		$res = $this->edit_ticket( $mine, '**New** text' );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( '**New** text', $res->get_data()['body'] );
		$this->assertSame( 'md', $res->get_data()['body_format'] );
		$this->assertNotNull( $res->get_data()['edited_at'], 'shown as edited' );
		$this->assertRefused( 404, 'not_found', $this->edit_ticket( $guest, 'mine now' ), 'a guest ticket is not theirs' );

		wp_set_current_user( $b );
		$this->assertRefused( 404, 'not_found', $this->edit_ticket( $mine, 'hacked' ), "another client's ticket is not found" );
		$this->set_client_visibility( 'all_clients' );
		$this->assertRefused( 403, 'no_permission', $this->edit_ticket( $mine, 'hacked' ), 'seeing it is not owning it' );
		$this->assertRefused( 403, 'no_permission', $this->edit_ticket( $guest, 'hacked' ), 'nobody owns a guest ticket' );
		$this->set_client_visibility( 'own' );

		wp_set_current_user( $editor );
		$this->assertSame( 200, $this->edit_ticket( $guest, 'Tidied by the team' )->get_status() );
		$this->assertSame( 200, $this->edit_ticket( $mine, 'Team edit' )->get_status() );
		$this->assertSame( 'Team edit', $this->body_of( 'tickets', $mine['id'] ) );

		// Made team-only: the reporter can no longer see it, so no longer edit it.
		Eh_Feedback_Store::update( 'tickets', $mine['id'], array( 'visibility' => 'members' ) );
		wp_set_current_user( $a );
		$this->assertRefused( 404, 'not_found', $this->edit_ticket( $mine, 'back' ) );
		$this->assertSame( 'Team edit', $this->body_of( 'tickets', $mine['id'] ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->edit_ticket( $guest, 'x' )->get_status(), 'logged out' );
		$this->assertSame( 'Tidied by the team', $this->body_of( 'tickets', $guest['id'] ) );
	}

	/**
	 * Authors edit their own comments; owners any comment; editors not other people's; clients
	 * never reach a team-only comment (404) or someone else's comment (403).
	 */
	public function test_who_may_edit_comments() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$owner  = $this->user( 'administrator' );
		$this->set_client_visibility( 'all_clients' );
		$t        = $this->ticket( array( 'reporter_id' => $a ) );
		$a_note   = $this->comment( $t, $a, 'client', 'From A' );
		$b_note   = $this->comment( $t, $b, 'client', 'From B' );
		$team     = $this->comment( $t, $editor, 'members', 'Team secret' );
		$ed_pub   = $this->comment( $t, $editor, 'client', 'Editor to client' );
		$own_team = $this->comment( $t, $owner, 'members', 'Owner note' );

		wp_set_current_user( $a );
		$res = $this->edit_comment( $t, $a_note, 'From A, *edited*' );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'From A, *edited*', $res->get_data()['body'] );
		$this->assertSame( 'md', $res->get_data()['body_format'] );
		$this->assertSame( 'client', $res->get_data()['visibility'], 'visibility unchanged' );
		$this->assertNotNull( $res->get_data()['edited_at'] );
		$this->assertRefused( 403, 'no_permission', $this->edit_comment( $t, $b_note, 'x' ), "another client's comment" );
		$this->assertRefused( 403, 'no_permission', $this->edit_comment( $t, $ed_pub, 'x' ), "the team's comment" );
		$this->assertRefused( 404, 'not_found', $this->edit_comment( $t, $team, 'x' ), 'a team-only comment does not exist for a client' );
		$this->assertRefused( 404, 'not_found', $this->edit_comment( $t, wp_generate_uuid4(), 'x' ) );

		wp_set_current_user( $editor );
		$this->assertSame( 200, $this->edit_comment( $t, $team, 'Team secret v2' )->get_status() );
		$this->assertRefused( 403, 'no_permission', $this->edit_comment( $t, $a_note, 'x' ), 'editors only edit their own comments' );
		$this->assertRefused( 403, 'no_permission', $this->edit_comment( $t, $own_team, 'x' ) );

		wp_set_current_user( $owner );
		$this->assertSame( 200, $this->edit_comment( $t, $b_note, 'Cleaned up by the owner' )->get_status(), 'owners may edit any comment' );
		$this->assertSame( 200, $this->edit_comment( $t, $team, 'Team secret v3' )->get_status() );

		$this->assertSame( 'Cleaned up by the owner', $this->body_of( 'comments', $b_note ) );
		$this->assertSame( 'Editor to client', $this->body_of( 'comments', $ed_pub ) );
		$this->assertSame( 'Team secret v3', $this->body_of( 'comments', $team ) );

		// A comment of another ticket cannot be edited through this one.
		$other = $this->ticket( array( 'reporter_id' => $a ) );
		$this->assertRefused( 404, 'not_found', $this->edit_comment( $other, $team, 'x' ) );

		// Owner who cannot see the ticket at all: impossible (owners see everything), but a client
		// with a role removed loses everything.
		$u = new WP_User( $a );
		$u->set_role( '' );
		Eh_Feedback_Permissions::flush();
		wp_set_current_user( $a );
		$this->assertSame( 404, $this->edit_comment( $t, $a_note, 'x' )->get_status() );
	}

	/**
	 * Board cards: comment totals and unread counts per person, in the board answer. A client never
	 * counts a team-only comment; your own comments are never "unread"; opening the ticket clears it.
	 */
	public function test_board_comment_counts() {
		global $wpdb;
		$a  = $this->user( 'subscriber' );
		$b  = $this->user( 'subscriber' );
		$ed = $this->user( 'editor' );
		foreach ( array( $a, $b, $ed ) as $u ) {
			update_user_option( $u, Eh_Feedback_Features::UNREAD_SINCE_META, '2000-01-01 00:00:00' );
		}
		$this->set_client_visibility( 'all_clients' );
		$t = $this->ticket(
			array(
				'reporter_id' => $a,
				'browser'     => 'Safari',
				'os'          => 'macOS',
				'viewport_w'  => 820,
				'viewport_h'  => 1180,
			)
		);
		$this->comment( $t, $a, 'client', 'Mine' );
		$this->comment( $t, $ed, 'client', 'For the client' );
		$this->comment( $t, $ed, 'members', 'Team secret' );
		$this->ticket( array( 'reporter_id' => $a ) ); // No comments: not listed.

		$counts = function ( $user ) use ( $t ) {
			wp_set_current_user( $user );
			$data = $this->get( '/board' )->get_data();
			$this->assertCount( 1, $data['comments'], 'only tickets with comments' );
			$this->assertSame( $t['id'], $data['comments'][0]['ticket_id'] );
			return array( $data['comments'][0]['total'], $data['comments'][0]['unread'] );
		};
		$this->assertSame( array( 2, 1 ), $counts( $a ), 'client: no team-only comment, own comment not unread' );
		$this->assertSame( array( 2, 2 ), $counts( $b ), 'another client (all clients setting): the same two' );
		$this->assertSame( array( 3, 1 ), $counts( $ed ), 'team: all three; only A\'s comment is new to the editor' );

		// The card's tech line is in the board answer.
		wp_set_current_user( $a );
		$card = wp_list_filter( $this->get( '/board' )->get_data()['tickets'], array( 'id' => $t['id'] ) );
		$card = reset( $card );
		$this->assertSame( array( 'Safari', 'macOS', 820, 1180 ), array( $card['browser'], $card['os'], $card['viewport_w'], $card['viewport_h'] ) );

		// Opening the ticket clears it; a newer comment by someone else counts again.
		$this->assertSame( 200, $this->post( '/tickets/' . $t['id'] . '/seen', array() )->get_status() );
		$this->assertSame( array( 2, 0 ), $counts( $a ) );
		$later = $this->comment( $t, $ed, 'client', 'Later' );
		$wpdb->update( Eh_Feedback_Schema::table( 'comments' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ), array( 'id' => $later ) );
		$secret = $this->comment( $t, $ed, 'members', 'Later secret' );
		$wpdb->update( Eh_Feedback_Schema::table( 'comments' ), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ), array( 'id' => $secret ) );
		$this->assertSame( array( 3, 1 ), $counts( $a ), 'the new team-only comment does not count for the client' );
	}

	/**
	 * The board is told what to offer: "Edit" on the ticket's text and on each comment.
	 */
	public function test_edit_flags_match_the_rules() {
		$a     = $this->user( 'subscriber' );
		$b     = $this->user( 'subscriber' );
		$ed    = $this->user( 'editor' );
		$owner = $this->user( 'administrator' );
		$this->set_client_visibility( 'all_clients' );
		$t    = $this->ticket( array( 'reporter_id' => $a ) );
		$mine = $this->comment( $t, $a, 'client', 'Mine' );
		$this->comment( $t, $ed, 'client', 'Team to client' );

		$flags = function ( $user ) use ( $t ) {
			wp_set_current_user( $user );
			$out = array( 'text' => $this->get( '/tickets/' . $t['id'] )->get_data()['can_edit_text'] );
			foreach ( $this->get( '/tickets/' . $t['id'] . '/comments' )->get_data() as $c ) {
				$out[ $c['body'] ] = $c['can_edit'];
			}
			ksort( $out ); // Comments made in the same second come in any order.
			return $out;
		};
		$this->assertSame(
			array(
				'Mine'           => true,
				'Team to client' => false,
				'text'           => true,
			),
			$flags( $a )
		);
		$this->assertSame(
			array(
				'Mine'           => false,
				'Team to client' => false,
				'text'           => false,
			),
			$flags( $b )
		);
		$this->assertSame(
			array(
				'Mine'           => false,
				'Team to client' => true,
				'text'           => true,
			),
			$flags( $ed )
		);
		$this->assertSame(
			array(
				'Mine'           => true,
				'Team to client' => true,
				'text'           => true,
			),
			$flags( $owner )
		);
		$this->assertNotEmpty( $mine );
	}

	/**
	 * The history keeps the old and new text; a client never sees a team-only comment's edits.
	 */
	public function test_history_keeps_old_text_and_hides_team_only_edits() {
		$a      = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket(
			array(
				'reporter_id' => $a,
				'body'        => 'First version',
			)
		);
		$team   = $this->comment( $t, $editor, 'members', 'Secret v1' );
		$pub    = $this->comment( $t, $editor, 'client', 'Public v1' );

		wp_set_current_user( $editor );
		$this->assertSame( 200, $this->edit_ticket( $t, 'Second version' )->get_status() );
		$this->assertSame( 200, $this->edit_comment( $t, $team, 'Secret v2' )->get_status() );
		$this->assertSame( 200, $this->edit_comment( $t, $pub, 'Public v2' )->get_status() );
		$this->assertSame( 200, $this->edit_comment( $t, $pub, 'Public v2' )->get_status(), 'no change: fine, no history line' );

		$rows = $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data();
		$by   = array();
		foreach ( $rows as $row ) {
			$by[ $row['action'] ][] = $row;
		}
		$this->assertCount( 1, $by['text_edit'] );
		$this->assertSame(
			array(
				array(
					'text'   => 'First version',
					'format' => 'text',
				),
				array(
					'text'   => 'Second version',
					'format' => 'md',
				),
			),
			array( $by['text_edit'][0]['from_value'], $by['text_edit'][0]['to_value'] )
		);
		$this->assertCount( 2, $by['comment_edit'], 'the team sees both comment edits' );
		$this->assertStringNotContainsString( $team, wp_json_encode( $rows ), 'no comment IDs leave the server' );

		wp_set_current_user( $a );
		$json = wp_json_encode( $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data() );
		$this->assertStringContainsString( 'Public v1', $json );
		$this->assertStringContainsString( 'First version', $json );
		$this->assertStringNotContainsString( 'Secret', $json, 'a team-only comment never shows, edits included' );
	}

	/**
	 * Bad requests change nothing; the stored text is kept as typed (shown as text by the board);
	 * posting a comment takes the format too, and older boards that send none get plain text.
	 */
	public function test_edit_validation_and_formats() {
		$a = $this->user( 'subscriber' );
		$t = $this->ticket(
			array(
				'reporter_id' => $a,
				'body'        => 'Keep me',
			)
		);
		wp_set_current_user( $a );
		$bad = array(
			array( 'body' => '' ),
			array( 'body' => '   ' ),
			array( 'body' => array( 'x' ) ),
			array( 'format' => 'md' ),
			array(
				'body'   => 'x',
				'format' => 'html',
			),
			array(
				'body'   => 'x',
				'format' => 'md',
				'title'  => 'sneaky',
			),
			array( 'body' => str_repeat( 'x', Eh_Feedback_Board::MAX_TICKET_CHARS + 1 ) ),
		);
		foreach ( $bad as $data ) {
			$res = $this->post( '/tickets/' . $t['id'] . '/text', $data );
			$this->assertGreaterThanOrEqual( 400, $res->get_status(), wp_json_encode( $data ) );
			$this->assertLessThan( 500, $res->get_status(), wp_json_encode( $data ) );
		}
		$this->assertSame( 'Keep me', $this->body_of( 'tickets', $t['id'] ) );

		$payload = '<img src=x onerror=alert(1)> [x](javascript:alert(1)) <script>alert(1)</script>';
		$res     = $this->post( '/tickets/' . $t['id'] . '/text', array( 'body' => $payload ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( $payload, $res->get_data()['body'], 'stored as typed; the board renders it as text' );
		$this->assertSame( 'text', $res->get_data()['body_format'], 'no format = plain text' );

		$res = $this->post(
			'/tickets/' . $t['id'] . '/comments/add',
			array(
				'body'       => '**hi**',
				'visibility' => 'client',
				'format'     => 'md',
			)
		);
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'md', $res->get_data()['body_format'] );
		$this->assertNull( $res->get_data()['edited_at'] );
		$this->assertSame( 400, $this->post( '/tickets/' . $t['id'] . '/comments/add', array( 'body' => 'x', 'visibility' => 'client', 'format' => 'html' ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short test data.
		$res = $this->post(
			'/tickets/' . $t['id'] . '/comments/add',
			array(
				'body'       => 'plain',
				'visibility' => 'client',
			)
		);
		$this->assertSame( 'text', $res->get_data()['body_format'] );

		$cid = $res->get_data()['id'];
		$this->assertSame( 400, $this->post( '/tickets/' . $t['id'] . '/comments/' . $cid . '/update', array( 'body' => 'x', 'visibility' => 'members' ) )->get_status(), 'an edit cannot change who sees it' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short test data.
		$this->assertSame( 'client', Eh_Feedback_Store::get( 'comments', $cid )['visibility'] );
	}

	/**
	 * The title: the same people as the text; one plain line; history keeps old and new.
	 */
	public function test_title_edit() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$this->set_client_visibility( 'all_clients' );
		$t     = $this->ticket(
			array(
				'reporter_id' => $a,
				'title'       => 'Old title',
			)
		);
		$title = function ( $text ) use ( $t ) {
			return $this->post( '/tickets/' . $t['id'] . '/title', array( 'title' => $text ) );
		};

		wp_set_current_user( $a );
		$res = $title( "  New\n<b>title</b>  " );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'New <b>title</b>', $res->get_data()['title'], 'one line, kept as typed (shown as text)' );
		$this->assertNotNull( $res->get_data()['edited_at'] );

		wp_set_current_user( $b );
		$this->assertRefused( 403, 'no_permission', $title( 'hacked' ), 'seeing it is not owning it' );
		wp_set_current_user( $editor );
		$this->assertSame( 200, $title( '' )->get_status(), 'the team may clear it' );
		$this->assertSame( '', (string) Eh_Feedback_Store::get( 'tickets', $t['id'] )['title'] );
		$this->assertSame( 400, $title( str_repeat( 'x', Eh_Feedback_Board::MAX_TITLE_CHARS + 1 ) )->get_status() );
		$this->assertSame( 400, $this->post( '/tickets/' . $t['id'] . '/title', array( 'title' => array( 'x' ) ) )->get_status() );
		$this->assertSame(
			400,
			$this->post(
				'/tickets/' . $t['id'] . '/title',
				array(
					'title' => 'x',
					'body'  => 'y',
				)
			)->get_status()
		);

		Eh_Feedback_Store::update( 'tickets', $t['id'], array( 'visibility' => 'members' ) );
		wp_set_current_user( $a );
		$this->assertRefused( 404, 'not_found', $title( 'back' ), 'made team-only: gone for the reporter' );

		wp_set_current_user( $editor );
		$rows = wp_list_filter( $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data(), array( 'action' => 'title_edit' ) );
		$this->assertCount( 2, $rows );
		$texts = array();
		foreach ( $rows as $row ) {
			$texts[] = $row['from_value']['text'] . ' -> ' . $row['to_value']['text'];
		}
		sort( $texts );
		$this->assertSame( array( 'New <b>title</b> -> ', 'Old title -> New <b>title</b>' ), $texts );
	}

	/**
	 * "Make a new ticket from this": who may, what the new ticket gets, the links both ways, and
	 * never a wider audience than the comment or the ticket had.
	 */
	public function test_split_comment() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$this->set_client_visibility( 'own' );
		$t      = $this->ticket(
			array(
				'reporter_id' => $a,
				'page_url'    => 'https://example.org/shop/',
			)
		);
		$mine   = $this->comment( $t, $a, 'client', 'Also: the **logo** is blurry' );
		$team   = $this->comment( $t, $editor, 'client', 'From the team' );
		$secret = $this->comment( $t, $editor, 'members', 'Team-only idea' );
		$split  = function ( $cid ) use ( $t ) {
			return $this->post( '/tickets/' . $t['id'] . '/comments/' . $cid . '/split', array() );
		};

		// Who may: a client only from their own comment; never a team-only one (it does not exist for them).
		wp_set_current_user( $a );
		$this->assertRefused( 403, 'no_permission', $split( $team ) );
		$this->assertRefused( 404, 'not_found', $split( $secret ) );
		$this->assertRefused( 404, 'not_found', $split( wp_generate_uuid4() ) );
		$this->assertSame( 400, $this->post( '/tickets/' . $t['id'] . '/comments/' . $mine . '/split', array( 'visibility' => 'client' ) )->get_status(), 'nothing can be chosen' );
		wp_set_current_user( $b );
		$this->assertRefused( 404, 'not_found', $split( $mine ), "another client's ticket" );

		wp_set_current_user( $a );
		$res = $split( $mine );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$new = $res->get_data();
		$this->assertSame( 'Also: the **logo** is blurry', $new['body'] );
		$this->assertSame( 'https://example.org/shop/', $new['page_url'] );
		$this->assertSame( 'client', $new['visibility'] );
		$this->assertSame( (string) $a, $new['reporter_id'], 'the person who clicked' );
		$this->assertSame( $t['id'], $new['split_from']['id'] );
		$this->assertSame( Eh_Feedback_Links::ticket_code( $t ), $new['split_from']['code'] );
		$first = $this->column( false );
		$this->assertSame( $first['id'], $new['column_id'], 'first open column' );

		$old = $this->get( '/tickets/' . $t['id'] )->get_data();
		$this->assertSame( array( $new['id'] ), array_column( $old['split_into'], 'id' ) );
		$actions = array_column( $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data(), 'action' );
		$this->assertContains( 'split_into', $actions );
		$notes = wp_list_filter( $this->get( '/tickets/' . $t['id'] . '/comments' )->get_data(), array( 'body_format' => 'md' ) );
		$this->assertCount( 1, $notes, 'a note in the old thread' );
		$this->assertStringContainsString( $new['code'], reset( $notes )['body'] );
		$this->assertSame( $mine, reset( $notes )['parent_id'], '0.14.1: the note is a reply to the split comment' );

		// The team splits a team-only comment: the new ticket is team-only, and so is the note.
		wp_set_current_user( $editor );
		$res = $split( $secret );
		$this->assertSame( 201, $res->get_status() );
		$hidden = $res->get_data();
		$this->assertSame( 'members', $hidden['visibility'] );
		$this->assertSame( (string) $editor, $hidden['reporter_id'] );

		wp_set_current_user( $a );
		$this->assertRefused( 404, 'not_found', $this->get( '/tickets/' . $hidden['id'] ) );
		$old  = $this->get( '/tickets/' . $t['id'] )->get_data();
		$json = (string) wp_json_encode( array( $old, $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data(), $this->get( '/tickets/' . $t['id'] . '/comments' )->get_data() ) );
		$this->assertStringNotContainsString( $hidden['id'], $json, 'the team-only ticket is never named to the client' );
		$this->assertStringNotContainsString( (string) $hidden['code'], $json );
		$this->assertCount( 1, $old['split_into'] );

		// A team-only ticket's comments always make team-only tickets.
		wp_set_current_user( $editor );
		$closed = $this->ticket( array( 'visibility' => 'members' ) );
		$cid    = $this->comment( $closed, $editor, 'client', 'x' );
		$res    = $this->post( '/tickets/' . $closed['id'] . '/comments/' . $cid . '/split', array() );
		$this->assertSame( 'members', $res->get_data()['visibility'] );

		// The flag tells the board when to offer it.
		wp_set_current_user( $a );
		$flags = array();
		foreach ( $this->get( '/tickets/' . $t['id'] . '/comments' )->get_data() as $c ) {
			$flags[ $c['body'] ] = $c['can_split'];
		}
		$this->assertTrue( $flags['Also: the **logo** is blurry'] );
		$this->assertFalse( $flags['From the team'] );
	}

	/**
	 * Deleting comments (0.13.3): the people who may edit one may delete it; step markers stay;
	 * the comment's mentions and old versions go; a client never hears of a team-only deletion.
	 */
	public function test_delete_comment() {
		$a      = $this->user( 'subscriber' );
		$b      = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$owner  = $this->user( 'administrator' );
		$this->set_client_visibility( 'all_clients' );
		$t      = $this->ticket( array( 'reporter_id' => $a ) );
		$a_note = $this->comment( $t, $a, 'client', 'From A' );
		$b_note = $this->comment( $t, $b, 'client', 'From B' );
		$team   = $this->comment( $t, $editor, 'members', 'Team secret' );
		$marker = Eh_Feedback_Store::insert(
			'comments',
			array(
				'ticket_id'  => $t['id'],
				'author_id'  => $editor,
				'body'       => '',
				'visibility' => 'members',
				'marker'     => 'handoff',
			)
		);
		$del    = function ( $cid ) use ( $t ) {
			return $this->post( '/tickets/' . $t['id'] . '/comments/' . $cid . '/delete', array() );
		};

		wp_set_current_user( $editor );
		$this->assertSame( 200, $this->edit_comment( $t, $team, 'Team secret v2' )->get_status() );
		$flags = array();
		foreach ( $this->get( '/tickets/' . $t['id'] . '/comments' )->get_data() as $c ) {
			$flags[ $c['id'] ] = $c['can_delete'];
		}
		$this->assertTrue( $flags[ $team ] );
		$this->assertFalse( $flags[ $a_note ], "editors only delete their own" );
		$this->assertFalse( $flags[ $marker ], 'markers stay' );
		$this->assertRefused( 403, 'no_permission', $del( $marker ) );
		$this->assertRefused( 403, 'no_permission', $del( $a_note ) );

		wp_set_current_user( $a );
		$this->assertRefused( 404, 'not_found', $del( $team ), 'a team-only comment does not exist for a client' );
		$this->assertRefused( 403, 'no_permission', $del( $b_note ), "another client's comment" );
		$this->assertSame( 200, $del( $a_note )->get_status() );
		$this->assertNull( Eh_Feedback_Store::get( 'comments', $a_note ) );
		$this->assertRefused( 404, 'not_found', $del( $a_note ), 'gone' );

		wp_set_current_user( $editor );
		$this->assertSame( 200, $del( $team )->get_status() );
		$rows = $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data();
		$acts = wp_list_pluck( $rows, 'action' );
		$this->assertNotContains( 'comment_edit', $acts, 'old versions of a deleted comment go' );
		$this->assertCount( 2, array_keys( $acts, 'comment_delete', true ) );
		$this->assertStringNotContainsString( 'Team secret', wp_json_encode( $rows ) );

		wp_set_current_user( $a );
		$acts = wp_list_pluck( $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data(), 'action' );
		$this->assertCount( 1, array_keys( $acts, 'comment_delete', true ), 'a client never hears of a team-only deletion' );

		wp_set_current_user( $owner );
		$this->assertSame( 200, $del( $b_note )->get_status(), 'owners may delete any comment' );
		$this->assertNotNull( Eh_Feedback_Store::get( 'comments', $marker ) );
	}
}
