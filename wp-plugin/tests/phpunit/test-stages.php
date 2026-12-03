<?php
/**
 * 0.15.0: fixed stages. Every board runs New → In progress (the team's own columns) → Ready for
 * review → Done; a ticket moves to the stage of its next step on its own.
 *
 * @package EhFeedback
 */

/**
 * Fixed stages.
 */
class Test_Eh_Stages extends Eh_Rest_Test_Case {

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
	 * A handoff step as the current user.
	 *
	 * @param array<string,mixed> $t    Ticket.
	 * @param array<string,mixed> $data Body.
	 * @return WP_REST_Response
	 */
	private function step( $t, $data ) {
		return $this->post( '/tickets/' . $t['id'] . '/review', $data );
	}

	/**
	 * The stage a ticket sits in now.
	 *
	 * @param array<string,mixed> $t Ticket.
	 * @return string
	 */
	private function where( $t ) {
		$row = Eh_Feedback_Store::get( 'tickets', $t['id'] );
		return Eh_Feedback_Board::stage_of( Eh_Feedback_Store::get( 'columns', $row['column_id'] ) );
	}

	/**
	 * The board's columns as "stage:name", in board order.
	 *
	 * @return string[]
	 */
	private function board() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %s ORDER BY position ASC', Eh_Feedback_Schema::table( 'columns' ), $this->project['id'] ), ARRAY_A ) as $c ) {
			$out[] = Eh_Feedback_Board::stage_of( $c ) . ':' . $c['name'];
		}
		return $out;
	}

	/**
	 * A new board has the four stages, and the board answer tells the dashboard each column's stage.
	 */
	public function test_default_board_has_the_stages() {
		$this->assertSame( array( 'new:New', 'work:In progress', 'review:Ready for review', 'done:Done' ), $this->board() );
		wp_set_current_user( $this->user( 'editor' ) );
		$cols = $this->request( 'GET', self::NS . '/board' )->get_data()['columns'];
		$this->assertSame( array( 'new', 'work', 'review', 'done' ), array_column( $cols, 'stage' ) );
	}

	/**
	 * An older board (no stages yet) gets them on upgrade, keeping every column and ticket.
	 */
	public function test_an_older_board_is_upgraded() {
		global $wpdb;
		$table = Eh_Feedback_Schema::table( 'columns' );
		$t     = $this->ticket();
		// A custom board from before 0.15.0: no stage, done column first, a grouped column.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE project_id = %s AND id <> %s', $table, $this->project['id'], $t['column_id'] ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET name = 'To do', stage = '', position = 5 WHERE id = %s", $table, $t['column_id'] ) );
		$group = wp_generate_uuid4();
		foreach ( array( array( 'Shipped', 0, 1 ), array( 'Doing', 6, 0 ), array( 'QA review', 7, 0 ), array( 'Blocked', 8, 0 ) ) as $c ) {
			Eh_Feedback_Store::insert(
				'columns',
				array(
					'project_id' => $this->project['id'],
					'name'       => $c[0],
					'position'   => $c[1],
					'is_done'    => $c[2],
					'group_id'   => 'QA review' === $c[0] || 'Doing' === $c[0] ? $group : null,
				)
			);
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET stage = '' WHERE project_id = %s", $table, $this->project['id'] ) );

		Eh_Feedback_Board::ensure_stages();
		$this->assertSame( array( 'new:To do', 'work:Doing', 'work:Blocked', 'review:QA review', 'done:Shipped' ), $this->board() );
		$this->assertNull( $this->stage( 'review' )['group_id'], 'groups live inside In progress only' );
		$this->assertSame( $group, $this->stage( 'work' )['group_id'], 'an In progress column keeps its group' );
		$this->assertSame( 'new', $this->where( $t ), 'tickets stay where they were' );

		// Running it again changes nothing.
		Eh_Feedback_Board::ensure_stages();
		$this->assertSame( array( 'new:To do', 'work:Doing', 'work:Blocked', 'review:QA review', 'done:Shipped' ), $this->board() );
	}

	/**
	 * A board missing stages gets the missing columns added.
	 */
	public function test_missing_stages_are_added() {
		global $wpdb;
		$table = Eh_Feedback_Schema::table( 'columns' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE project_id = %s AND name IN ('In progress', 'Ready for review', 'Done')", $table, $this->project['id'] ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET stage = '' WHERE project_id = %s", $table, $this->project['id'] ) );
		Eh_Feedback_Board::ensure_stages();
		$this->assertSame( array( 'new:New', 'work:In progress', 'review:Ready for review', 'done:Done' ), $this->board() );
	}

	/**
	 * Assigned work leaves New for In progress; finished work waits in Ready for review; "needs
	 * changes" goes back to In progress; Close goes to Done; handing off again reopens it.
	 */
	public function test_tickets_follow_their_step() {
		$manager = $this->user( 'editor' );
		$dev     = $this->user( 'editor' );
		$t       = $this->ticket();
		$this->assertSame( 'new', $this->where( $t ) );

		wp_set_current_user( $manager );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'fix' ) )->get_status() );
		$this->assertSame( 'work', $this->where( $t ), 'assigned: In progress' );

		// Moved by hand to another In progress column, a new work step leaves it there.
		$blocked = $this->post( '/columns/create', array( 'name' => 'Blocked', 'position' => 1 ) )->get_data();
		$this->post( '/ticket-moves', array( 'moves' => array( array( 'id' => $t['id'], 'column_id' => $blocked['id'], 'position' => 1 ) ) ) );
		$here = Eh_Feedback_Store::get( 'tickets', $t['id'] )['column_id'];
		$this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'write' ) );
		$this->assertSame( $here, Eh_Feedback_Store::get( 'tickets', $t['id'] )['column_id'], 'already In progress: stays in its column' );

		wp_set_current_user( $dev );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'done' ) )->get_status() );
		$this->assertSame( 'review', $this->where( $t ), 'done work: Ready for review' );

		wp_set_current_user( $manager );
		$this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $manager, 'next_action' => 'check' ) );
		$this->assertSame( 'review', $this->where( $t ), 'a check stays in review' );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'changes', 'comment' => 'Button still red' ) )->get_status() );
		$this->assertSame( 'work', $this->where( $t ), 'needs changes: back to In progress' );

		$this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'review' ) );
		$this->assertSame( 'review', $this->where( $t ), 'handed a review: Ready for review' );

		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'close' ) )->get_status() );
		$this->assertSame( 'done', $this->where( $t ) );
		$this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'fix' ) );
		$this->assertSame( 'work', $this->where( $t ), 'reopened into In progress' );
	}

	/**
	 * An answered question goes back without moving the ticket.
	 */
	public function test_an_answer_does_not_move_the_ticket() {
		$manager = $this->user( 'editor' );
		$client  = $this->user( 'subscriber' );
		$t       = $this->ticket( array( 'reporter_id' => $client ) );
		wp_set_current_user( $manager );
		$this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $client, 'next_action' => 'reply' ) );
		$this->assertSame( 'work', $this->where( $t ) );
		wp_set_current_user( $client );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'done', 'comment' => 'Blue please' ) )->get_status() );
		$this->assertSame( 'work', $this->where( $t ) );
	}

	/**
	 * A ticket made for someone leaves New at once; a column picked on purpose is kept.
	 */
	public function test_new_tickets_for_someone() {
		$manager = $this->user( 'editor' );
		$dev     = $this->user( 'editor' );
		$a       = $this->ticket();
		Eh_Feedback_Board::hand_new_ticket( $a, $manager, $dev, 'fix' );
		$this->assertSame( 'work', $this->where( $a ) );

		$b = $this->ticket( array( 'column_id' => $this->stage( 'done' )['id'] ) );
		Eh_Feedback_Board::hand_new_ticket( $b, $manager, $dev, 'fix' );
		$this->assertSame( 'done', $this->where( $b ), 'picked on purpose' );
	}

	/**
	 * New and Ready for review cannot be deleted or made Done; the last In progress and the last
	 * Done column stay; columns cannot leave their stage by moving.
	 */
	public function test_fixed_columns() {
		wp_set_current_user( $this->user( 'editor' ) );
		foreach ( array( 'new', 'review' ) as $s ) {
			$id = $this->stage( $s )['id'];
			$this->assertRefused( 409, 'fixed_column', $this->post( '/columns/' . $id . '/delete', array() ) );
			$this->assertRefused( 409, 'fixed_column', $this->post( '/columns/' . $id . '/update', array( 'is_done' => true ) ) );
			$this->assertSame( 200, $this->post( '/columns/' . $id . '/update', array( 'name' => 'Renamed ' . $s ) )->get_status(), 'renaming is fine' );
		}
		$work = $this->stage( 'work' )['id'];
		$done = $this->stage( 'done' )['id'];
		$this->assertRefused( 409, 'last_work_column', $this->post( '/columns/' . $work . '/delete', array() ) );
		$this->assertRefused( 409, 'last_work_column', $this->post( '/columns/' . $work . '/update', array( 'is_done' => true ) ) );
		$this->assertRefused( 409, 'last_done_column', $this->post( '/columns/' . $done . '/delete', array() ) );
		$this->assertRefused( 409, 'last_done_column', $this->post( '/columns/' . $done . '/update', array( 'is_done' => false ) ) );

		// A new column joins In progress, wherever it was asked to go.
		$res = $this->post( '/columns/create', array( 'name' => 'Waiting', 'position' => 99 ) );
		$this->assertSame( 'work', $res->get_data()['stage'] );
		$this->assertSame( array( 'new:Renamed new', 'work:In progress', 'work:Waiting', 'review:Renamed review', 'done:Done' ), $this->board() );

		// Moving Done to the front is put back.
		$this->post( '/column-moves', array( 'moves' => array( array( 'id' => $done, 'position' => -1 ) ) ) );
		$this->assertSame( 'done:Done', $this->board()[4] );

		// An In progress column can become Done and back; it then sits with its stage.
		$this->assertSame( 200, $this->post( '/columns/' . $work . '/update', array( 'is_done' => true ) )->get_status() );
		$this->assertSame( array( 'new:Renamed new', 'work:Waiting', 'review:Renamed review', 'done:In progress', 'done:Done' ), $this->board() );
		$this->assertSame( 200, $this->post( '/columns/' . $work . '/update', array( 'is_done' => false ) )->get_status() );
		$this->assertSame( 'work', Eh_Feedback_Board::stage_of( Eh_Feedback_Store::get( 'columns', $work ) ) );
	}

	/**
	 * 0.15.1: a "No action needed" column sits in Notes & resources after Done, leaves its group and
	 * doesn't count as In progress; New, Ready for review and Done can't be one.
	 */
	public function test_notes_columns_sit_after_done() {
		wp_set_current_user( $this->user( 'editor' ) );
		$work  = $this->stage( 'work' )['id'];
		$group = wp_generate_uuid4();
		$res   = $this->post( '/columns/create', array( 'name' => 'Resources', 'position' => 1 ) )->get_data();
		Eh_Feedback_Store::update( 'columns', $res['id'], array( 'group_id' => $group ) );

		$this->assertSame( 200, $this->post( '/columns/' . $res['id'] . '/update', array( 'no_action' => true ) )->get_status() );
		$this->assertSame( array( 'new:New', 'work:In progress', 'review:Ready for review', 'done:Done', 'notes:Resources' ), $this->board() );
		$this->assertNull( Eh_Feedback_Store::get( 'columns', $res['id'] )['group_id'], 'groups live inside In progress only' );
		$cols = $this->request( 'GET', self::NS . '/board' )->get_data()['columns'];
		$this->assertSame( array( 'new', 'work', 'review', 'done', 'notes' ), array_column( $cols, 'stage' ) );
		$this->assertSame( $work, $this->stage( 'work' )['id'], 'a notes column is never the In progress column' );

		// Moving it to the front is put back.
		$this->post( '/column-moves', array( 'moves' => array( array( 'id' => $res['id'], 'position' => -1 ) ) ) );
		$this->assertSame( 'notes:Resources', $this->board()[4] );

		// Fixed columns, Done columns and the last In progress column can't be marked.
		foreach ( array( 'new', 'review', 'done' ) as $s ) {
			$this->assertRefused( 409, 'fixed_column', $this->post( '/columns/' . $this->stage( $s )['id'] . '/update', array( 'no_action' => true ) ) );
		}
		$this->assertRefused( 409, 'last_work_column', $this->post( '/columns/' . $work . '/update', array( 'no_action' => true ) ) );

		// A second notes column joins the area (keeping board order: it was left of Resources); one can be deleted (none has to stay).
		$more = $this->post( '/columns/create', array( 'name' => 'Notes', 'position' => 2 ) )->get_data();
		$this->assertSame( 200, $this->post( '/columns/' . $more['id'] . '/update', array( 'no_action' => true ) )->get_status() );
		$this->assertSame( array( 'new:New', 'work:In progress', 'review:Ready for review', 'done:Done', 'notes:Notes', 'notes:Resources' ), $this->board() );
		$this->assertSame( 200, $this->post( '/columns/' . $more['id'] . '/delete', array() )->get_status() );

		// Unmarked, it goes back into In progress (at its end).
		$this->assertSame( 200, $this->post( '/columns/' . $res['id'] . '/update', array( 'no_action' => false ) )->get_status() );
		$this->assertSame( array( 'new:New', 'work:In progress', 'work:Resources', 'review:Ready for review', 'done:Done' ), $this->board() );
	}

	/**
	 * 0.15.1: a ticket in Notes & resources stays there whatever its step; Close only ends the step.
	 * No ticket is ever moved into a notes column.
	 */
	public function test_notes_tickets_never_move_on_their_own() {
		$manager = $this->user( 'editor' );
		$dev     = $this->user( 'editor' );
		wp_set_current_user( $manager );
		$res = $this->post( '/columns/create', array( 'name' => 'Resources', 'position' => 1 ) )->get_data();
		$this->post( '/columns/' . $res['id'] . '/update', array( 'no_action' => true ) );
		// Even dragged to the front (it is put back after Done), it is never a move's target.
		$this->post( '/column-moves', array( 'moves' => array( array( 'id' => $res['id'], 'position' => 0 ) ) ) );
		$t = $this->ticket( array( 'column_id' => $res['id'] ) );

		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'fix' ) )->get_status() );
		$this->assertSame( 'notes', $this->where( $t ), 'assigned: stays' );
		wp_set_current_user( $dev );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'done' ) )->get_status() );
		$this->assertSame( 'notes', $this->where( $t ), 'done: stays' );
		wp_set_current_user( $manager );
		$this->step( $t, array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'check' ) );
		$this->assertSame( 'notes', $this->where( $t ), 'a check: stays' );
		wp_set_current_user( $dev );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'changes', 'comment' => 'More links' ) )->get_status() );
		$this->assertSame( 'notes', $this->where( $t ), 'needs changes: stays' );
		wp_set_current_user( $manager );
		$this->assertSame( 200, $this->step( $t, array( 'decision' => 'close' ) )->get_status() );
		$this->assertSame( 'notes', $this->where( $t ), 'close: stays' );
		$row = Eh_Feedback_Store::get( 'tickets', $t['id'] );
		$this->assertEmpty( $row['assignee_id'] );
		$this->assertEmpty( $row['signoff'] );

		// A ticket elsewhere is never moved into a notes column.
		$u = $this->ticket();
		Eh_Feedback_Board::hand_new_ticket( $u, $manager, $dev, 'fix' );
		$this->assertSame( 'work', $this->where( $u ) );
		$this->step( $u, array( 'decision' => 'handoff', 'assignee_id' => $dev, 'next_action' => 'review' ) );
		$this->assertSame( 'review', $this->where( $u ) );
		wp_set_current_user( $dev );
		$this->assertSame( 200, $this->step( $u, array( 'decision' => 'changes', 'comment' => 'Again' ) )->get_status() );
		$this->assertSame( 'work', $this->where( $u ), 'needs changes: In progress, not Resources' );
	}

	/**
	 * 0.15.1: on upgrade a flagged column goes to Notes & resources and is never New or review (a
	 * flagged New from 0.15.0 is put right, with a fresh New); a Done column loses the flag; running
	 * it again changes nothing.
	 */
	public function test_upgrade_puts_flagged_columns_in_notes() {
		global $wpdb;
		$table = Eh_Feedback_Schema::table( 'columns' );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET name = 'Resources', no_action = 1 WHERE id = %s", $table, $this->stage( 'new' )['id'] ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET no_action = 1 WHERE project_id = %s AND is_done = 1', $table, $this->project['id'] ) );
		$expect = array( 'new:New', 'work:In progress', 'review:Ready for review', 'done:Done', 'notes:Resources' );
		Eh_Feedback_Board::ensure_stages();
		$this->assertSame( $expect, $this->board() );
		$this->assertSame( '0', (string) $this->stage( 'done' )['no_action'], 'a Done column loses the flag' );
		Eh_Feedback_Board::ensure_stages();
		$this->assertSame( $expect, $this->board() );
	}
}
