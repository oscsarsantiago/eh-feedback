<?php
/**
 * Replies to comments (0.14.0): `parent_id` on POST comments/add. The parent must be a comment
 * on the same ticket that the poster can see; a reply is never more visible than its parent; a
 * reply to a reply joins the same top comment; deleting a parent keeps its replies.
 *
 * @package EhFeedback
 */

/**
 * Comment replies.
 */
class Test_Eh_Replies extends Eh_Rest_Test_Case {

	const NS = '/eh-feedback/v1';

	/**
	 * POST JSON as the current user.
	 *
	 * @param string $route Route after the namespace.
	 * @param mixed  $data  Array (encoded here).
	 * @return WP_REST_Response
	 */
	private function post( $route, $data ) {
		return $this->request( 'POST', self::NS . $route, (string) wp_json_encode( $data ), array( 'Content-Type' => 'application/json' ) );
	}

	/**
	 * Comments of a ticket as the current user, by ID.
	 *
	 * @param array<string,mixed> $ticket Ticket.
	 * @return array<string,array<string,mixed>>
	 */
	private function comments( $ticket ) {
		$out = array();
		foreach ( (array) $this->request( 'GET', self::NS . '/tickets/' . $ticket['id'] . '/comments' )->get_data() as $c ) {
			$out[ $c['id'] ] = $c;
		}
		return $out;
	}

	/**
	 * A stored comment.
	 *
	 * @param array<string,mixed> $ticket     Ticket.
	 * @param int                 $author     Author.
	 * @param string              $visibility Visibility.
	 * @param array<string,mixed> $more       Other fields.
	 * @return string Comment ID.
	 */
	private function comment( $ticket, $author, $visibility, $more = array() ) {
		return Eh_Feedback_Store::insert(
			'comments',
			array_merge(
				array(
					'ticket_id'  => $ticket['id'],
					'author_id'  => $author,
					'body'       => 'Hello',
					'visibility' => $visibility,
				),
				$more
			)
		);
	}

	/**
	 * Post a reply as the current user.
	 *
	 * @param array<string,mixed> $ticket     Ticket.
	 * @param mixed               $parent     Parent comment ID.
	 * @param string              $visibility Visibility asked for.
	 * @param array<string,mixed> $more       Other fields.
	 * @return WP_REST_Response
	 */
	private function reply( $ticket, $parent, $visibility = 'client', $more = array() ) {
		return $this->post(
			'/tickets/' . $ticket['id'] . '/comments/add',
			array_merge(
				array(
					'body'       => 'A reply',
					'visibility' => $visibility,
					'parent_id'  => $parent,
				),
				$more
			)
		);
	}

	/**
	 * Number of comments on a ticket.
	 *
	 * @param array<string,mixed> $ticket Ticket.
	 * @return int
	 */
	private function count_comments( $ticket ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ticket_id = %s', Eh_Feedback_Schema::table( 'comments' ), $ticket['id'] ) );
	}

	/**
	 * Team and clients reply to comments they can see; the reply names its parent.
	 */
	public function test_reply_to_a_visible_comment() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );
		$top    = $this->comment( $t, $editor, 'client' );

		wp_set_current_user( $client );
		$res = $this->reply( $t, $top );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( $top, $res->get_data()['parent_id'] );
		$this->assertSame( 'client', $res->get_data()['visibility'] );

		wp_set_current_user( $editor );
		$res = $this->reply( $t, strtoupper( $top ), 'members' );
		$this->assertSame( 201, $res->get_status(), 'upper-case IDs are fine' );
		$this->assertSame( 'members', $res->get_data()['visibility'], 'team may reply team-only under a shared comment' );

		// Mentions work as on any comment (and tell the person).
		$res = $this->reply( $t, $top, 'client', array( 'mentions' => array( (string) $client ) ) );
		$this->assertSame( 201, $res->get_status() );
		global $wpdb;
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE comment_id = %s', Eh_Feedback_Schema::table( 'mentions' ), $res->get_data()['id'] ) ) );

		$plain = $this->post( '/tickets/' . $t['id'] . '/comments/add', array( 'body' => 'Plain', 'visibility' => 'client' ) );
		$this->assertNull( $plain->get_data()['parent_id'] );
		$empty = $this->reply( $t, '' );
		$this->assertSame( 201, $empty->get_status() );
		$this->assertNull( $empty->get_data()['parent_id'], 'an empty parent_id is an ordinary comment' );
	}

	/**
	 * A reply to a team-only comment is team-only, whatever was asked for. Mentions follow the
	 * forced visibility (a client cannot be mentioned there).
	 */
	public function test_reply_to_team_only_is_team_only() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );
		$secret = $this->comment( $t, $editor, 'members' );

		wp_set_current_user( $editor );
		$res = $this->reply( $t, $secret, 'client' );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( 'members', $res->get_data()['visibility'] );
		$this->assertSame( 'members', Eh_Feedback_Store::get( 'comments', $res->get_data()['id'] )['visibility'] );

		$before = $this->count_comments( $t );
		$res    = $this->reply( $t, $secret, 'client', array( 'mentions' => array( (string) $client ) ) );
		$this->assertRefused( 400, 'invalid_mention', $res, 'the client could not read this reply' );
		$this->assertSame( $before, $this->count_comments( $t ) );

		wp_set_current_user( $client );
		$this->assertArrayNotHasKey( $secret, $this->comments( $t ) );
		foreach ( $this->comments( $t ) as $c ) {
			$this->assertNotSame( $secret, $c['parent_id'] );
		}
	}

	/**
	 * A client can never reply to a team-only comment, and gets the same answer as for a comment
	 * that does not exist (no way to learn it is there).
	 */
	public function test_client_cannot_reply_to_team_only() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );
		$secret = $this->comment( $t, $editor, 'members' );

		wp_set_current_user( $client );
		$before = $this->count_comments( $t );
		$hidden = $this->reply( $t, $secret );
		$none   = $this->reply( $t, wp_generate_uuid4() );
		$this->assertRefused( 400, 'invalid_parent', $hidden );
		$this->assertRefused( 400, 'invalid_parent', $none );
		$this->assertSame( $hidden->get_data()['message'], $none->get_data()['message'], 'same answer' );
		$this->assertSame( $before, $this->count_comments( $t ) );
	}

	/**
	 * The parent must be on the same ticket and an ID. A step marker can be answered (0.14.1).
	 */
	public function test_bad_parents_are_refused() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );
		$other  = $this->ticket( array( 'reporter_id' => $client ) );
		$there  = $this->comment( $other, $editor, 'client' );
		$marker = $this->comment( $t, $editor, 'client', array( 'marker' => 'handoff' ) );

		foreach ( array( $editor, $client ) as $who ) {
			wp_set_current_user( $who );
			$this->assertRefused( 400, 'invalid_parent', $this->reply( $t, $there ), "another ticket's comment" );
			$this->assertRefused( 400, 'invalid_parent', $this->reply( $t, 'not-an-id' ) );
			$this->assertRefused( 400, 'invalid_parent', $this->reply( $t, 42 ) );
			$this->assertRefused( 400, 'invalid_parent', $this->reply( $t, array( $there ) ) );
		}
		$this->assertSame( 1, $this->count_comments( $t ), 'only the marker' );

		// 0.14.1: a reply under a step is fine, for whoever can see the step.
		wp_set_current_user( $client );
		$res = $this->reply( $t, $marker );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( $marker, $res->get_data()['parent_id'] );
	}

	/**
	 * A reply to a reply joins the same top comment (one level deep), with the visibility of the
	 * comment that was answered.
	 */
	public function test_reply_to_a_reply_joins_the_top() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );
		$top    = $this->comment( $t, $client, 'client' );
		$mid    = $this->comment( $t, $editor, 'members', array( 'parent_id' => $top ) );
		$shared = $this->comment( $t, $editor, 'client', array( 'parent_id' => $top ) );

		wp_set_current_user( $editor );
		$res = $this->reply( $t, $mid, 'client' );
		$this->assertSame( $top, $res->get_data()['parent_id'] );
		$this->assertSame( 'members', $res->get_data()['visibility'], 'answering a team-only reply stays team-only' );

		wp_set_current_user( $client );
		$this->assertRefused( 400, 'invalid_parent', $this->reply( $t, $mid ), 'a team-only reply is unknown to clients' );
		$res = $this->reply( $t, $shared );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( $top, $res->get_data()['parent_id'] );
	}

	/**
	 * Deleting a parent keeps its replies; they still name it (the board shows "deleted comment").
	 * Nobody can reply to the deleted comment itself.
	 */
	public function test_deleted_parent_keeps_replies() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );
		$top    = $this->comment( $t, $client, 'client' );
		$answer = $this->comment( $t, $editor, 'client', array( 'parent_id' => $top ) );

		wp_set_current_user( $client );
		$this->assertSame( 200, $this->post( '/tickets/' . $t['id'] . '/comments/' . $top . '/delete', array() )->get_status() );
		$list = $this->comments( $t );
		$this->assertArrayNotHasKey( $top, $list );
		$this->assertSame( $top, $list[ $answer ]['parent_id'] );
		$this->assertRefused( 400, 'invalid_parent', $this->reply( $t, $top ), 'the deleted comment' );

		// Answering a surviving reply still joins the (deleted) top.
		$res = $this->reply( $t, $answer );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( $top, $res->get_data()['parent_id'] );
	}

	/**
	 * Second lock: if a parent a viewer cannot see ever existed (data from before the rule, or by
	 * hand), the reply does not name it.
	 */
	public function test_hidden_parent_is_never_named() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );
		$secret = $this->comment( $t, $editor, 'members' );
		$odd    = $this->comment( $t, $editor, 'client', array( 'parent_id' => $secret ) );

		wp_set_current_user( $client );
		$list = $this->comments( $t );
		$this->assertNull( $list[ $odd ]['parent_id'] );
		wp_set_current_user( $editor );
		$this->assertSame( $secret, $this->comments( $t )[ $odd ]['parent_id'] );
	}

	/**
	 * The permission rules themselves.
	 */
	public function test_reply_rules() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket( array( 'reporter_id' => $client ) );
		$shared = Eh_Feedback_Store::get( 'comments', $this->comment( $t, $editor, 'client' ) );
		$secret = Eh_Feedback_Store::get( 'comments', $this->comment( $t, $editor, 'members' ) );

		$this->assertTrue( Eh_Feedback_Permissions::can_reply_to( $client, $shared, $t ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_reply_to( $client, $secret, $t ) );
		$this->assertTrue( Eh_Feedback_Permissions::can_reply_to( $editor, $secret, $t ) );
		$this->assertFalse( Eh_Feedback_Permissions::can_reply_to( $editor, null, $t ) );
		$this->assertSame( 'members', Eh_Feedback_Permissions::reply_visibility( $secret, 'client' ) );
		$this->assertSame( 'client', Eh_Feedback_Permissions::reply_visibility( $shared, 'client' ) );
		$this->assertSame( 'members', Eh_Feedback_Permissions::reply_visibility( $shared, 'members' ) );
	}
}
