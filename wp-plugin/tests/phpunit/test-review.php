<?php
/**
 * 0.11.0: the simpler review flow. Who checks the fix by default, which big buttons each person
 * gets, and that the buttons only work for that person at that step (and reuse the sign-off).
 *
 * @package EhFeedback
 */

/**
 * Review flow.
 */
class Test_Eh_Review extends Eh_Rest_Test_Case {

	const NS = '/eh-feedback/v1';

	/**
	 * POST JSON as the current user.
	 *
	 * @param string $route Route after the namespace.
	 * @param mixed  $data  Array.
	 * @return WP_REST_Response
	 */
	private function post( $route, $data ) {
		return $this->request( 'POST', self::NS . $route, (string) wp_json_encode( $data ), array( 'Content-Type' => 'application/json' ) );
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
	 * A column of the default board by name.
	 *
	 * @param string $name Name.
	 * @return array<string,mixed>
	 */
	private function col( $name ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %s AND name = %s', Eh_Feedback_Schema::table( 'columns' ), $this->project['id'], $name ), ARRAY_A );
	}

	/**
	 * The ticket row again.
	 *
	 * @param array<string,mixed> $t Ticket.
	 * @return array<string,mixed>
	 */
	private function fresh( $t ) {
		return Eh_Feedback_Store::get( 'tickets', $t['id'] );
	}

	/**
	 * The buttons this person gets on a ticket.
	 *
	 * @param int                 $user User.
	 * @param array<string,mixed> $t    Ticket.
	 * @return string[]
	 */
	private function actions( $user, $t ) {
		wp_set_current_user( $user );
		$res = $this->get( '/tickets/' . $t['id'] );
		return 200 === $res->get_status() ? $res->get_data()['review_actions'] : array( 'not visible' );
	}

	/**
	 * Review step.
	 *
	 * @param array<string,mixed> $t        Ticket.
	 * @param string              $decision Decision.
	 * @param string|null         $comment  Comment.
	 * @return WP_REST_Response
	 */
	private function review( $t, $decision, $comment = null ) {
		$data = array( 'decision' => $decision );
		if ( null !== $comment ) {
			$data['comment'] = $comment;
		}
		return $this->post( '/tickets/' . $t['id'] . '/review', $data );
	}

	/**
	 * The person who sent the feedback checks the fix; guests' tickets fall back to the assignee.
	 */
	public function test_reviewer_defaults() {
		$client = $this->user( 'subscriber' );
		wp_set_current_user( $client );
		$res = $this->post_ticket( $this->body() );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$t = $this->ticket_by_number( $res->get_data()['number'] );
		$this->assertSame( (string) $client, (string) $t['reviewer_id'], 'the reporter reviews their own request' );

		// The team may hand it to someone else, or back to the reporter (a client, allowed only because they reported it).
		$editor = $this->user( 'editor' );
		wp_set_current_user( $editor );
		$this->assertSame( 200, $this->post( '/tickets/' . $t['id'] . '/update', array( 'reviewer_id' => (string) $editor ) )->get_status() );
		$this->assertSame( 200, $this->post( '/tickets/' . $t['id'] . '/update', array( 'reviewer_id' => (string) $client ) )->get_status() );
		$this->assertSame( (string) $client, (string) $this->fresh( $t )['reviewer_id'] );
		$this->assertSame( 400, $this->post( '/tickets/' . $t['id'] . '/update', array( 'reviewer_id' => (string) $this->user( 'subscriber' ) ) )->get_status(), 'never another client' );

		// A guest's ticket: nobody to ask, so assigning it makes the assignee the reviewer.
		$guest = $this->ticket();
		$this->assertNull( $this->get( '/tickets/' . $guest['id'] )->get_data()['review_by'], 'nobody yet' );
		$this->assertSame( 200, $this->post( '/tickets/' . $guest['id'] . '/update', array( 'assignee_id' => (string) $editor ) )->get_status() );
		$this->assertSame( (string) $editor, (string) $this->fresh( $guest )['reviewer_id'] );
		// But a chosen reviewer is never replaced.
		$other = $this->user( 'editor' );
		$g2    = $this->ticket( array( 'reviewer_id' => $other ) );
		$this->post( '/tickets/' . $g2['id'] . '/update', array( 'assignee_id' => (string) $editor ) );
		$this->assertSame( (string) $other, (string) $this->fresh( $g2 )['reviewer_id'] );
		// Older tickets without a stored reviewer: the reporter is the reviewer.
		$old = $this->ticket( array( 'reporter_id' => $client ) );
		$this->assertSame( (string) $client, $this->get( '/tickets/' . $old['id'] )->get_data()['review_by'] );
	}

	/**
	 * Who sees which button, at which step; the buttons do what they say, and refuse everyone else.
	 */
	public function test_review_buttons() {
		$client   = $this->user( 'subscriber' );
		$other    = $this->user( 'subscriber' );
		$assignee = $this->user( 'editor' );
		$editor   = $this->user( 'editor' );
		$this->set_client_visibility( 'all_clients' );
		$t = $this->ticket(
			array(
				'reporter_id' => $client,
				'reviewer_id' => $client,
				'assignee_id' => $assignee,
				'column_id'   => $this->col( 'In progress' )['id'],
			)
		);

		// Being worked on: only the assignee gets "Ready for review".
		$this->assertSame( array( 'ready' ), $this->actions( $assignee, $t ) );
		$this->assertSame( array(), $this->actions( $editor, $t ), 'not the assignee' );
		$this->assertSame( array(), $this->actions( $client, $t ), 'the reviewer waits' );
		$this->assertSame( array(), $this->actions( $other, $t ) );

		wp_set_current_user( $client );
		$this->assertRefused( 403, 'no_permission', $this->review( $t, 'ready' ), 'a client cannot move it' );
		$this->assertRefused( 403, 'no_permission', $this->review( $t, 'approve' ), 'not waiting for review yet' );

		wp_set_current_user( $assignee );
		$res = $this->review( $t, 'ready' );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( $this->col( 'Ready for review' )['id'], $this->fresh( $t )['column_id'] );
		$kinds = array_column( (array) $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( 'SELECT kind, user_id FROM %i', Eh_Feedback_Schema::table( 'notifications' ) ), ARRAY_A ), 'user_id', 'kind' );
		$this->assertSame( (string) $client, (string) ( $kinds['review_requested'] ?? '' ), 'the reviewer is told' );

		// Waiting for review: only the reviewer gets "Done" and "Needs more work".
		$this->assertSame( array( 'approve', 'rework' ), $this->actions( $client, $t ) );
		$this->assertSame( array(), $this->actions( $assignee, $t ) );
		$this->assertSame( array(), $this->actions( $other, $t ), 'another client sees the ticket, but it is not theirs to check' );
		wp_set_current_user( $other );
		$this->assertRefused( 403, 'no_permission', $this->review( $t, 'approve' ) );

		// Needs more work: a comment is required; back to In progress.
		wp_set_current_user( $client );
		$this->assertRefused( 400, 'comment_required', $this->review( $t, 'rework' ) );
		$this->assertRefused( 400, 'comment_required', $this->review( $t, 'rework', '   ' ) );
		$this->assertSame( 400, $this->review( $t, 'maybe' )->get_status() );
		$this->assertSame( 400, $this->post( '/tickets/' . $t['id'] . '/review', array( 'decision' => 'approve', 'column_id' => 'x' ) )->get_status() );
		$this->assertSame( 200, $this->review( $t, 'rework', 'The photo still crops on my iPad.' )->get_status() );
		$row = $this->fresh( $t );
		$this->assertSame( array( $this->col( 'In progress' )['id'], 'reopened' ), array( $row['column_id'], $row['signoff'] ) );
		$comments = $this->get( '/tickets/' . $t['id'] . '/comments' )->get_data();
		$this->assertSame( 'The photo still crops on my iPad.', end( $comments )['body'] );
		$this->assertSame( 'client', end( $comments )['visibility'], "a client's note is for everyone on the ticket" );

		// Again, and this time Done: moved to Done and approved, with the same history as sign-off.
		wp_set_current_user( $assignee );
		$this->assertSame( 200, $this->review( $t, 'ready' )->get_status() );
		wp_set_current_user( $client );
		$res = $this->review( $t, 'approve' );
		$this->assertSame( 200, $res->get_status() );
		$row = $this->fresh( $t );
		$this->assertSame( array( $this->col( 'Done' )['id'], 'approved' ), array( $row['column_id'], $row['signoff'] ) );
		$this->assertSame( array(), $res->get_data()['review_actions'], 'nothing left to do' );
		$signoffs = wp_list_filter( $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data(), array( 'action' => 'signoff' ) );
		$this->assertSame( 'approved', reset( $signoffs )['to_value'], 'the newest sign-off line says approved' );
		$this->assertSame( array(), $this->actions( $client, $t ) );

		// A ticket waiting for sign-off in a Done column is also the reviewer's to close.
		$waiting = $this->ticket(
			array(
				'reporter_id' => $client,
				'column_id'   => $this->col( 'Done' )['id'],
				'signoff'     => 'pending',
			)
		);
		$this->assertSame( array( 'approve', 'rework' ), $this->actions( $client, $waiting ) );

		// Not visible: 404, like everywhere else.
		$this->set_client_visibility( 'own' );
		$hidden = $this->ticket( array( 'reporter_id' => $other ) );
		wp_set_current_user( $client );
		$this->assertRefused( 404, 'not_found', $this->review( $hidden, 'approve' ) );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->review( $t, 'approve' )->get_status() );
	}

	/**
	 * The team can always move things on (it can drag anyway); "Approve"/"Reopen" in a Done column still work as before.
	 */
	public function test_team_and_old_sign_off_still_work() {
		$client = $this->user( 'subscriber' );
		$editor = $this->user( 'editor' );
		$t      = $this->ticket(
			array(
				'reporter_id' => $client,
				'column_id'   => $this->col( 'Ready for review' )['id'],
			)
		);
		wp_set_current_user( $editor );
		$this->assertSame( array(), $this->actions( $editor, $t ), 'no button for the team: it is the client\'s to check' );
		$this->assertSame( 200, $this->review( $t, 'approve' )->get_status(), 'but the team may close it' );
		wp_set_current_user( $client );
		$this->assertSame( 200, $this->post( '/tickets/' . $t['id'] . '/signoff', array( 'decision' => 'reopened' ) )->get_status() );
		$this->assertSame( $this->col( 'New' )['id'], $this->fresh( $t )['column_id'], 'the old Reopen goes to the first column, as before' );
	}

	/**
	 * History lines written in the same second list in the order they were made (they used to get a
	 * random order from random IDs, so "the newest sign-off" could be the older one).
	 */
	public function test_same_second_history_keeps_its_order() {
		$t      = $this->ticket();
		$editor = $this->user( 'editor' );
		$sent   = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$sent[] = 'step ' . $i;
			Eh_Feedback_Board::log( $t['id'], $editor, 'title', null, 'step ' . $i );
		}
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'UPDATE %i SET created_at = %s WHERE ticket_id = %s', Eh_Feedback_Schema::table( 'activity' ), '2026-12-01 10:00:00', $t['id'] ) );
		wp_set_current_user( $editor );
		$listed = array_column( $this->get( '/tickets/' . $t['id'] . '/activity' )->get_data(), 'to_value' );
		$this->assertSame( array_reverse( $sent ), $listed, 'newest first, exactly' );

		$ids = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$ids[] = Eh_Feedback_Store::new_id();
		}
		$sorted = $ids;
		sort( $sorted, SORT_STRING );
		$this->assertSame( $ids, $sorted, 'IDs grow in the order they are made' );
		$this->assertCount( 300, array_unique( $ids ) );
		foreach ( $ids as $one ) {
			$this->assertTrue( Eh_Feedback_Store::is_uuid( $one ) );
			$this->assertSame( 1, preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $one ), $one );
		}
	}
}
