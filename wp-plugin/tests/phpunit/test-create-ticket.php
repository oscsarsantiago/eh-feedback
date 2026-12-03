<?php
/**
 * 0.12.2: the team writes a ticket on the board themselves (POST /tickets/create).
 *
 * @package EhFeedback
 */

/**
 * New tickets from the board.
 */
class Test_Eh_Create_Ticket extends Eh_Rest_Test_Case {

	const NS = '/eh-feedback/v1';

	/**
	 * POST JSON as the current user.
	 *
	 * @param mixed $data Body.
	 * @return WP_REST_Response
	 */
	private function create( $data ) {
		return $this->request( 'POST', self::NS . '/tickets/create', (string) wp_json_encode( $data ), array( 'Content-Type' => 'application/json' ) );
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
	 * The team makes a ticket: team only by default, first open column, they are the reporter.
	 */
	public function test_team_makes_a_ticket() {
		$member = $this->user( 'editor' );
		wp_set_current_user( $member );
		$before = $this->ticket_count();
		$res    = $this->create(
			array(
				'title'    => "  Update the\nfooter year  ",
				'body'     => 'It still says **2025**.',
				'format'   => 'md',
				'type'     => 'content_change',
				'priority' => 'high',
			)
		);
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( $before + 1, $this->ticket_count() );
		$row = Eh_Feedback_Store::get( 'tickets', $res->get_data()['id'] );
		$this->assertSame( array( 'Update the footer year', 'It still says **2025**.', 'md', 'high', 'members', (string) $member, '' ), array( $row['title'], $row['body'], $row['body_format'], $row['priority'], $row['visibility'], (string) $row['reporter_id'], (string) $row['page_url'] ) );
		$this->assertSame( $this->col( 'New' )['id'], $row['column_id'], 'the first open column' );

		// Shared with the client on request; a chosen open column.
		$res = $this->create(
			array(
				'title'      => 'Ask the client for the new logo',
				'visibility' => 'client',
				'column_id'  => $this->col( 'In progress' )['id'],
			)
		);
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$row = Eh_Feedback_Store::get( 'tickets', $res->get_data()['id'] );
		$this->assertSame( array( 'client', $this->col( 'In progress' )['id'], 'normal' ), array( $row['visibility'], $row['column_id'], $row['priority'] ) );
	}

	/**
	 * Clients cannot; bad input is refused and nothing is saved.
	 */
	public function test_only_the_team_and_only_good_input() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertRefused( 403, 'no_permission', $this->create( array( 'title' => 'Mine' ) ) );

		wp_set_current_user( $this->user( 'editor' ) );
		$before = $this->ticket_count();
		$bad    = array(
			array(),
			array( 'title' => '' ),
			array( 'title' => '   ' ),
			array( 'title' => str_repeat( 'a', 201 ) ),
			array( 'title' => 5 ),
			array( 'title' => 'x', 'body' => str_repeat( 'b', 20001 ) ),
			array( 'title' => 'x', 'priority' => 'asap' ),
			array( 'title' => 'x', 'visibility' => 'public' ),
			array( 'title' => 'x', 'type' => 'nope' ),
			array( 'title' => 'x', 'format' => 'html' ),
			array( 'title' => 'x', 'column_id' => $this->col( 'Done' )['id'] ),
			array( 'title' => 'x', 'reporter_id' => 1 ),
			array( 'title' => 'x', 'project_id' => wp_generate_uuid4() ),
			array( 'title' => 'x', 'assignee_id' => get_current_user_id() ),
			array( 'title' => 'x', 'next_action' => 'fix' ),
			array( 'title' => 'x', 'assignee_id' => get_current_user_id(), 'next_action' => 'dance' ),
			array( 'title' => 'x', 'assignee_id' => $this->user( 'subscriber' ), 'next_action' => 'fix' ),
			array( 'title' => 'x', 'assignee_id' => 999999, 'next_action' => 'fix' ),
		);
		foreach ( $bad as $data ) {
			$this->assertSame( 400, $this->create( $data )->get_status(), wp_json_encode( $data ) );
		}
		$this->assertSame( 404, $this->create( array( 'title' => 'x', 'column_id' => wp_generate_uuid4() ) )->get_status(), 'a column of no board' );
		$this->assertSame( $before, $this->ticket_count(), 'nothing saved' );
	}

	/**
	 * 0.13.1: handed to a team member at once, like a handoff (who, what, by whom, a marker).
	 */
	public function test_hand_it_to_someone_when_making_it() {
		$member = $this->user( 'editor' );
		$other  = $this->user( 'editor' );
		wp_set_current_user( $member );
		$res = $this->create(
			array(
				'title'       => 'Fix the footer',
				'assignee_id' => (string) $other,
				'next_action' => 'fix',
			)
		);
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$row = Eh_Feedback_Store::get( 'tickets', $res->get_data()['id'] );
		$this->assertSame( array( (string) $other, 'fix', (string) $member ), array( (string) $row['assignee_id'], $row['next_action'], (string) $row['step_by'] ) );
		$this->assertSame( (string) $other, (string) $res->get_data()['assignee_id'], 'the answer already has it' );
		$comments = $this->request( 'GET', self::NS . '/tickets/' . $row['id'] . '/comments' )->get_data();
		$kinds    = array();
		foreach ( $comments as $c ) {
			if ( is_array( $c ) && null !== $c['marker'] ) {
				$kinds[] = $c['marker']['kind'] . ':' . (string) $c['marker']['action'];
			}
		}
		$this->assertSame( array( 'handoff:fix' ), $kinds );
	}
}
