<?php
/**
 * 0.15.2: example tickets on a fresh install.
 *
 * @package EhFeedback
 */

/**
 * Example tickets.
 */
class Test_Eh_Samples extends Eh_Test_Case {

	/**
	 * Starts every test as a fresh site: no tickets, examples never added.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Eh_Feedback_Schema::table( 'tickets' ) ) );
		delete_option( Eh_Feedback_Samples::OPTION );
	}

	/**
	 * A fresh site gets one example per stage, team only, assigned to the team member who
	 * installed it; a second run adds nothing.
	 */
	public function test_fresh_site_gets_examples_once() {
		$owner = $this->user( 'administrator' );
		wp_set_current_user( $owner );

		$ids = Eh_Feedback_Samples::maybe_add();
		$this->assertCount( count( Eh_Feedback_Samples::examples() ), $ids );

		$stages = array();
		foreach ( $ids as $id ) {
			$t = Eh_Feedback_Store::get( 'tickets', $id );
			$this->assertSame( Eh_Feedback_Permissions::VIS_MEMBERS, $t['visibility'], 'clients never see examples' );
			$this->assertStringStartsWith( 'Example: ', $t['title'] );
			$this->assertSame( 'md', $t['body_format'] );
			$col      = Eh_Feedback_Store::get( 'columns', $t['column_id'] );
			$stages[] = $col['stage'];
			if ( '' !== $t['next_action'] ) {
				$this->assertSame( $owner, (int) $t['assignee_id'] );
				$this->assertContains( $t['next_action'], Eh_Feedback_Board::NEXT_ACTIONS );
			}
		}
		$this->assertSame( array( 'new', 'new', 'work', 'review', 'done' ), $stages );

		$this->assertSame( array(), Eh_Feedback_Samples::maybe_add(), 'only once' );
	}

	/**
	 * Deleted examples do not come back.
	 */
	public function test_deleted_examples_stay_deleted() {
		global $wpdb;
		Eh_Feedback_Samples::maybe_add();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Eh_Feedback_Schema::table( 'tickets' ) ) );
		$this->assertSame( array(), Eh_Feedback_Samples::maybe_add() );
	}

	/**
	 * A site that already has tickets (an update, or a re-activation) gets none, ever.
	 */
	public function test_site_with_tickets_gets_none() {
		$this->ticket( array( 'title' => 'Real one' ) );
		$this->assertSame( array(), Eh_Feedback_Samples::maybe_add() );
		$this->assertSame( array(), get_option( Eh_Feedback_Samples::OPTION ) );
	}

	/**
	 * Installed without a signed-in team member (e.g. WP-CLI): examples, but nobody assigned.
	 */
	public function test_no_user_means_nobody_assigned() {
		wp_set_current_user( 0 );
		foreach ( Eh_Feedback_Samples::maybe_add() as $id ) {
			$t = Eh_Feedback_Store::get( 'tickets', $id );
			$this->assertNull( $t['assignee_id'] );
			$this->assertNull( $t['reporter_id'] );
		}
	}
}
