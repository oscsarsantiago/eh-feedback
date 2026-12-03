<?php
/**
 * W3: where the dashboard shows (wp-admin page, [eh_feedback] shortcode) and where short ticket
 * links lead.
 *
 * @package EhFeedback
 */

/**
 * Dashboard page and shortcode.
 */
class Test_Eh_Dashboard extends Eh_Test_Case {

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
		wp_dequeue_script( Eh_Feedback_Dashboard::HANDLE );
		wp_deregister_script( Eh_Feedback_Dashboard::HANDLE );
		wp_set_current_user( 0 );
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		if ( '' !== $this->made_build && file_exists( $this->made_build ) ) {
			unlink( $this->made_build ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test file.
		}
		$this->made_build = '';
		wp_set_current_user( 0 );
		parent::tear_down();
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
	 * Makes sure a dashboard file exists (CI's PHPUnit job does not build it).
	 */
	private function fake_build() {
		$path = plugin_dir_path( EH_FEEDBACK_FILE ) . Eh_Feedback_Dashboard::FILE;
		if ( ! file_exists( $path ) ) {
			wp_mkdir_p( dirname( $path ) );
			file_put_contents( $path, '/* test */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test file.
			$this->made_build = $path;
		}
		$this->assertTrue( Eh_Feedback_Dashboard::has_build() );
	}

	/**
	 * A published page with the shortcode.
	 *
	 * @param string $status Post status.
	 * @return int
	 */
	private function shortcode_page( $status = 'publish' ) {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => $status,
				'post_content' => '[eh_feedback]',
			)
		);
	}

	/**
	 * Sets the owner's "Board page" setting.
	 *
	 * @param int $id Page ID (0 = none).
	 */
	private function set_board_page( $id ) {
		update_option( Eh_Feedback_Settings::OPTION, array_merge( Eh_Feedback_Settings::all(), array( 'board_page' => $id ) ) );
	}

	// ---------------------------------------------------------------- ticket links

	/**
	 * The team opens tickets in wp-admin, with the ticket in the address fragment.
	 */
	public function test_ticket_url_for_the_team() {
		$ticket = $this->ticket();
		$url    = Eh_Feedback_Dashboard::ticket_url( $ticket, $this->user( 'editor' ) );
		$this->assertSame( admin_url( 'admin.php?page=eh-feedback-board' ) . '#/t/' . $ticket['number'], $url );
		// Even when a front-end page exists: the team works in wp-admin.
		$this->set_board_page( $this->shortcode_page() );
		$this->assertStringStartsWith( admin_url(), Eh_Feedback_Dashboard::ticket_url( $ticket, $this->user( 'editor' ) ) );
	}

	/**
	 * Clients go to the page with the shortcode when there is a published one; else wp-admin.
	 */
	public function test_ticket_url_for_clients() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$hash   = '#/t/' . $ticket['number'];

		$this->assertSame( admin_url( 'admin.php?page=eh-feedback-board' ) . $hash, Eh_Feedback_Dashboard::ticket_url( $ticket, $client ), 'no page known' );

		$page = $this->shortcode_page();
		$this->set_board_page( $page );
		$this->assertSame( get_permalink( $page ) . $hash, Eh_Feedback_Dashboard::ticket_url( $ticket, $client ) );

		wp_update_post(
			array(
				'ID'          => $page,
				'post_status' => 'draft',
			)
		);
		$this->assertStringStartsWith( admin_url(), Eh_Feedback_Dashboard::ticket_url( $ticket, $client ), 'a page that is not published is not used' );

		$this->set_board_page( 999999 );
		$this->assertStringStartsWith( admin_url(), Eh_Feedback_Dashboard::ticket_url( $ticket, $client ), 'a page that no longer exists is not used' );
	}

	/**
	 * Only a published PAGE the owner chose counts: a post (an Author can publish one with the
	 * shortcode and any text) is refused, even if its ID is saved.
	 */
	public function test_board_page_must_be_a_published_page_chosen_by_the_owner() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$post   = self::factory()->post->create(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_content' => '[eh_feedback] Please re-enter your password at evil.example',
			)
		);
		$this->set_board_page( $post );
		$this->assertSame( '', Eh_Feedback_Dashboard::front_url(), 'a post is not a board page' );
		$this->assertStringStartsWith( admin_url(), Eh_Feedback_Dashboard::ticket_url( $ticket, $client ) );

		// A client opening that post does not change anything either.
		$this->set_board_page( 0 );
		$this->go_to( get_permalink( $post ) );
		wp_set_current_user( $client );
		$this->fake_build();
		do_shortcode( '[eh_feedback]' );
		$this->assertSame( 0, (int) Eh_Feedback_Settings::get( 'board_page' ) );
		$this->assertStringStartsWith( admin_url(), Eh_Feedback_Dashboard::ticket_url( $ticket, $client ) );
	}

	/**
	 * The setting is cleaned to a whole number (junk becomes 0 = none).
	 */
	public function test_board_page_setting_is_cleaned() {
		$this->assertSame( 12, Eh_Feedback_Settings::sanitize( array( 'board_page' => '12' ) )['board_page'] );
		$this->assertSame( 0, Eh_Feedback_Settings::sanitize( array( 'board_page' => 'abc' ) )['board_page'] );
		$this->assertSame( 0, Eh_Feedback_Settings::sanitize( array() )['board_page'] );
	}

	/**
	 * A broken ticket row never produces a fragment from junk.
	 */
	public function test_ticket_url_ignores_junk_ids() {
		$url = Eh_Feedback_Dashboard::ticket_url(
			array(
				'id'         => '"><script>',
				'project_id' => 'x',
			),
			$this->user( 'editor' )
		);
		$this->assertSame( admin_url( 'admin.php?page=eh-feedback-board' ), $url );
	}

	/**
	 * Short links (?eh=142) lead to the real view, and the filter can still change it.
	 */
	public function test_short_links_open_the_dashboard_and_the_filter_works() {
		$client = $this->user( 'subscriber' );
		$ticket = $this->ticket( array( 'reporter_id' => $client ) );
		$code   = Eh_Feedback_Links::ticket_code( $ticket );

		$res = Eh_Feedback_Links::resolve( $code, $client );
		$this->assertSame( 'redirect', $res['action'] );
		$this->assertSame( Eh_Feedback_Dashboard::ticket_url( $ticket, $client ), $res['url'] );

		$seen = array();
		add_filter(
			'eh_feedback_ticket_view_url',
			static function ( $url, $row, $user_id ) use ( &$seen ) {
				$seen = array( $row['id'], $user_id );
				return home_url( '/custom/' );
			},
			10,
			3
		);
		$this->assertSame( home_url( '/custom/' ), Eh_Feedback_Links::resolve( $code, $client )['url'] );
		$this->assertSame( array( $ticket['id'], $client ), $seen );
	}

	// ---------------------------------------------------------------- shortcode

	/**
	 * Logged out: only a "Log in" link that comes back to the page. No board, no data.
	 */
	public function test_shortcode_logged_out_shows_a_login_link() {
		$this->fake_build();
		$page = $this->shortcode_page();
		$this->go_to( get_permalink( $page ) );
		$html = do_shortcode( '[eh_feedback]' );
		$this->assertStringContainsString( 'Log in', $html );
		$this->assertStringContainsString( esc_url( wp_login_url( get_permalink( $page ) ) ), $html );
		$this->assertStringNotContainsString( Eh_Feedback_Dashboard::ROOT_ID, $html );
		$this->assertFalse( wp_script_is( Eh_Feedback_Dashboard::HANDLE, 'enqueued' ) );
		$this->assertSame( '', Eh_Feedback_Dashboard::front_url(), 'visitors change nothing' );
	}

	/**
	 * Logged in with no Eh? role: a plain notice, no board.
	 */
	public function test_shortcode_without_access() {
		$this->fake_build();
		wp_set_current_user( $this->user( '' ) );
		$html = do_shortcode( '[eh_feedback]' );
		$this->assertStringContainsString( 'does not have access', $html );
		$this->assertStringNotContainsString( Eh_Feedback_Dashboard::ROOT_ID, $html );
		$this->assertFalse( wp_script_is( Eh_Feedback_Dashboard::HANDLE, 'enqueued' ) );
	}

	/**
	 * A client gets the empty box and the script; the page is remembered for ticket links; one box per page.
	 */
	public function test_shortcode_for_a_client() {
		$this->fake_build();
		$page = $this->shortcode_page();
		$this->go_to( get_permalink( $page ) );
		wp_set_current_user( $this->user( 'subscriber' ) );

		$html = do_shortcode( '[eh_feedback]' );
		$this->assertStringContainsString( 'id="' . Eh_Feedback_Dashboard::ROOT_ID . '"', $html );
		$this->assertTrue( wp_script_is( Eh_Feedback_Dashboard::HANDLE, 'enqueued' ) );
		// W6: React comes from WordPress itself (the board file does not bundle it).
		$this->assertSame( array( 'react', 'react-dom' ), wp_scripts()->registered[ Eh_Feedback_Dashboard::HANDLE ]->deps );
		foreach ( array( 'react', 'react-dom' ) as $handle ) {
			$this->assertTrue( wp_script_is( $handle, 'registered' ), $handle . ' is a WordPress core script' );
			$this->assertStringStartsWith( '/wp-includes/', (string) wp_scripts()->registered[ $handle ]->src, $handle . ' ships with WordPress (no outside address)' );
		}
		$this->assertSame( '', Eh_Feedback_Dashboard::front_url(), 'viewing the shortcode never sets the board page' );
		$this->assertSame( '', do_shortcode( '[eh_feedback]' ), 'a second shortcode adds nothing' );
	}

	/**
	 * Without the built file there is a notice and no broken script tag.
	 */
	public function test_shortcode_without_the_build_file() {
		if ( Eh_Feedback_Dashboard::has_build() ) {
			$this->markTestSkipped( 'The dashboard file is present on this machine.' );
		}
		wp_set_current_user( $this->user( 'subscriber' ) );
		$html = do_shortcode( '[eh_feedback]' );
		$this->assertStringContainsString( 'not available', $html );
		$this->assertFalse( wp_script_is( Eh_Feedback_Dashboard::HANDLE, 'enqueued' ) );
	}

	/**
	 * The settings block only has this site's own addresses and cannot end its script tag.
	 */
	public function test_config_block_is_safe_json() {
		$this->fake_build();
		global $wpdb;
		$id = $this->user( 'subscriber' );
		// Straight into the database: WordPress would clean a name like this on the way in, but one could still get there.
		$wpdb->update( $wpdb->users, array( 'display_name' => '</script><img src=x onerror=alert(1)>' ), array( 'ID' => $id ) );
		clean_user_cache( $id );
		wp_set_current_user( $id );
		do_shortcode( '[eh_feedback]' );

		ob_start();
		Eh_Feedback_Dashboard::print_config();
		$out = (string) ob_get_clean();
		$this->assertStringContainsString( 'type="application/json"', $out );
		$this->assertSame( 1, substr_count( strtolower( $out ), '</script>' ), 'only our own closing tag' );
		$this->assertStringNotContainsString( '<img', $out );
		$json = json_decode( (string) preg_replace( '#^<script[^>]*>|</script>\s*$#', '', trim( $out ) ), true );
		$this->assertIsArray( $json );
		$this->assertSame( '</script><img src=x onerror=alert(1)>', $json['user']['name'], 'the text is intact, just escaped inside JSON' );
		$this->assertSame( rest_url( 'eh-feedback/v1/' ), $json['root'] );
		$this->assertNotEmpty( $json['nonce'] );
		$this->assertSame( array( 'root', 'nonce', 'user', 'login', 'ajax', 'support', 'settings' ), array_keys( $json ) ); // settings: '' unless an owner (0.12.2).
	}

	/**
	 * No settings block unless a board is on the page, or for logged-out people.
	 */
	public function test_no_config_block_without_a_board() {
		wp_set_current_user( $this->user( 'subscriber' ) );
		ob_start();
		Eh_Feedback_Dashboard::print_config();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	/**
	 * The cache-busting hook runs on pages with and without the shortcode without errors.
	 */
	public function test_no_cache_hook_is_safe() {
		$this->go_to( get_permalink( $this->shortcode_page() ) );
		Eh_Feedback_Dashboard::no_cache();
		$this->go_to( home_url( '/' ) );
		Eh_Feedback_Dashboard::no_cache();
		$this->assertTrue( true );
	}

	// ---------------------------------------------------------------- wp-admin page

	/**
	 * The wp-admin page: refused for people without access, the box for everyone else.
	 */
	public function test_admin_page() {
		$this->fake_build();
		wp_set_current_user( $this->user( '' ) );
		try {
			Eh_Feedback_Dashboard::render_admin();
			$this->fail( 'Expected a refusal.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'permission', $e->getMessage() );
		}

		wp_set_current_user( $this->user( 'subscriber' ) );
		ob_start();
		Eh_Feedback_Dashboard::render_admin();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="' . Eh_Feedback_Dashboard::ROOT_ID . '"', $html );
	}

	/**
	 * Everyone with the client capability gets the menu item; no-access roles do not have the capability.
	 */
	public function test_menu_capability() {
		$this->assertTrue( user_can( $this->user( 'subscriber' ), Eh_Feedback_Roles::CAP_CLIENT ) );
		$this->assertTrue( user_can( $this->user( 'editor' ), Eh_Feedback_Roles::CAP_CLIENT ) );
		$this->assertFalse( user_can( $this->user( '' ), Eh_Feedback_Roles::CAP_CLIENT ) );
	}
}
