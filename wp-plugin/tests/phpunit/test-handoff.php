<?php
/**
 * 0.12.0: the ticket's "Next step" as handoffs. The team hands a ticket to a person with an action
 * ("Ready for action by Mia: fix it"); that person presses Done (or "needs changes") and it goes back
 * to whoever handed it over, who hands it on or closes it. Each step leaves a marker comment.
 *
 * @package EhFeedback
 */

/**
 * Handoffs.
 */
class Test_Eh_Handoff extends Eh_Rest_Test_Case {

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
	 * A handoff step as the current user.
	 *
	 * @param array<string,mixed> $t    Ticket.
	 * @param array<string,mixed> $data Body (decision + fields).
	 * @return WP_REST_Response
	 */
	private function step( $t, $data ) {
		return $this->post( '/tickets/' . $t['id'] . '/review', $data );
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
	 * The handoff buttons this person gets on a ticket.
	 *
	 * @param int                 $user User.
	 * @param array<string,mixed> $t    Ticket.
	 * @return string[]
	 */
	private function buttons( $user, $t ) {
		wp_set_current_user( $user );
		$res = $this->get( '/tickets/' . $t['id'] );
		return 200 === $res->get_status() ? $res->get_data()['step_actions'] : array( 'not visible' );
	}

	/**
	 * The markers this person can read on a ticket, as "kind:action".
	 *
	 * @param int                 $user User.
	 * @param array<string,mixed> $t    Ticket.
	 * @return string[]
	 */
	private function markers( $user, $t ) {
		wp_set_current_user( $user );
		$out = array();
		foreach ( (array) $this->get( '/tickets/' . $t['id'] . '/comments' )->get_data() as $c ) {
			if ( is_array( $c ) && null !== $c['marker'] ) {
				$out[] = $c['marker']['kind'] . ':' . (string) $c['marker']['action'];
			}
		}
		return $out;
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
	 * The whole chain: manager -> dev (fix) -> back -> client (review) -> back -> close.
	 */
	public function test_the_chain() {
		$client  = $this->user( 'subscriber' );
		$manager = $this->user( 'editor' );
		$dev     = $this->user( 'editor' );
		$t       = $this->ticket( array( 'reporter_id' => $client ) );

		wp_set_current_user( $manager );
		$res = $this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => (string) $dev, 'next_action' => 'fix', 'comment' => 'Turn the theme setting on' ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$row = $this->fresh( $t );
		$this->assertSame( array( (string) $dev, 'fix', (string) $manager ), array( $row['assignee_id'], $row['next_action'], $row['step_by'] ) );
		$this->assertSame( array( 'handoff', 'done', 'changes', 'close' ), $this->buttons( $dev, $t ), 'the dev: Done, and the team buttons' );
		$this->assertSame( array(), $this->buttons( $client, $t ), 'the client: nothing to press yet' );

		wp_set_current_user( $dev );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'done', 'comment' => 'Fixed on all posts' ) )->get_status() );
		$row = $this->fresh( $t );
		$this->assertSame( array( (string) $manager, 'review' ), array( $row['assignee_id'], $row['next_action'] ), 'finished fix: back to the manager to review' );

		wp_set_current_user( $manager );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $client, 'next_action' => 'review' ) )->get_status(), 'the client it came from may be handed a step' );
		$this->assertSame( array( 'done', 'changes' ), $this->buttons( $client, $t ), 'the client: Looks good / Needs changes' );

		wp_set_current_user( $client );
		$this->assertRefused( 400, 'comment_required', $this->step( $t, array( 'decision' => 'changes' ) ) );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'done' ) )->get_status() );
		$this->assertSame( (string) $manager, $this->fresh( $t )['assignee_id'], 'back to the manager again' );

		wp_set_current_user( $manager );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'close', 'comment' => 'Thanks!' ) )->get_status() );
		$row = $this->fresh( $t );
		$this->assertSame( $this->col( 'Done' )['id'], $row['column_id'] );
		$this->assertSame( array( 'approved', null, '' ), array( $row['signoff'], $row['assignee_id'], $row['next_action'] ) );
		$this->assertSame( array( 'handoff' ), $this->buttons( $manager, $t ), 'closed: only a new handoff (which reopens it)' );

		// Markers: the team sees every step; the client only the ones about them, and the close.
		$this->assertSame( array( 'handoff:fix', 'done:fix', 'handoff:review', 'done:review', 'closed:' ), $this->markers( $manager, $t ) );
		$this->assertSame( array( 'handoff:review', 'done:review', 'closed:' ), $this->markers( $client, $t ) );

		// A handoff reopens a closed ticket.
		wp_set_current_user( $manager );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'fix' ) )->get_status() );
		$this->assertNotSame( $this->col( 'Done' )['id'], $this->fresh( $t )['column_id'] );
	}

	/**
	 * Only the person it waits on presses Done; only the team hands off or closes; bad input is refused.
	 */
	public function test_who_may_press_what() {
		$client  = $this->user( 'subscriber' );
		$other   = $this->user( 'subscriber' );
		$manager = $this->user( 'editor' );
		$dev     = $this->user( 'editor' );
		$t       = $this->ticket( array( 'reporter_id' => $client ) );
		wp_set_current_user( $manager );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'fix' ) )->get_status() );

		wp_set_current_user( $client );
		$this->assertRefused( 403, 'no_permission', $this->step( $t, array( 'decision' => 'done' ) ), 'not the client\'s step' );
		$this->assertRefused( 403, 'no_permission', $this->step( $t, array( 'decision' => 'close' ) ) );
		$this->assertRefused( 403, 'no_permission', $this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $client, 'next_action' => 'review' ) ) );
		wp_set_current_user( $other );
		$this->assertRefused( 404, 'not_found', $this->step( $t, array( 'decision' => 'done' ) ), 'another client does not even see it' );

		wp_set_current_user( $manager );
		$this->assertRefused( 403, 'no_permission', $this->step( $t, array( 'decision' => 'done' ) ), 'the manager is not the one it waits on' );
		$bad = array(
			array( 'decision' => 'handoff', 'assignee_id' => $other, 'next_action' => 'review' ), // Not the reporter.
			array( 'decision' => 'handoff', 'assignee_id' => 999999, 'next_action' => 'fix' ),
			array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'dance' ),
			array( 'decision' => 'handoff', 'assignee_id' => $dev ),
			array( 'decision' => 'handoff', 'next_action' => 'fix' ),
			array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'fix', 'column_id' => 'x' ),
			array( 'decision' => 'close', 'assignee_id' => $dev ),
		);
		foreach ( $bad as $data ) {
			$this->assertSame( 400, $this->step( $t, $data )->get_status(), wp_json_encode( $data ) );
		}
		$this->assertSame( (string) $dev, $this->fresh( $t )['assignee_id'], 'nothing changed' );
	}

	/**
	 * A team-only ticket cannot be handed to the client; a guest's ticket has no client to hand to.
	 */
	public function test_team_only_ticket_stays_with_the_team() {
		$client  = $this->user( 'subscriber' );
		$manager = $this->user( 'editor' );
		$t       = $this->ticket(
			array(
				'reporter_id' => $client,
				'visibility'  => Eh_Feedback_Permissions::VIS_MEMBERS,
			)
		);
		wp_set_current_user( $manager );
		$this->assertRefused( 400, 'person_cannot_see', $this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $client, 'next_action' => 'review' ) ) );
		$this->assertNull( $this->fresh( $t )['assignee_id'] );
	}

	/**
	 * Done with nobody to go back to (the step was set before 0.12.0): nobody has it, the team picks.
	 */
	public function test_done_without_a_manager() {
		$dev = $this->user( 'editor' );
		$t   = $this->ticket( array( 'assignee_id' => $dev ) );
		wp_set_current_user( $dev );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'done' ) )->get_status() );
		$row = $this->fresh( $t );
		$this->assertSame( array( null, '' ), array( $row['assignee_id'], $row['next_action'] ) );
	}
}
