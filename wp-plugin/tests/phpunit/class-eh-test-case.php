<?php
/**
 * Shared helpers for our tests. Each test runs inside a database transaction that WordPress
 * rolls back afterwards, so rows made here never leak into the next test.
 *
 * @package EhFeedback
 */

/**
 * Base test case.
 */
abstract class Eh_Test_Case extends WP_UnitTestCase {

	/**
	 * The site's project row.
	 *
	 * @var array<string,mixed>
	 */
	protected $project;

	/**
	 * Custom roles added by a test (removed afterwards: roles live in memory too).
	 *
	 * @var string[]
	 */
	private $added_roles = array();

	/**
	 * Fresh settings for every test.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( Eh_Feedback_Roles::OPTION );
		delete_option( Eh_Feedback_Settings::OPTION );
		Eh_Feedback_Permissions::flush();
		$this->project = Eh_Feedback_Store::default_project();
		$this->assertIsArray( $this->project, 'The installer made the default project.' );
		$this->set_client_visibility( 'own' );
	}

	/**
	 * Remove test roles.
	 */
	public function tear_down() {
		foreach ( $this->added_roles as $slug ) {
			remove_role( $slug );
		}
		$this->added_roles = array();
		Eh_Feedback_Permissions::flush();
		parent::tear_down();
	}

	/**
	 * Adds a custom role (as another plugin would).
	 *
	 * @param string             $slug Role slug.
	 * @param array<string,bool> $caps Capabilities.
	 */
	protected function add_test_role( $slug, array $caps ) {
		add_role( $slug, ucfirst( $slug ), $caps );
		$this->added_roles[] = $slug;
	}

	/**
	 * New user with a role ('' = no role on this site).
	 *
	 * @param string $role Role slug.
	 * @return int
	 */
	protected function user( $role ) {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$u  = new WP_User( $id );
		$u->set_role( $role );
		return $id;
	}

	/**
	 * Saves a role mapping as the settings page would.
	 *
	 * @param array<string,string> $map Role slug => Eh? role.
	 */
	protected function map_roles( array $map ) {
		update_option( Eh_Feedback_Roles::OPTION, Eh_Feedback_Roles::sanitize( $map ) );
	}

	/**
	 * Own / all clients' feedback for the project.
	 *
	 * @param string $value 'own' or 'all_clients'.
	 */
	protected function set_client_visibility( $value ) {
		Eh_Feedback_Store::update( 'projects', $this->project['id'], array( 'client_visibility' => $value ) );
		Eh_Feedback_Permissions::flush();
	}

	/**
	 * New ticket row (client-visible unless given).
	 *
	 * @param array<string,mixed> $data Columns.
	 * @return array<string,mixed>
	 */
	protected function ticket( array $data = array() ) {
		$id = Eh_Feedback_Store::create_ticket( $data + array( 'visibility' => 'client' ) );
		return Eh_Feedback_Store::get( 'tickets', $id );
	}

	/**
	 * A column of the board by stage (0.15.0): 'new', 'work' (In progress), 'review' or 'done'.
	 *
	 * @param string $stage Stage.
	 * @return array<string,mixed>
	 */
	protected function stage( $stage ) {
		return Eh_Feedback_Board::stage_column( $this->project['id'], $stage );
	}

	/**
	 * A column of the board by done-ness.
	 *
	 * @param bool $done Done column or not.
	 * @return array<string,mixed>
	 */
	protected function column( $done ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %s AND is_done = %d ORDER BY position LIMIT 1',
				Eh_Feedback_Schema::table( 'columns' ),
				$this->project['id'],
				$done ? 1 : 0
			),
			ARRAY_A
		);
	}

	/**
	 * Ticket IDs a user gets from a list query limited by Eh_Feedback_Permissions::ticket_where().
	 *
	 * @param int $user_id User.
	 * @return string[]
	 */
	protected function listed( $user_id ) {
		global $wpdb;
		$where = Eh_Feedback_Permissions::ticket_where( $user_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT t.id FROM %i t WHERE $where", Eh_Feedback_Schema::table( 'tickets' ) ) );
		$ids = array_map( 'strval', $ids );
		sort( $ids );
		return $ids;
	}
}
