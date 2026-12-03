<?php
/**
 * WordPress roles -> Eh? roles, our capabilities, the settings form, guest-account safety.
 *
 * @package EhFeedback
 */

/**
 * Role mapping.
 */
class Test_Eh_Roles extends Eh_Test_Case {

	/**
	 * Built-in roles get the defaults of PLAN.md section W.
	 */
	public function test_default_mapping_of_built_in_roles() {
		$expected = array(
			'administrator' => 'owner',
			'editor'        => 'team',
			'author'        => 'client',
			'contributor'   => 'client',
			'subscriber'    => 'client',
		);
		foreach ( $expected as $role => $eh_role ) {
			$u = $this->user( $role );
			$this->assertSame( $eh_role, Eh_Feedback_Roles::for_user( $u ), $role );
			$caps = Eh_Feedback_Roles::caps_for( $eh_role );
			foreach ( $caps as $cap => $granted ) {
				$this->assertSame( $granted, user_can( $u, $cap ), "$role / $cap" );
			}
		}
	}

	/**
	 * A custom role (as from WooCommerce or a membership plugin) gets a default from its
	 * WordPress capabilities, never from its name, and the owner can change it. A role from
	 * another plugin that can only read (a shop's customer) has no access until the owner picks.
	 */
	public function test_custom_roles_default_from_capabilities_and_can_be_mapped() {
		$this->add_test_role( 'customer', array( 'read' => true ) );
		$this->add_test_role( 'shop_manager', array( 'read' => true, 'edit_others_posts' => true ) );
		$this->add_test_role( 'site_admin_lookalike', array() ); // Name says admin, can do nothing.
		$this->add_test_role( 'subscriber_lookalike', array( 'read' => true, 'level_0' => true ) ); // Like core Subscriber, but not it.
		$this->add_test_role( 'uploader', array( 'read' => true, 'upload_files' => true ) );
		$customer = $this->user( 'customer' );
		$manager  = $this->user( 'shop_manager' );
		$lookalike = $this->user( 'site_admin_lookalike' );

		$this->assertSame( 'none', Eh_Feedback_Roles::for_user( $customer ), 'read-only role from another plugin: no access by default' );
		$this->assertFalse( user_can( $customer, Eh_Feedback_Roles::CAP_CLIENT ) );
		$this->assertSame( 'none', Eh_Feedback_Roles::for_user( $this->user( 'subscriber_lookalike' ) ) );
		$this->assertSame( 'client', Eh_Feedback_Roles::for_user( $this->user( 'uploader' ) ), 'can do more than read: client' );
		$this->assertSame( 'client', Eh_Feedback_Roles::for_user( $this->user( 'subscriber' ) ), 'core Subscriber stays a client' );
		$this->assertSame( 'team', Eh_Feedback_Roles::for_user( $manager ) );
		$this->assertSame( 'none', Eh_Feedback_Roles::for_user( $lookalike ) );
		$this->assertFalse( user_can( $lookalike, Eh_Feedback_Roles::CAP_CLIENT ) );

		// The settings page lists the new roles.
		$table = Eh_Feedback_Roles::table();
		$this->assertArrayHasKey( 'customer', $table );
		$this->assertTrue( $table['customer']['is_default'] );

		$this->map_roles(
			array(
				'customer'     => 'team',
				'shop_manager' => 'none',
			)
		);
		$this->assertTrue( user_can( $customer, Eh_Feedback_Roles::CAP_TEAM ) );
		$this->map_roles( array( 'customer' => 'client' ) );
		$this->assertSame( 'client', Eh_Feedback_Roles::for_user( $customer ), 'a saved choice wins over the default' );
		$this->map_roles(
			array(
				'customer'     => 'team',
				'shop_manager' => 'none',
			)
		);
		$this->assertFalse( user_can( $manager, Eh_Feedback_Roles::CAP_CLIENT ) );
		$this->assertFalse( Eh_Feedback_Roles::table()['customer']['is_default'] );
	}

	/**
	 * A user with several roles gets the highest one.
	 */
	public function test_highest_role_wins() {
		$u    = $this->user( 'subscriber' );
		$user = new WP_User( $u );
		$user->add_role( 'editor' );
		$this->assertSame( 'team', Eh_Feedback_Roles::for_user( $u ) );
	}

	/**
	 * Roles with manage_options are always owners; saved values cannot lower them.
	 */
	public function test_administrators_are_always_owners() {
		update_option( Eh_Feedback_Roles::OPTION, array( 'administrator' => 'none' ) ); // As if tampered with.
		$admin = $this->user( 'administrator' );
		$this->assertSame( 'owner', Eh_Feedback_Roles::for_user( $admin ) );
		$this->assertTrue( user_can( $admin, Eh_Feedback_Roles::CAP_MANAGE ) );
		$this->assertSame( array(), Eh_Feedback_Roles::sanitize( array( 'administrator' => 'client' ) ) );
		$this->assertTrue( Eh_Feedback_Roles::table()['administrator']['locked'] );

		// manage_options given to one person directly also makes them an owner.
		$u = $this->user( 'subscriber' );
		( new WP_User( $u ) )->add_cap( 'manage_options' );
		$this->assertSame( 'owner', Eh_Feedback_Roles::for_user( $u ) );
	}

	/**
	 * The form only stores real roles and known Eh? roles; "default" is not stored.
	 */
	public function test_sanitize_role_form() {
		$clean = Eh_Feedback_Roles::sanitize(
			array(
				'editor'       => 'client',
				'author'       => 'default',
				'subscriber'   => 'superuser',
				'no_such_role' => 'owner',
				7              => 'owner',
				'contributor'  => array( 'owner' ),
			)
		);
		$this->assertSame( array( 'editor' => 'client' ), $clean );
		$this->assertSame( array(), Eh_Feedback_Roles::sanitize( 'owner' ) );
	}

	/**
	 * Our capabilities are never written into WordPress roles, and a copy planted by another
	 * plugin or a role editor is ignored: the mapping is the only source.
	 */
	public function test_capabilities_only_come_from_the_mapping() {
		$sub = get_role( 'subscriber' );
		$sub->add_cap( Eh_Feedback_Roles::CAP_TEAM );
		$sub->add_cap( Eh_Feedback_Roles::CAP_MANAGE );
		$u = $this->user( 'subscriber' );
		$this->assertFalse( user_can( $u, Eh_Feedback_Roles::CAP_TEAM ) );
		$this->assertFalse( user_can( $u, Eh_Feedback_Roles::CAP_MANAGE ) );
		$this->assertTrue( user_can( $u, Eh_Feedback_Roles::CAP_CLIENT ) );
		$sub->remove_cap( Eh_Feedback_Roles::CAP_TEAM );
		$sub->remove_cap( Eh_Feedback_Roles::CAP_MANAGE );

		user_can( $this->user( 'editor' ), Eh_Feedback_Roles::CAP_TEAM );
		$this->assertArrayNotHasKey( Eh_Feedback_Roles::CAP_TEAM, get_role( 'editor' )->capabilities );
		$this->assertFalse( user_can( 0, Eh_Feedback_Roles::CAP_CLIENT ), 'logged out' );
	}

	/**
	 * Guest-made accounts (W2b) never get more than Client, and never WordPress powers beyond
	 * reading. Anything unsafe gives '' (no account is created).
	 */
	public function test_guest_accounts_never_above_client() {
		$this->assertSame( 'subscriber', Eh_Feedback_Roles::safe_guest_role(), 'default setting' );
		$this->assertSame( 'subscriber', Eh_Feedback_Roles::safe_guest_role( 'subscriber' ) );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( 'administrator' ) );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( 'editor' ) );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( 'author' ), 'Client in Eh?, but can publish posts' );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( 'contributor' ), 'can write posts' );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( 'no_such_role' ) );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( '' ) );

		$this->add_test_role( 'customer', array( 'read' => true ) );
		$this->add_test_role( 'uploader', array( 'read' => true, 'upload_files' => true ) );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( 'customer' ), 'no access by default, so not for guest accounts' );
		$this->map_roles( array( 'customer' => 'client' ) );
		$this->assertSame( 'customer', Eh_Feedback_Roles::safe_guest_role( 'customer' ), 'once the owner makes it a client' );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( 'uploader' ) );

		// The owner maps Subscriber to Team member: guest accounts must stop, not become team.
		$this->map_roles( array( 'subscriber' => 'team' ) );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( 'subscriber' ) );
		$this->map_roles( array( 'subscriber' => 'none' ) );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role( 'subscriber' ) );

		// A tampered setting is checked the same way.
		$this->map_roles( array() );
		update_option( Eh_Feedback_Settings::OPTION, array( 'guest_account_role' => 'administrator' ) );
		$this->assertSame( '', Eh_Feedback_Roles::safe_guest_role() );
	}

	/**
	 * Multisite: super admins are owners on every site; a user of another site has no access.
	 */
	public function test_multisite_roles_are_per_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (CI runs a multisite job).' );
		}
		$super = $this->user( '' );
		grant_super_admin( $super );
		$other_site = self::factory()->blog->create();
		$elsewhere  = $this->user( '' ); // No role on this site.
		add_user_to_blog( $other_site, $elsewhere, 'editor' );

		$this->assertSame( 'owner', Eh_Feedback_Roles::for_user( $super ) );
		$this->assertTrue( user_can( $super, Eh_Feedback_Roles::CAP_MANAGE ) );
		$this->assertSame( 'none', Eh_Feedback_Roles::for_user( $elsewhere ), 'editor of another site only' );
		$this->assertFalse( user_can( $elsewhere, Eh_Feedback_Roles::CAP_CLIENT ) );

		switch_to_blog( $other_site );
		$this->assertSame( 'team', Eh_Feedback_Roles::for_user( $elsewhere ) );
		restore_current_blog();
		revoke_super_admin( $super );
	}

	/**
	 * The settings form is saved only with a valid nonce, and only by an owner.
	 */
	public function test_settings_form_needs_nonce_and_owner() {
		$post = array(
			'action'               => Eh_Feedback_Admin::ACTION,
			'eh_roles'             => array( 'subscriber' => 'team' ),
			'eh_settings'          => array( 'guests_enabled' => '1' ),
			'eh_client_visibility' => 'all_clients',
		);

		// Team member with a valid nonce: refused.
		wp_set_current_user( $this->user( 'editor' ) );
		$_POST    = $post + array( '_wpnonce' => wp_create_nonce( Eh_Feedback_Admin::ACTION ) );
		$_REQUEST = $_POST;
		$this->assert_dies();
		$this->assertSame( array(), Eh_Feedback_Roles::saved_map() );

		// Owner without a valid nonce: refused.
		wp_set_current_user( $this->user( 'administrator' ) );
		$_POST    = $post + array( '_wpnonce' => 'forged' );
		$_REQUEST = $_POST;
		$this->assert_dies();
		$this->assertSame( array(), Eh_Feedback_Roles::saved_map() );
		$this->assertFalse( Eh_Feedback_Settings::get( 'guests_enabled' ) );

		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );
	}

	/**
	 * What the owner's form saves.
	 */
	public function test_settings_apply() {
		Eh_Feedback_Admin::apply(
			array(
				'subscriber' => 'none',
				'editor'     => 'default',
			),
			array(
				'guests_enabled'      => '1',
				'delete_on_uninstall' => '1',
				'unknown'             => 'x',
			),
			'all_clients'
		);
		$this->assertSame( array( 'subscriber' => 'none' ), Eh_Feedback_Roles::saved_map() );
		$this->assertTrue( Eh_Feedback_Settings::get( 'guests_enabled' ) );
		$this->assertTrue( Eh_Feedback_Settings::get( 'delete_on_uninstall' ) );
		$this->assertNull( Eh_Feedback_Settings::get( 'unknown' ) );
		$this->assertTrue( Eh_Feedback_Permissions::clients_see_all( $this->project['id'] ) );

		Eh_Feedback_Admin::apply( array(), array(), 'anything else' );
		$this->assertFalse( Eh_Feedback_Settings::get( 'guests_enabled' ), 'unticked = off' );
		$this->assertFalse( Eh_Feedback_Permissions::clients_see_all( $this->project['id'] ), 'unknown = own' );
	}

	/**
	 * Calls the save handler and expects it to stop with wp_die().
	 */
	private function assert_dies() {
		try {
			Eh_Feedback_Admin::save();
			$this->fail( 'Expected the save to be refused.' );
		} catch ( WPDieException $e ) {
			$this->assertNotEmpty( $e->getMessage() );
		}
	}
}
