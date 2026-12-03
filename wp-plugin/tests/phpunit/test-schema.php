<?php
/**
 * Tables, installer, default board, ticket numbers, uninstall clean-up.
 *
 * @package EhFeedback
 */

/**
 * Database setup.
 */
class Test_Eh_Schema extends Eh_Test_Case {

	/**
	 * Whether a real (not temporary) table exists.
	 *
	 * @param string $name Full table name.
	 * @return bool
	 */
	private function table_exists( $name ) {
		global $wpdb;
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
	}

	/**
	 * Every table exists and every row has a UUID key and a last-changed time (for the later sync).
	 */
	public function test_every_table_has_uuid_and_updated_at() {
		global $wpdb;
		foreach ( Eh_Feedback_Schema::table_keys() as $key ) {
			$name = Eh_Feedback_Schema::table( $key );
			$this->assertTrue( $this->table_exists( $name ), $name );
			$cols = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $name ), ARRAY_A ) as $col ) {
				$cols[ $col['Field'] ] = $col;
			}
			$this->assertSame( 'char(36)', $cols['id']['Type'], "$key.id" );
			$this->assertSame( 'PRI', $cols['id']['Key'], "$key.id is the primary key" );
			$this->assertArrayHasKey( 'updated_at', $cols, $key );
			$this->assertArrayHasKey( 'created_at', $cols, $key );
		}
		$this->assertSame( Eh_Feedback_Schema::VERSION, get_option( Eh_Feedback_Schema::VERSION_OPTION ) );
	}

	/**
	 * Running the installer again changes nothing (no duplicate board, no table changes).
	 * Also catches dbDelta formatting mistakes that would rewrite columns on every upgrade.
	 */
	public function test_installer_is_repeatable() {
		global $wpdb;
		$this->assertSame( array(), Eh_Feedback_Schema::install() );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Eh_Feedback_Schema::table( 'projects' ) ) ) );
		$this->assertSame( 4, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Eh_Feedback_Schema::table( 'columns' ) ) ) );
	}

	/**
	 * An older stored version triggers the upgrade on the next request.
	 */
	public function test_upgrade_runs_when_version_differs() {
		update_option( Eh_Feedback_Schema::VERSION_OPTION, '0' );
		update_option( Eh_Feedback_Schema::LEGACY_OPTION, array( 'project_key' => 'pk_x' ) );
		Eh_Feedback_Schema::maybe_upgrade();
		$this->assertSame( Eh_Feedback_Schema::VERSION, get_option( Eh_Feedback_Schema::VERSION_OPTION ) );
		$this->assertFalse( get_option( Eh_Feedback_Schema::LEGACY_OPTION ), 'old connector setting removed' );
	}

	/**
	 * Default board: four columns (last is Done), five ticket types, General is the default.
	 */
	public function test_default_board() {
		global $wpdb;
		$cols = $wpdb->get_results(
			$wpdb->prepare( 'SELECT name, is_done FROM %i WHERE project_id = %s ORDER BY position', Eh_Feedback_Schema::table( 'columns' ), $this->project['id'] ),
			ARRAY_A
		);
		$this->assertSame( array( 'New', 'In progress', 'Ready for review', 'Done' ), wp_list_pluck( $cols, 'name' ) );
		$this->assertSame( array( '0', '0', '0', '1' ), array_map( 'strval', wp_list_pluck( $cols, 'is_done' ) ) );

		$types = $wpdb->get_results(
			$wpdb->prepare( 'SELECT type_key, is_default, fields FROM %i WHERE project_id = %s ORDER BY position', Eh_Feedback_Schema::table( 'ticket_types' ), $this->project['id'] ),
			ARRAY_A
		);
		$this->assertSame( array( 'general', 'bug', 'content_change', 'design_tweak', 'question' ), wp_list_pluck( $types, 'type_key' ) );
		$this->assertSame( '1', (string) $types[0]['is_default'] );
		$this->assertCount( 3, json_decode( $types[1]['fields'], true ) );
		$this->assertSame( 'own', $this->project['client_visibility'], 'clients see their own feedback by default' );
	}

	/**
	 * Tickets get increasing numbers, the default type and the first open column.
	 */
	public function test_new_tickets_are_numbered() {
		$a = $this->ticket();
		$b = $this->ticket();
		$this->assertSame( (int) $a['number'] + 1, (int) $b['number'] );
		$this->assertTrue( Eh_Feedback_Store::is_uuid( $a['id'] ) );
		$this->assertNotSame( $a['id'], $b['id'] );
		$this->assertSame( $this->column( false )['id'], $a['column_id'] );
		$this->assertSame( $a['created_at'], $a['updated_at'] );
	}

	/**
	 * Updates refresh the last-changed time; unknown table names are refused.
	 */
	public function test_store_guards() {
		$t = $this->ticket();
		global $wpdb;
		$wpdb->update( Eh_Feedback_Schema::table( 'tickets' ), array( 'updated_at' => '2000-01-01 00:00:00' ), array( 'id' => $t['id'] ) );
		Eh_Feedback_Store::update( 'tickets', $t['id'], array( 'title' => 'Hi' ) );
		$this->assertNotSame( '2000-01-01 00:00:00', Eh_Feedback_Store::get( 'tickets', $t['id'] )['updated_at'] );

		$this->expectException( InvalidArgumentException::class );
		Eh_Feedback_Schema::table( 'users' );
	}

	/**
	 * Uninstall keeps everything unless the owner ticked the box.
	 */
	public function test_uninstall_keeps_data_by_default() {
		update_option( Eh_Feedback_Roles::OPTION, array( 'subscriber' => 'none' ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'eh-feedback/eh-feedback.php' );
		}
		require dirname( __DIR__, 2 ) . '/eh-feedback/uninstall.php';

		foreach ( Eh_Feedback_Schema::table_keys() as $key ) {
			$this->assertTrue( $this->table_exists( Eh_Feedback_Schema::table( $key ) ), $key );
		}
		$this->assertNotNull( Eh_Feedback_Store::default_project() );
		$this->assertSame( array( 'subscriber' => 'none' ), get_option( Eh_Feedback_Roles::OPTION ) );
	}

	/**
	 * With "delete all data" ticked, uninstall removes the tables, settings and uploads folder.
	 */
	public function test_uninstall_deletes_everything_when_ticked() {
		global $wpdb;
		update_option( Eh_Feedback_Settings::OPTION, array( 'delete_on_uninstall' => true ) );
		update_option( Eh_Feedback_Roles::OPTION, array( 'subscriber' => 'none' ) );
		$dir = Eh_Feedback_Schema::upload_dir();
		$this->assertNotSame( '', $dir );
		wp_mkdir_p( $dir . '/2026' );
		file_put_contents( $dir . '/2026/shot.webp', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$outside = dirname( $dir ) . '/eh-keep-me.txt';
		file_put_contents( $outside, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		// Real DROP/CREATE here (the test suite normally turns them into temporary tables).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		try {
			$this->assertTrue( Eh_Feedback_Schema::uninstall_site() );
			foreach ( Eh_Feedback_Schema::table_keys() as $key ) {
				$this->assertFalse( $this->table_exists( Eh_Feedback_Schema::table( $key ) ), $key );
			}
			$this->assertFalse( get_option( Eh_Feedback_Roles::OPTION ) );
			$this->assertFalse( get_option( Eh_Feedback_Settings::OPTION ) );
			$this->assertFalse( get_option( Eh_Feedback_Schema::VERSION_OPTION ) );
			$this->assertFalse( is_dir( $dir ), 'uploads folder removed' );
			$this->assertFileExists( $outside, 'nothing outside our folder is touched' );
		} finally {
			// Put the tables and default board back for the other tests, and keep them
			// (DROP/CREATE already ended the test's transaction).
			Eh_Feedback_Schema::install();
			$wpdb->query( 'COMMIT' );
			wp_delete_file( $outside );
		}
	}
}
