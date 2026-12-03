<?php
/**
 * W5: the support banner (who sees it, one hour of quiet), settings cleaning, uninstall clean-up.
 *
 * @package EhFeedback
 */

/**
 * Support banner, settings and uninstall.
 */
class Test_Eh_Support extends Eh_Test_Case {

	/**
	 * Path of a stand-in dashboard file made by a test (removed afterwards), or ''.
	 *
	 * @var string
	 */
	private $made_build = '';

	/**
	 * Fresh page state.
	 */
	public function set_up() {
		parent::set_up();
		$this->reset_mounted();
		wp_set_current_user( 0 );
	}

	/**
	 * Forget that this request already drew a board (the flag is per request).
	 */
	private function reset_mounted() {
		$prop = new ReflectionProperty( 'Eh_Feedback_Dashboard', 'mounted' );
		$prop->setAccessible( true );
		$prop->setValue( null, false );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		if ( '' !== $this->made_build && file_exists( $this->made_build ) ) {
			unlink( $this->made_build ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test file.
		}
		$this->made_build = '';
		$_POST            = array();
		$_REQUEST         = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Makes sure a dashboard file exists (CI's PHPUnit job does not build it).
	 */
	private function fake_build() {
		$path = plugin_dir_path( EH_FEEDBACK_FILE ) . Eh_Feedback_Dashboard::FILE;
		if ( ! file_exists( $path ) ) {
			wp_mkdir_p( dirname( $path ) );
			file_put_contents( $path, '/* test */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test file.
			$this->made_build = $path;
		}
	}

	/**
	 * Dismissing hides the banner for exactly one hour, then it comes back.
	 */
	public function test_dismiss_hides_for_one_hour_only() {
		$uid = $this->user( 'editor' );
		$t   = 1800000000;
		$this->assertFalse( Eh_Feedback_Support::is_hidden( $uid, $t ), 'shown before any dismiss' );

		Eh_Feedback_Support::dismiss( $uid, $t );
		$this->assertTrue( Eh_Feedback_Support::is_hidden( $uid, $t + 1 ) );
		$this->assertTrue( Eh_Feedback_Support::is_hidden( $uid, $t + HOUR_IN_SECONDS - 1 ) );
		$this->assertFalse( Eh_Feedback_Support::is_hidden( $uid, $t + HOUR_IN_SECONDS ), 'back after one hour' );
		$this->assertFalse( Eh_Feedback_Support::is_hidden( $uid, $t + DAY_IN_SECONDS ), 'not hidden for days' );
		$this->assertSame( $t + HOUR_IN_SECONDS, (int) get_user_option( Eh_Feedback_Support::DISMISS_META, $uid ) );
	}

	/**
	 * Dismissing is per person; damaged or far-future values never hide it for long.
	 */
	public function test_dismiss_is_per_person_and_ignores_bad_values() {
		$a = $this->user( 'editor' );
		$b = $this->user( 'editor' );
		$t = 1800000000;
		Eh_Feedback_Support::dismiss( $a, $t );
		$this->assertTrue( Eh_Feedback_Support::is_hidden( $a, $t + 5 ) );
		$this->assertFalse( Eh_Feedback_Support::is_hidden( $b, $t + 5 ), 'another person still sees it' );

		foreach ( array( 'abc', '-5', array( 1 ), (string) ( $t + YEAR_IN_SECONDS ), '' ) as $bad ) {
			update_user_option( $b, Eh_Feedback_Support::DISMISS_META, $bad );
			$this->assertFalse( Eh_Feedback_Support::is_hidden( $b, $t ), 'bad value ignored: ' . wp_json_encode( $bad ) );
		}

		Eh_Feedback_Support::dismiss( 0, $t ); // A guest cannot dismiss anything (and nothing is stored).
		$this->assertFalse( Eh_Feedback_Support::is_hidden( 0, $t + 5 ) );
	}

	/**
	 * Only owners and team members may see it.
	 */
	public function test_who_sees_the_banner() {
		$this->add_test_role( 'eh_shop_customer', array( 'read' => true ) );
		$this->assertTrue( Eh_Feedback_Support::can_see( $this->user( 'administrator' ) ), 'owner' );
		$this->assertTrue( Eh_Feedback_Support::can_see( $this->user( 'editor' ) ), 'team member' );
		$this->assertFalse( Eh_Feedback_Support::can_see( $this->user( 'subscriber' ) ), 'client' );
		$this->assertFalse( Eh_Feedback_Support::can_see( $this->user( 'author' ) ), 'client' );
		$this->assertFalse( Eh_Feedback_Support::can_see( $this->user( 'eh_shop_customer' ) ), 'no access' );
		$this->assertFalse( Eh_Feedback_Support::can_see( 0 ), 'guest' );

		$this->map_roles( array( 'subscriber' => 'team' ) );
		$this->assertTrue( Eh_Feedback_Support::can_see( $this->user( 'subscriber' ) ), 'follows the owner\'s role choice' );
	}

	/**
	 * The banner html: team gets it with a plain https link and a nonce form; clients, guests nothing; hidden for an hour.
	 */
	public function test_render() {
		$team = $this->user( 'editor' );
		$html = Eh_Feedback_Support::render( $team, 'https://example.org/board/' );
		$this->assertStringContainsString( 'eh-feedback-support', $html );
		$this->assertStringContainsString( 'target="_blank"', $html );
		$this->assertStringContainsString( 'rel="noopener noreferrer"', $html );
		$this->assertStringContainsString( 'value="' . Eh_Feedback_Support::ACTION . '"', $html );
		$this->assertStringContainsString( '_wpnonce', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertSame( 1, preg_match_all( '/href="https:\/\/[^"]+"/', $html ), 'one plain https link' );

		$this->assertSame( '', Eh_Feedback_Support::render( $this->user( 'subscriber' ), 'https://example.org/' ), 'client' );
		$this->assertSame( '', Eh_Feedback_Support::render( 0, 'https://example.org/' ), 'guest' );

		Eh_Feedback_Support::dismiss( $team );
		$this->assertSame( '', Eh_Feedback_Support::render( $team, 'https://example.org/' ), 'quiet for an hour' );
		update_user_option( $team, Eh_Feedback_Support::DISMISS_META, time() - 5 );
		$this->assertNotSame( '', Eh_Feedback_Support::render( $team, 'https://example.org/' ), 'back after the hour' );
	}

	/**
	 * Messages come from the file, are plain text with https links, and take turns hour by hour.
	 */
	public function test_messages_file() {
		$list = Eh_Feedback_Support::messages();
		$this->assertNotEmpty( $list );
		$raw = include plugin_dir_path( EH_FEEDBACK_FILE ) . Eh_Feedback_Support::MESSAGES;
		$this->assertCount( count( $raw ), $list, 'every shipped message is valid' );
		$ids = array();
		foreach ( $list as $m ) {
			$this->assertSame( 0, strpos( $m['url'], 'https://' ) );
			$this->assertSame( wp_strip_all_tags( $m['text'] ), $m['text'], 'plain text' );
			$ids[] = $m['id'];
		}
		$this->assertSame( $ids, array_values( array_unique( $ids ) ), 'unique ids' );

		$first = Eh_Feedback_Support::current_message( 0 );
		$next  = Eh_Feedback_Support::current_message( HOUR_IN_SECONDS );
		$this->assertSame( $list[0]['id'], $first['id'] );
		if ( count( $list ) > 1 ) {
			$this->assertSame( $list[1]['id'], $next['id'], 'a different message the next hour' );
		}
	}

	/**
	 * 0.11.0: the note is inside the board (its sidebar): the board's settings carry it for the team
	 * only, with the dismiss form's nonce; the page itself no longer prints a banner.
	 */
	public function test_board_settings_carry_the_note_for_the_team_only() {
		$this->fake_build();
		$team = $this->user( 'editor' );
		wp_set_current_user( $team );
		$note = Eh_Feedback_Dashboard::config()['support'];
		$this->assertIsArray( $note );
		$this->assertStringStartsWith( 'https://', $note['url'] );
		$this->assertSame( Eh_Feedback_Support::ACTION, $note['dismiss']['action'] );
		$this->assertSame( 1, wp_verify_nonce( $note['dismiss']['nonce'], Eh_Feedback_Support::ACTION ) );
		$this->assertStringNotContainsString( 'eh-feedback-support', do_shortcode( '[eh_feedback]' ), 'no banner above the board any more' );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertNull( Eh_Feedback_Dashboard::config()['support'], 'never for clients' );
		wp_set_current_user( $this->user( 'administrator' ) );
		$this->assertIsArray( Eh_Feedback_Dashboard::config()['support'], 'owners too' );
		ob_start();
		Eh_Feedback_Dashboard::render_admin();
		$this->assertStringNotContainsString( 'eh-feedback-support', (string) ob_get_clean() );

		Eh_Feedback_Support::dismiss( $team );
		wp_set_current_user( $team );
		$this->assertNull( Eh_Feedback_Dashboard::config()['support'], 'quiet for an hour after Dismiss' );
		$this->assertIsArray( Eh_Feedback_Support::for_board( $team, time() + HOUR_IN_SECONDS + 5 ), 'back after the hour' );
	}

	/**
	 * The dismiss handler: needs a real nonce and a team member; then hides for an hour and goes back.
	 */
	public function test_dismiss_handler() {
		$die = function () {
			try {
				Eh_Feedback_Support::handle_dismiss();
				return false;
			} catch ( WPDieException $e ) {
				return true;
			}
		};

		$team     = $this->user( 'editor' );
		$_POST    = array(
			'_wpnonce'    => 'forged',
			'redirect_to' => 'https://example.org/x',
		);
		$_REQUEST = $_POST;
		wp_set_current_user( $team );
		$this->assertTrue( $die(), 'forged nonce refused' );
		$this->assertFalse( Eh_Feedback_Support::is_hidden( $team ) );

		$client   = $this->user( 'subscriber' );
		wp_set_current_user( $client );
		$_POST    = array( '_wpnonce' => wp_create_nonce( Eh_Feedback_Support::ACTION ) );
		$_REQUEST = $_POST;
		$this->assertTrue( $die(), 'a client is refused even with a valid nonce' );
		$this->assertSame( '', (string) get_user_option( Eh_Feedback_Support::DISMISS_META, $client ) );

		wp_set_current_user( $team );
		$_POST    = array(
			'_wpnonce'    => wp_create_nonce( Eh_Feedback_Support::ACTION ),
			'redirect_to' => home_url( '/board/' ),
		);
		$_REQUEST = $_POST;
		$sent     = '';
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( &$sent ) {
				$sent = $location;
				throw new RuntimeException( 'redirected' );
			}
		);
		try {
			Eh_Feedback_Support::handle_dismiss();
			$this->fail( 'Expected a redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
		$this->assertSame( home_url( '/board/' ), $sent );
		$this->assertTrue( Eh_Feedback_Support::is_hidden( $team ) );
		$this->assertFalse( Eh_Feedback_Support::is_hidden( $team, time() + HOUR_IN_SECONDS + 5 ) );
	}

	/**
	 * Settings cleaning: unknown keys, wrong types and out-of-range numbers never get through.
	 */
	public function test_settings_sanitize() {
		$out = Eh_Feedback_Settings::sanitize(
			array(
				'guests_enabled'     => 'yes',
				'guest_account_role' => '   ',
				'widget_mode'        => 'banana',
				'board_page'         => array( 5 ),
				'recording_mode'     => 'always',
				'recording_months'   => '99999',
				'unknown'            => 'x',
			)
		);
		$this->assertTrue( $out['guests_enabled'] );
		$this->assertSame( 'subscriber', $out['guest_account_role'], 'empty role = default' );
		$this->assertSame( Eh_Feedback_Visibility::MODE_LOGGED_IN, $out['widget_mode'] );
		$this->assertSame( 0, $out['board_page'] );
		$this->assertSame( 'link', $out['recording_mode'] );
		$this->assertSame( 0, $out['recording_months'] );
		$this->assertArrayNotHasKey( 'unknown', $out );

		$this->assertSame( Eh_Feedback_Settings::defaults(), Eh_Feedback_Settings::sanitize( 'junk' ) );
		$this->assertFalse( Eh_Feedback_Settings::sanitize( array( 'delete_on_uninstall' => '0' ) )['delete_on_uninstall'] );
		$this->assertSame( 12, Eh_Feedback_Settings::sanitize( array( 'recording_months' => ' 12 ' ) )['recording_months'] );
		$this->assertSame( 'off', Eh_Feedback_Settings::sanitize( array( 'recording_mode' => 'off' ) )['recording_mode'] );
		$this->assertSame( 7, Eh_Feedback_Settings::sanitize( array( 'board_page' => '7abc' ) )['board_page'] );
	}

	/**
	 * Delete-all-data removes what we leave around (found by our name), and only ours.
	 * Calls the clean-up step itself: no table is dropped here, so the test database stays intact.
	 */
	public function test_uninstall_removes_leftovers_only_ours() {
		$uid = $this->user( 'editor' );
		$this->add_test_role( 'eh_stored_cap', array( 'read' => true ) );
		get_role( 'eh_stored_cap' )->add_cap( Eh_Feedback_Roles::CAP_MANAGE );
		update_option( Eh_Feedback_Schema::LOCK_OPTION, '123' );
		update_option( 'eh_feedback_something_new', 'x' );
		set_transient( 'eh_feedback_cache', 'x', HOUR_IN_SECONDS );
		update_option( 'other_plugin_option', 'keep' );
		update_option( 'eh_other_prefix', 'keep' );
		update_user_option( $uid, Eh_Feedback_Features::UNREAD_SINCE_META, '2026-01-01 00:00:00' );
		update_user_option( $uid, Eh_Feedback_Support::DISMISS_META, time() + 60 );
		// The older network-wide value (before settings were kept per site).
		update_user_meta( $uid, Eh_Feedback_Features::UNREAD_SINCE_META, '2025-01-01 00:00:00' );
		update_user_meta( $uid, 'nickname_extra', 'keep' );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'eh_feedback_cleanup_test' );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'other_plugin_event' );

		$method = new ReflectionMethod( 'Eh_Feedback_Schema', 'delete_leftovers' );
		$method->setAccessible( true );
		$method->invoke( null );

		$this->assertFalse( get_option( Eh_Feedback_Schema::LOCK_OPTION ) );
		$this->assertFalse( get_option( 'eh_feedback_something_new' ) );
		$this->assertFalse( get_transient( 'eh_feedback_cache' ) );
		$this->assertSame( 'keep', get_option( 'other_plugin_option' ) );
		$this->assertSame( 'keep', get_option( 'eh_other_prefix' ) );
		$this->assertSame( '', $this->site_meta( $uid, Eh_Feedback_Features::UNREAD_SINCE_META ) );
		$this->assertSame( '', $this->site_meta( $uid, Eh_Feedback_Support::DISMISS_META ) );
		$this->assertSame( '2025-01-01 00:00:00', get_user_meta( $uid, Eh_Feedback_Features::UNREAD_SINCE_META, true ), 'the old network-wide value waits until no site keeps its data' );
		Eh_Feedback_Schema::delete_legacy_user_meta();
		$this->assertSame( '', (string) get_user_meta( $uid, Eh_Feedback_Features::UNREAD_SINCE_META, true ) );
		$this->assertSame( 'keep', get_user_meta( $uid, 'nickname_extra', true ) );
		$this->assertFalse( wp_next_scheduled( 'eh_feedback_cleanup_test' ) );
		$this->assertNotFalse( wp_next_scheduled( 'other_plugin_event' ) );
		$this->assertArrayNotHasKey( Eh_Feedback_Roles::CAP_MANAGE, get_role( 'eh_stored_cap' )->capabilities );
		$this->assertArrayHasKey( 'read', get_role( 'eh_stored_cap' )->capabilities );
	}

	/**
	 * Without the "delete all data" tick the per-person settings and options stay (and uninstall.php runs on its own).
	 */
	public function test_uninstall_keeps_everything_when_not_ticked() {
		$uid = $this->user( 'editor' );
		update_user_option( $uid, Eh_Feedback_Support::DISMISS_META, time() + 60 );
		update_option( 'eh_feedback_something_new', 'x' );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'eh-feedback/eh-feedback.php' );
		}
		require dirname( __DIR__, 2 ) . '/eh-feedback/uninstall.php';
		$this->assertNotSame( '', (string) get_user_option( Eh_Feedback_Support::DISMISS_META, $uid ) );
		$this->assertSame( 'x', get_option( 'eh_feedback_something_new' ) );
	}

	/**
	 * This site's copy of a per-person setting, read straight from user meta ('' if none).
	 *
	 * @param int    $uid User ID.
	 * @param string $key Setting name.
	 * @return string
	 */
	private function site_meta( $uid, $key ) {
		global $wpdb;
		return (string) get_user_meta( $uid, $wpdb->get_blog_prefix() . $key, true );
	}

	/**
	 * Dismissing on one site of a network does not hide the banner on another site.
	 */
	public function test_dismiss_is_per_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$uid  = $this->user( 'administrator' );
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		Eh_Feedback_Support::dismiss( $uid );
		$this->assertTrue( Eh_Feedback_Support::is_hidden( $uid ), 'hidden on the site where it was dismissed' );
		restore_current_blog();
		$this->assertFalse( Eh_Feedback_Support::is_hidden( $uid ), 'still shown on the other site' );
	}

	/**
	 * Uninstall on one site (box ticked) leaves the other site's per-person settings alone.
	 */
	public function test_uninstall_leaves_other_sites_settings() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$uid  = $this->user( 'administrator' );
		$blog = self::factory()->blog->create();
		update_user_option( $uid, Eh_Feedback_Support::DISMISS_META, time() + 60 ); // Main site (kept).
		switch_to_blog( $blog );
		update_user_option( $uid, Eh_Feedback_Support::DISMISS_META, time() + 60 );
		update_user_option( $uid, Eh_Feedback_Features::UNREAD_SINCE_META, '2026-01-01 00:00:00' );
		$method = new ReflectionMethod( 'Eh_Feedback_Schema', 'delete_leftovers' );
		$method->setAccessible( true );
		$method->invoke( null ); // The site that ticked the box.
		$this->assertSame( '', $this->site_meta( $uid, Eh_Feedback_Support::DISMISS_META ) );
		$this->assertSame( '', $this->site_meta( $uid, Eh_Feedback_Features::UNREAD_SINCE_META ) );
		restore_current_blog();
		$this->assertNotSame( '', $this->site_meta( $uid, Eh_Feedback_Support::DISMISS_META ), 'the site that kept its data keeps it' );
	}
}
