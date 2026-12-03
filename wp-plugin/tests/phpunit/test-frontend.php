<?php
/**
 * W2: who gets the feedback button, and what the page tells the widget.
 *
 * @package EhFeedback
 */

/**
 * Front-end tests.
 */
class Test_Frontend extends Eh_Test_Case {

	/**
	 * Placeholder widget file made by this test (the PHPUnit job does not build the widget).
	 *
	 * @var string
	 */
	private $placeholder = '';

	/**
	 * Make sure a widget file exists.
	 */
	public function set_up() {
		parent::set_up();
		$file = plugin_dir_path( EH_FEEDBACK_FILE ) . Eh_Feedback_Frontend::FILE;
		if ( ! file_exists( $file ) ) {
			wp_mkdir_p( dirname( $file ) );
			file_put_contents( $file, '/* test placeholder */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$this->placeholder = $file;
		}
		wp_set_current_user( 0 );
	}

	/**
	 * Remove the placeholder.
	 */
	public function tear_down() {
		if ( '' !== $this->placeholder ) {
			wp_delete_file( $this->placeholder );
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Sets the button mode.
	 *
	 * @param string $mode Mode.
	 */
	private function mode( $mode ) {
		update_option( Eh_Feedback_Settings::OPTION, array_merge( Eh_Feedback_Settings::all(), array( 'widget_mode' => $mode ) ) );
	}

	/**
	 * Default: logged-in people who may send feedback; never someone with "No access".
	 */
	public function test_who_gets_the_button() {
		$this->assertSame( 'logged_in', Eh_Feedback_Settings::get( 'widget_mode' ) );
		$this->assertSame( 'none', Eh_Feedback_Frontend::plan(), 'logged out' );
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertSame( 'script', Eh_Feedback_Frontend::plan(), 'client' );

		$this->add_test_role( 'eh_nobody', array( 'read' => true ) );
		$this->map_roles( array( 'eh_nobody' => 'none' ) );
		wp_set_current_user( $this->user( 'eh_nobody' ) );
		$this->mode( 'everyone' );
		$this->assertSame( 'none', Eh_Feedback_Frontend::plan(), 'no access, even in "everyone" mode' );

		wp_set_current_user( 0 );
		$this->assertSame( 'script', Eh_Feedback_Frontend::plan(), 'everyone mode, logged out' );
		$this->mode( 'link' );
		$this->assertSame( 'loader', Eh_Feedback_Frontend::plan() );
		$this->mode( 'something-odd' );
		$this->assertSame( 'logged_in', Eh_Feedback_Settings::get( 'widget_mode' ), 'unknown mode cleaned to the safe default' );
	}

	/**
	 * The settings block: JSON, this site's own addresses only, a nonce only when logged in,
	 * and nothing that can break out of the tag.
	 */
	public function test_config_block() {
		$this->mode( 'everyone' );
		ob_start();
		Eh_Feedback_Frontend::print_config();
		$html = (string) ob_get_clean();
		$this->assertSame( 1, preg_match( '#<script type="application/json" id="eh-feedback-config">(.*)</script>#', $html, $m ), $html );
		$cfg = json_decode( $m[1], true );
		$this->assertSame( '', $cfg['nonce'], 'no nonce for logged-out visitors (cache-safe)' );
		foreach ( array( 'session', 'tickets', 'login', 'ajax' ) as $key ) {
			$this->assertSame( 'example.org', wp_parse_url( $cfg[ $key ], PHP_URL_HOST ), $key );
		}
		$this->assertStringContainsString( 'eh-feedback/v1/tickets', $cfg['tickets'] );
		$this->assertStringNotContainsString( '</', $m[1] );

		wp_set_current_user( $this->user( 'subscriber' ) );
		$cfg = Eh_Feedback_Frontend::config();
		$this->assertNotFalse( wp_verify_nonce( $cfg['nonce'], 'wp_rest' ) );
	}

	/**
	 * Script tag in "script" mode; loader (decided in the browser) in "link" mode; nothing otherwise.
	 */
	public function test_script_and_loader() {
		wp_dequeue_script( Eh_Feedback_Frontend::HANDLE );
		Eh_Feedback_Frontend::enqueue();
		$this->assertFalse( wp_script_is( Eh_Feedback_Frontend::HANDLE, 'enqueued' ), 'logged out, default mode' );

		$this->mode( 'everyone' );
		Eh_Feedback_Frontend::enqueue();
		$this->assertTrue( wp_script_is( Eh_Feedback_Frontend::HANDLE, 'enqueued' ) );
		$src = wp_scripts()->registered[ Eh_Feedback_Frontend::HANDLE ]->src;
		$this->assertStringContainsString( '/assets/eh-widget.js', $src );
		$this->assertSame( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( $src, PHP_URL_HOST ), 'served from this site' );
		wp_dequeue_script( Eh_Feedback_Frontend::HANDLE );

		$this->mode( 'link' );
		ob_start();
		Eh_Feedback_Frontend::print_loader();
		$loader = (string) ob_get_clean();
		$this->assertStringContainsString( 'feedback=1', $loader );
		$this->assertStringContainsString( 'eh-widget.js', $loader );
	}
	/**
	 * wp-admin: off by default; when on, only for logged-in people who may send feedback, never on
	 * the board page; the settings block is printed only on pages that got the button.
	 */
	public function test_button_in_wp_admin() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		$this->assertFalse( Eh_Feedback_Settings::get( 'widget_in_admin' ), 'off by default' );
		$this->assertSame( 'none', Eh_Feedback_Frontend::admin_plan( 'index.php' ) );

		update_option( Eh_Feedback_Settings::OPTION, array_merge( Eh_Feedback_Settings::all(), array( 'widget_in_admin' => '1' ) ) );
		$this->assertTrue( Eh_Feedback_Settings::get( 'widget_in_admin' ) );
		$this->assertSame( 'script', Eh_Feedback_Frontend::admin_plan( 'index.php' ), 'client in wp-admin' );

		$this->add_test_role( 'eh_nobody', array( 'read' => true ) );
		$this->map_roles( array( 'eh_nobody' => 'none' ) );
		wp_set_current_user( $this->user( 'eh_nobody' ) );
		$this->assertSame( 'none', Eh_Feedback_Frontend::admin_plan( 'index.php' ), 'no access' );

		wp_set_current_user( 0 );
		$this->assertSame( 'none', Eh_Feedback_Frontend::admin_plan( 'index.php' ), 'logged out' );

		wp_set_current_user( $this->user( 'administrator' ) );
		Eh_Feedback_Dashboard::menu();
		$board = 'toplevel_page_' . Eh_Feedback_Dashboard::PAGE;
		$this->assertTrue( Eh_Feedback_Dashboard::is_board_hook( $board ), $board );
		$this->assertSame( 'none', Eh_Feedback_Frontend::admin_plan( $board ), 'not on the board page' );

		wp_dequeue_script( Eh_Feedback_Frontend::HANDLE );
		Eh_Feedback_Frontend::admin_enqueue( 'index.php' );
		$this->assertTrue( wp_script_is( Eh_Feedback_Frontend::HANDLE, 'enqueued' ) );
		ob_start();
		Eh_Feedback_Frontend::admin_print_config();
		$this->assertStringContainsString( 'id="eh-feedback-config"', (string) ob_get_clean() );
		wp_dequeue_script( Eh_Feedback_Frontend::HANDLE );
	}
}
