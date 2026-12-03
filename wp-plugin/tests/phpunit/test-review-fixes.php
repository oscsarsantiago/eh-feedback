<?php
/**
 * Review fixes of PR #18: install lock, uninstall folder fallback, ticket numbers.
 *
 * @package EhFeedback
 */

/**
 * Robustness tests.
 */
class Test_Eh_Review_Fixes extends Eh_Test_Case {

	/**
	 * Number of rows in one of our tables.
	 *
	 * @param string $key Table key.
	 * @return int
	 */
	private function count_rows( $key ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Eh_Feedback_Schema::table( $key ) ) );
	}

	/**
	 * While one request installs, a second one (arriving at the same time after an update) does
	 * nothing, so the default board is never added twice.
	 */
	public function test_install_lock_prevents_a_second_board() {
		$this->assertTrue( Eh_Feedback_Schema::acquire_lock(), 'first request gets the lock' );
		$this->assertFalse( Eh_Feedback_Schema::acquire_lock(), 'second request does not' );

		update_option( Eh_Feedback_Schema::VERSION_OPTION, '0' );
		$this->assertNull( Eh_Feedback_Schema::install(), 'second request skips the install' );
		Eh_Feedback_Schema::maybe_upgrade();
		$this->assertSame( '0', get_option( Eh_Feedback_Schema::VERSION_OPTION ) );
		$this->assertSame( 1, $this->count_rows( 'projects' ) );

		Eh_Feedback_Schema::release_lock();
		Eh_Feedback_Schema::maybe_upgrade();
		$this->assertSame( Eh_Feedback_Schema::VERSION, get_option( Eh_Feedback_Schema::VERSION_OPTION ) );
		$this->assertSame( 1, $this->count_rows( 'projects' ) );
		$this->assertSame( 4, $this->count_rows( 'columns' ) );
		$this->assertSame( 5, $this->count_rows( 'ticket_types' ) );
		$this->assertTrue( Eh_Feedback_Schema::acquire_lock(), 'the install released its lock' );
		Eh_Feedback_Schema::release_lock();
	}

	/**
	 * A lock left behind by a crashed request is taken over after a while.
	 */
	public function test_stale_lock_is_taken_over() {
		global $wpdb;
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => Eh_Feedback_Schema::LOCK_OPTION,
				'option_value' => (string) ( time() - Eh_Feedback_Schema::LOCK_TTL - 10 ),
				'autoload'     => 'no',
			)
		);
		$this->assertTrue( Eh_Feedback_Schema::acquire_lock() );
		Eh_Feedback_Schema::release_lock();
	}

	/**
	 * "Delete all data" removes the uploads folder even when WordPress' file system API cannot be
	 * used (hosts that ask for FTP details), and never follows a link out of the folder.
	 */
	public function test_upload_folder_fallback_delete() {
		$dir = Eh_Feedback_Schema::upload_dir();
		wp_mkdir_p( $dir . '/2026/11' );
		file_put_contents( $dir . '/2026/11/shot.webp', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		file_put_contents( $dir . '/index.php', '<?php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$outside = trailingslashit( get_temp_dir() ) . 'eh-outside-' . wp_generate_password( 8, false );
		wp_mkdir_p( $outside );
		file_put_contents( $outside . '/keep.txt', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertTrue( symlink( $outside, $dir . '/link-out' ) );
		$this->assertTrue( symlink( $outside . '/keep.txt', $dir . '/2026/file-link' ) );

		add_filter( 'eh_feedback_uninstall_use_wp_filesystem', '__return_false' );
		Eh_Feedback_Schema::delete_upload_dir();
		remove_filter( 'eh_feedback_uninstall_use_wp_filesystem', '__return_false' );

		$this->assertFalse( file_exists( $dir ), 'folder removed' );
		$this->assertFileExists( $outside . '/keep.txt', 'link targets untouched' );
		$this->assertDirectoryExists( $outside );
		Eh_Feedback_Schema::delete_tree( $outside );
		$this->assertFalse( file_exists( $outside ) );
	}

	/**
	 * The folder itself being a link is never followed.
	 */
	public function test_upload_folder_that_is_a_link_is_left_alone() {
		$dir     = Eh_Feedback_Schema::upload_dir();
		$outside = trailingslashit( get_temp_dir() ) . 'eh-outside-' . wp_generate_password( 8, false );
		wp_mkdir_p( $outside );
		file_put_contents( $outside . '/keep.txt', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( file_exists( $dir ) ) {
			Eh_Feedback_Schema::delete_tree( $dir );
		}
		$this->assertTrue( symlink( $outside, $dir ) );

		add_filter( 'eh_feedback_uninstall_use_wp_filesystem', '__return_false' );
		Eh_Feedback_Schema::delete_upload_dir();
		remove_filter( 'eh_feedback_uninstall_use_wp_filesystem', '__return_false' );
		$this->assertFalse( Eh_Feedback_Schema::delete_tree( $dir ), 'delete_tree refuses a link' );

		$this->assertFileExists( $outside . '/keep.txt' );
		unlink( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		Eh_Feedback_Schema::delete_tree( $outside );
	}

	/**
	 * A new board numbers its tickets 1, 2, 3 (never 0, never twice).
	 */
	public function test_ticket_numbers_start_at_one_and_count_up() {
		$project = Eh_Feedback_Store::insert(
			'projects',
			array(
				'name'          => 'Second',
				'ticket_prefix' => 'SEC',
			)
		);
		$numbers = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$id        = Eh_Feedback_Store::create_ticket(
				array(
					'project_id' => $project,
					'type_id'    => wp_generate_uuid4(),
					'column_id'  => wp_generate_uuid4(),
				)
			);
			$numbers[] = (int) Eh_Feedback_Store::get( 'tickets', $id )['number'];
		}
		$this->assertSame( array( 1, 2, 3 ), $numbers );
	}

	/**
	 * A counter that was set back (restore, hand edit) or to 0 never gives a duplicate or a 0:
	 * the clash is caught by the unique key, the counter is repaired, and the ticket still saves.
	 */
	public function test_ticket_numbers_survive_a_broken_counter() {
		global $wpdb;
		$seen = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$seen[] = (int) $this->ticket()['number'];
		}
		foreach ( array( 1, 0 ) as $bad ) {
			$wpdb->update( Eh_Feedback_Schema::table( 'projects' ), array( 'next_ticket_number' => $bad ), array( 'id' => $this->project['id'] ) );
			$number = (int) $this->ticket()['number'];
			$this->assertGreaterThan( 0, $number );
			$this->assertNotContains( $number, $seen, "counter set to $bad" );
			$seen[] = $number;
		}
		$this->assertSame( max( $seen ) + 1, (int) Eh_Feedback_Store::get( 'projects', $this->project['id'] )['next_ticket_number'] );
		$this->assertSame(
			count( $seen ),
			(int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT number) FROM %i WHERE project_id = %s', Eh_Feedback_Schema::table( 'tickets' ), $this->project['id'] ) )
		);
	}
}
