<?php
/**
 * 0.13.3: the team's extras in the feedback button (priority, who can see it, who it is for and
 * what to do), and changing a ticket's kind and page on the board.
 *
 * @package EhFeedback
 */

/**
 * Team extras and kind/page changes.
 */
class Test_Eh_Team_Intake extends Eh_Rest_Test_Case {

	const NS = '/eh-feedback/v1';

	/**
	 * Team members see the team in the session; clients do not.
	 */
	public function test_session_lists_the_team_for_the_team_only() {
		$member = $this->user( 'editor' );
		wp_set_current_user( $member );
		$d = $this->request( 'GET', self::NS . '/session' )->get_data();
		$this->assertArrayHasKey( 'team', $d );
		$ids = wp_list_pluck( $d['team']['people'], 'id' );
		$this->assertContains( (string) $member, $ids );
		$this->assertSame( Eh_Feedback_Board::NEXT_ACTION_CHOICES, $d['team']['actions'] );
		// 0.14.3: the board's columns, for "Status".
		$this->assertNotEmpty( $d['team']['columns'] );
		$this->assertSame( array( 'id', 'name', 'done' ), array_keys( $d['team']['columns'][0] ) );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertArrayNotHasKey( 'team', $this->request( 'GET', self::NS . '/session' )->get_data() );
	}

	/**
	 * A team member sends feedback with the extras: saved like the board's "+ New ticket".
	 */
	public function test_team_sends_with_extras() {
		$member = $this->user( 'editor' );
		$other  = $this->user( 'editor' );
		wp_set_current_user( $member );
		$res = $this->post_ticket(
			$this->body(
				array(
					'team' => array(
						'priority'    => 'urgent',
						'visibility'  => 'members',
						'assignee_id' => (string) $other,
						'next_action' => 'fix',
					),
				)
			)
		);
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$t = $this->ticket_by_number( $res->get_data()['number'] );
		$this->assertSame( array( 'urgent', 'members', (string) $other, 'fix', (string) $member ), array( $t['priority'], $t['visibility'], (string) $t['assignee_id'], $t['next_action'], (string) $t['step_by'] ) );

		// Priority and visibility alone are fine too.
		$res = $this->post_ticket( $this->body( array( 'team' => array( 'priority' => 'low', 'visibility' => 'client' ) ) ) );
		$this->assertSame( 201, $res->get_status() );
		$t = $this->ticket_by_number( $res->get_data()['number'] );
		$this->assertSame( array( 'low', 'client' ), array( $t['priority'], $t['visibility'] ) );
		$this->assertEmpty( $t['assignee_id'] );
	}

	/**
	 * 0.14.3: a team member picks the Status (a column of this board) and a Due date, as on the ticket.
	 */
	public function test_team_sends_status_and_due() {
		wp_set_current_user( $this->user( 'editor' ) );
		$columns = $this->request( 'GET', self::NS . '/session' )->get_data()['team']['columns'];
		$last    = end( $columns );
		$res     = $this->post_ticket( $this->body( array( 'team' => array( 'column_id' => $last['id'], 'due_date' => '2027-01-15' ) ) ) );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$t = $this->ticket_by_number( $res->get_data()['number'] );
		$this->assertSame( array( $last['id'], '2027-01-15' ), array( $t['column_id'], $t['due_date'] ) );
	}

	/**
	 * Clients may not send the extras; bad extras are refused; nothing is saved.
	 */
	public function test_extras_are_for_the_team_and_checked() {
		$client = $this->user( 'subscriber' );
		wp_set_current_user( $client );
		$before = $this->ticket_count();
		$this->assertRefused( 403, 'no_permission', $this->post_ticket( $this->body( array( 'team' => array( 'priority' => 'urgent' ) ) ) ) );

		wp_set_current_user( $this->user( 'editor' ) );
		$bad = array(
			array( 'priority' => 'asap' ),
			array( 'visibility' => 'public' ),
			array( 'assignee_id' => (string) get_current_user_id() ),
			array( 'next_action' => 'fix' ),
			array( 'assignee_id' => (string) get_current_user_id(), 'next_action' => 'dance' ),
			array( 'assignee_id' => (string) $client, 'next_action' => 'fix' ),
			array( 'assignee_id' => array( 1 ), 'next_action' => 'fix' ),
			array( 'extra' => 1 ),
			// 0.14.3: Status and Due.
			array( 'column_id' => 'not-a-column' ),
			array( 'column_id' => '00000000-0000-4000-8000-000000000000' ),
			array( 'due_date' => '2026-02-30' ),
			array( 'due_date' => 'tomorrow' ),
		);
		foreach ( $bad as $team ) {
			$this->assertSame( 400, $this->post_ticket( $this->body( array( 'team' => $team ) ) )->get_status(), wp_json_encode( $team ) );
		}
		$this->assertSame( $before, $this->ticket_count(), 'nothing saved' );
	}

	/**
	 * The team changes a ticket's kind (a type of this board) and its page (a page of this site).
	 */
	public function test_change_kind_and_page() {
		wp_set_current_user( $this->user( 'editor' ) );
		$res = $this->post_ticket( $this->body() );
		$t   = $this->ticket_by_number( $res->get_data()['number'] );
		$url = self::NS . '/tickets/' . $t['id'] . '/update';
		$post = function ( $data ) use ( $url ) {
			return $this->request( 'POST', $url, (string) wp_json_encode( $data ), array( 'Content-Type' => 'application/json' ) );
		};

		$this->assertSame( 200, $post( array( 'type' => 'bug' ) )->get_status() );
		$row = Eh_Feedback_Store::get( 'tickets', $t['id'] );
		global $wpdb;
		$bug = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE type_key = %s', Eh_Feedback_Schema::table( 'ticket_types' ), 'bug' ) );
		$this->assertSame( (string) $bug, (string) $row['type_id'] );

		$this->assertSame( 200, $post( array( 'page_url' => home_url( '/about/?token=secret' ) ) )->get_status() );
		$row = Eh_Feedback_Store::get( 'tickets', $t['id'] );
		$this->assertSame( Eh_Feedback_Scrub::url( home_url( '/about/?token=secret' ) ), $row['page_url'], 'stored like the button stores it' );
		$this->assertStringNotContainsString( 'secret', $row['page_url'], 'secrets in the address are hidden' );
		$this->assertSame( 200, $post( array( 'page_url' => '' ) )->get_status() );
		$this->assertSame( '', (string) Eh_Feedback_Store::get( 'tickets', $t['id'] )['page_url'] );

		foreach ( array( array( 'type' => 'nope' ), array( 'type' => 3 ), array( 'page_url' => 'https://elsewhere.test/' ), array( 'page_url' => 'javascript:alert(1)' ), array( 'page_url' => 5 ) ) as $data ) {
			$this->assertSame( 400, $post( $data )->get_status(), wp_json_encode( $data ) );
		}

		// Clients may not.
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertContains( $post( array( 'type' => 'general' ) )->get_status(), array( 403, 404 ) ); // 404 when they cannot even see it.
	}
}
