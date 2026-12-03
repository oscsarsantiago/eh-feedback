<?php
/**
 * Settings page (Settings > Eh? Feedback). Owners only.
 *
 * Sections, most-used first: who sees the button, guests, role mapping (every WordPress role,
 * including ones added later by other plugins), board, recordings, screenshot privacy, uninstall.
 * Saved with one nonce-checked form post (admin-post.php).
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * The wp-admin side. Loaded only inside wp-admin.
 */
class Eh_Feedback_Admin {

	const PAGE         = 'eh-feedback';
	const ACTION       = 'eh_feedback_save';
	const CHECK_ACTION = 'eh_feedback_check_folder';

	/**
	 * Hook up.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
		add_action( 'admin_post_' . self::CHECK_ACTION, array( __CLASS__, 'check_folder' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( EH_FEEDBACK_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( current_user_can( Eh_Feedback_Roles::CAP_MANAGE ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'eh-feedback' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Address of the settings page.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * Settings > Eh? Feedback.
	 */
	public static function menu() {
		add_options_page( __( 'Eh? Feedback', 'eh-feedback' ), __( 'Eh? Feedback', 'eh-feedback' ), Eh_Feedback_Roles::CAP_MANAGE, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * Plain-language labels of the Eh? roles.
	 *
	 * @return array<string,string>
	 */
	private static function role_labels() {
		return array(
			Eh_Feedback_Roles::OWNER  => __( 'Owner (everything, including these settings)', 'eh-feedback' ),
			Eh_Feedback_Roles::TEAM   => __( 'Team member (sees and manages all feedback)', 'eh-feedback' ),
			Eh_Feedback_Roles::CLIENT => __( 'Client (sends feedback, sees their own)', 'eh-feedback' ),
			Eh_Feedback_Roles::NONE   => __( 'No access', 'eh-feedback' ),
		);
	}

	/**
	 * The page. Sections, most-used first: button, guests, roles, board, recordings,
	 * screenshot privacy, uninstall. One form saves everything; "Check again" (screenshot
	 * privacy) belongs to its own small form printed after the main one (forms can't nest).
	 */
	public static function render() {
		if ( ! current_user_can( Eh_Feedback_Roles::CAP_MANAGE ) ) {
			return;
		}
		$settings = Eh_Feedback_Settings::all();
		$project  = Eh_Feedback_Store::default_project();
		$see_all  = is_array( $project ) && 'all_clients' === $project['client_visibility'];
		$labels   = self::role_labels();
		$short    = array(
			Eh_Feedback_Roles::OWNER  => __( 'Owner', 'eh-feedback' ),
			Eh_Feedback_Roles::TEAM   => __( 'Team member', 'eh-feedback' ),
			Eh_Feedback_Roles::CLIENT => __( 'Client', 'eh-feedback' ),
			Eh_Feedback_Roles::NONE   => __( 'No access', 'eh-feedback' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which notice to show.
		$saved = isset( $_GET['eh-saved'] );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Eh? Feedback settings', 'eh-feedback' ); ?></h1>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Settings saved.', 'eh-feedback' ); ?></p></div>
			<?php endif; ?>
			<p><?php echo esc_html__( 'Everything stays on this website: feedback, screenshots and people. Nothing is sent anywhere else. Change what you need, then press "Save Changes" at the bottom.', 'eh-feedback' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>

				<?php /* 1. Feedback button. */ ?>
				<h2 class="title"><?php echo esc_html__( 'Who sees the feedback button', 'eh-feedback' ); ?></h2>
				<p><?php echo esc_html__( 'The feedback button sits in the corner of your pages. People click it to point at something and leave a comment.', 'eh-feedback' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'Show the button to', 'eh-feedback' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php echo esc_html__( 'Show the button to', 'eh-feedback' ); ?></legend>
								<?php foreach ( self::mode_labels() as $mode => $mode_label ) : ?>
									<label><input type="radio" name="eh_settings[widget_mode]" value="<?php echo esc_attr( $mode ); ?>" <?php checked( $settings['widget_mode'], $mode ); ?> /> <?php echo esc_html( $mode_label ); ?></label><br />
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php echo esc_html__( 'Roles set to "No access" (see "Who can do what") never see it. Visitors who are not logged in can only send feedback if you allow guests below.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'WordPress admin pages', 'eh-feedback' ); ?></th>
						<td>
							<label><input type="checkbox" name="eh_settings[widget_in_admin]" value="1" <?php checked( $settings['widget_in_admin'] ); ?> /> <?php echo esc_html__( 'Also show the button inside the WordPress admin area', 'eh-feedback' ); ?></label>
							<p class="description"><?php echo esc_html__( 'Only for logged-in people who may send feedback. Their screenshots will then show admin screens.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
				</table>

				<?php /* 2. Guests. */ ?>
				<h2 class="title"><?php echo esc_html__( 'Guests (visitors who are not logged in)', 'eh-feedback' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'Guest feedback', 'eh-feedback' ); ?></th>
						<td>
							<label><input type="checkbox" name="eh_settings[guests_enabled]" value="1" <?php checked( $settings['guests_enabled'] ); ?> /> <?php echo esc_html__( 'Let guests send feedback', 'eh-feedback' ); ?></label>
							<p class="description"><?php echo esc_html__( 'They type their name and email with their feedback. When this is off, guests are asked to log in first.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Guest accounts', 'eh-feedback' ); ?></th>
						<td>
							<input type="hidden" name="eh_settings[guest_accounts]" value="0" />
							<label><input type="checkbox" name="eh_settings[guest_accounts]" value="1" <?php checked( $settings['guest_accounts'] ); ?> /> <?php echo esc_html__( 'Give guests an account so they can follow their feedback', 'eh-feedback' ); ?></label>
							<p class="description"><?php echo esc_html__( 'They get a one-time sign-in link by email; the account is only made when they use it. Someone who already has an account is never changed: they get a "log in to follow your feedback" email instead.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="eh-guest-role"><?php echo esc_html__( 'Role for guest accounts', 'eh-feedback' ); ?></label></th>
						<td>
							<?php $safe_roles = self::safe_guest_roles(); ?>
							<?php if ( array() === $safe_roles ) : ?>
								<div class="notice notice-warning inline"><p><?php echo esc_html__( 'No role is safe for guest accounts, so none are made. A safe role is set to Client under "Who can do what" and can do nothing but read.', 'eh-feedback' ); ?></p></div>
							<?php else : ?>
								<select id="eh-guest-role" name="eh_settings[guest_account_role]">
									<?php foreach ( $safe_roles as $role_slug => $role_name ) : ?>
										<option value="<?php echo esc_attr( $role_slug ); ?>" <?php selected( $settings['guest_account_role'], $role_slug ); ?>><?php echo esc_html( $role_name ); ?></option>
									<?php endforeach; ?>
								</select>
								<?php if ( '' === Eh_Feedback_Roles::safe_guest_role() ) : ?>
									<div class="notice notice-warning inline"><p><?php echo esc_html__( 'The saved role is no longer safe (it can do more than read, or is not a Client), so no accounts are made until you pick one here and save.', 'eh-feedback' ); ?></p></div>
								<?php endif; ?>
								<p class="description"><?php echo esc_html__( 'Only safe roles are listed: set to Client under "Who can do what" and able to do nothing but read.', 'eh-feedback' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>

				<?php /* 3. Role mapping. */ ?>
				<h2 class="title"><?php echo esc_html__( 'Who can do what', 'eh-feedback' ); ?></h2>
				<p><?php echo esc_html__( 'Pick what each kind of WordPress user can do in Eh? Feedback. Administrators are always owners.', 'eh-feedback' ); ?></p>
				<table class="widefat striped" style="max-width:820px">
					<thead><tr>
						<th scope="col"><?php echo esc_html__( 'WordPress role', 'eh-feedback' ); ?></th>
						<th scope="col"><?php echo esc_html__( 'In Eh? Feedback', 'eh-feedback' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( Eh_Feedback_Roles::table() as $slug => $row ) : ?>
						<tr>
							<th scope="row"><label for="eh-role-<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $row['name'] ); ?></label></th>
							<td>
								<?php if ( $row['locked'] ) : ?>
									<?php echo esc_html( $labels[ Eh_Feedback_Roles::OWNER ] ); ?>
								<?php else : ?>
									<select id="eh-role-<?php echo esc_attr( $slug ); ?>" name="eh_roles[<?php echo esc_attr( $slug ); ?>]">
										<option value="default" <?php selected( $row['is_default'] ); ?>>
											<?php
											/* translators: %s: the Eh? role this WordPress role gets by default, e.g. "Client" */
											echo esc_html( sprintf( __( 'Default (%s)', 'eh-feedback' ), $short[ Eh_Feedback_Roles::default_for_caps( (array) wp_roles()->get_role( $slug )->capabilities, $slug ) ] ) );
											?>
										</option>
										<?php foreach ( array( Eh_Feedback_Roles::OWNER, Eh_Feedback_Roles::TEAM, Eh_Feedback_Roles::CLIENT, Eh_Feedback_Roles::NONE ) as $level ) : ?>
											<option value="<?php echo esc_attr( $level ); ?>" <?php selected( ! $row['is_default'] && $row['eh_role'] === $level ); ?>><?php echo esc_html( $labels[ $level ] ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<details style="max-width:820px;margin-top:8px">
					<summary><?php echo esc_html__( 'How "Default" is chosen', 'eh-feedback' ); ?></summary>
					<p class="description"><?php echo esc_html__( 'Every role on this site is listed, including roles added by other plugins. Roles you have not changed get a default: administrators are always owners, roles that can edit other people\'s posts (like Editor) are team members, Author, Contributor and Subscriber are clients, and roles added by other plugins that can only read (like a shop\'s Customer) have no access until you choose.', 'eh-feedback' ); ?></p>
				</details>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'What clients can see', 'eh-feedback' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php echo esc_html__( 'What clients can see', 'eh-feedback' ); ?></legend>
								<label><input type="radio" name="eh_client_visibility" value="own" <?php checked( ! $see_all ); ?> /> <?php echo esc_html__( 'Only their own feedback', 'eh-feedback' ); ?></label><br />
								<label><input type="radio" name="eh_client_visibility" value="all_clients" <?php checked( $see_all ); ?> /> <?php echo esc_html__( 'Feedback from all clients', 'eh-feedback' ); ?></label>
							</fieldset>
							<p class="description"><?php echo esc_html__( 'Tickets and comments marked "Internal" are never shown to clients.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
				</table>

				<?php /* 4. Board. */ ?>
				<h2 class="title"><?php echo esc_html__( 'The board', 'eh-feedback' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="eh_settings_board_page"><?php echo esc_html__( 'Board page for clients', 'eh-feedback' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => 'eh_settings[board_page]',
									'id'                => 'eh_settings_board_page',
									'selected'          => (int) $settings['board_page'],
									'show_option_none'  => esc_html__( 'None (use the WordPress admin area)', 'eh-feedback' ),
									'option_none_value' => '0',
								)
							);
							?>
							<p class="description"><?php echo esc_html__( 'Pick the published page where you put the [eh_feedback] shortcode. Ticket links send clients there, so they never need the WordPress admin area. Your team always uses the admin area.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="eh-archive-days"><?php echo esc_html__( 'Tidy up finished tickets', 'eh-feedback' ); ?></label></th>
						<td>
							<?php echo esc_html__( 'Archive tickets in Done after', 'eh-feedback' ); ?>
							<input type="number" id="eh-archive-days" name="eh_archive_days" min="1" max="3650" class="small-text" value="<?php echo esc_attr( is_array( $project ) && null !== $project['archive_after_days'] ? (string) (int) $project['archive_after_days'] : '' ); ?>" />
							<?php echo esc_html__( 'days', 'eh-feedback' ); ?>
							<p class="description"><?php echo esc_html__( 'Leave empty to keep them on the board. Archived tickets are not deleted: the team can search them and bring them back. Tickets waiting for the client\'s OK stay.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
				</table>

				<?php /* 5. Screen recordings. */ ?>
				<h2 class="title"><?php echo esc_html__( 'Screen recordings', 'eh-feedback' ); ?></h2>
				<p><?php echo esc_html__( 'Adds the last 15 seconds before someone clicked the feedback button, so you can see what they did. It records page changes, not a video; typed text and private areas are hidden.', 'eh-feedback' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'Record', 'eh-feedback' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php echo esc_html__( 'Record', 'eh-feedback' ); ?></legend>
								<?php foreach ( self::recording_labels() as $rec_mode => $rec_label ) : ?>
									<label><input type="radio" name="eh_settings[recording_mode]" value="<?php echo esc_attr( $rec_mode ); ?>" <?php checked( $settings['recording_mode'], $rec_mode ); ?> /> <?php echo esc_html( $rec_label ); ?></label><br />
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php echo esc_html__( 'Recording makes every page a little heavier for the visitor, so it is best kept to the feedback link. Nothing leaves their browser unless they send feedback.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="eh-recording-months"><?php echo esc_html__( 'Delete old recordings', 'eh-feedback' ); ?></label></th>
						<td>
							<?php echo esc_html__( 'After', 'eh-feedback' ); ?>
							<input type="number" id="eh-recording-months" name="eh_settings[recording_months]" min="1" max="<?php echo esc_attr( (string) Eh_Feedback_Recordings::MAX_MONTHS ); ?>" class="small-text" value="<?php echo esc_attr( $settings['recording_months'] > 0 ? (string) $settings['recording_months'] : '' ); ?>" />
							<?php echo esc_html__( 'months', 'eh-feedback' ); ?>
							<p class="description"><?php echo esc_html__( 'Leave empty to keep them. The ticket and its screenshot always stay.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Space used', 'eh-feedback' ); ?></th>
						<td><?php self::render_disk_use(); ?></td>
					</tr>
				</table>

				<?php /* 6. Screenshot privacy (the "Check again" button submits the small form below). */ ?>
				<h2 class="title"><?php echo esc_html__( 'Screenshots & privacy', 'eh-feedback' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'Screenshot folder', 'eh-feedback' ); ?></th>
						<td><?php self::render_folder_check(); ?></td>
					</tr>
				</table>

				<?php /* 7. Uninstall. */ ?>
				<h2 class="title"><?php echo esc_html__( 'When the plugin is deleted', 'eh-feedback' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'Your data', 'eh-feedback' ); ?></th>
						<td>
							<label><input type="checkbox" name="eh_settings[delete_on_uninstall]" value="1" <?php checked( $settings['delete_on_uninstall'] ); ?> /> <?php echo esc_html__( 'Delete all Eh? Feedback data when the plugin is deleted', 'eh-feedback' ); ?></label>
							<p class="description"><?php echo esc_html__( 'This removes feedback, comments, screenshots and settings. Leave it off to keep your data, so reinstalling brings everything back. Deactivating never deletes anything.', 'eh-feedback' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>

			<form id="eh-folder-check" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::CHECK_ACTION ); ?>" />
				<?php wp_nonce_field( self::CHECK_ACTION ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Roles a guest's account may get (Eh_Feedback_Roles::safe_guest_role()), slug => name.
	 *
	 * @return array<string,string>
	 */
	private static function safe_guest_roles() {
		$out = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			if ( Eh_Feedback_Roles::safe_guest_role( $slug ) === $slug ) {
				$out[ $slug ] = translate_user_role( $name );
			}
		}
		return $out;
	}

	/**
	 * Labels of the screen recording modes.
	 *
	 * @return array<string,string>
	 */
	private static function recording_labels() {
		return array(
			Eh_Feedback_Recordings::MODE_OFF      => __( 'Off', 'eh-feedback' ),
			Eh_Feedback_Recordings::MODE_LINK     => __( 'Only for people who use the feedback link (recommended)', 'eh-feedback' ),
			Eh_Feedback_Recordings::MODE_EVERYONE => __( 'Everyone who sees the feedback button, on every page', 'eh-feedback' ),
		);
	}

	/**
	 * Labels of the button modes.
	 *
	 * @return array<string,string>
	 */
	private static function mode_labels() {
		return array(
			Eh_Feedback_Visibility::MODE_LOGGED_IN => __( 'Logged-in people only', 'eh-feedback' ),
			Eh_Feedback_Visibility::MODE_EVERYONE  => __( 'Everyone, including visitors who are not logged in', 'eh-feedback' ),
			Eh_Feedback_Visibility::MODE_LINK      => __( 'Only people who use the feedback link: any page address with ?feedback=1 at the end (remembered for 1 hour)', 'eh-feedback' ),
		);
	}

	/**
	 * Disk use of the private folder (W4b): screenshots and recordings, counted from the folder itself.
	 */
	private static function render_disk_use() {
		$use = Eh_Feedback_Files::usage();
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: number of screenshots, 2: their size (e.g. "3 MB"), 3: number of recordings, 4: their size */
				__( '%1$d screenshots (%2$s), %3$d recordings (%4$s).', 'eh-feedback' ),
				$use['shots'],
				size_format( $use['shot_bytes'], 1 ),
				$use['recordings'],
				size_format( $use['recording_bytes'], 1 )
			)
		) . '</p>';
	}

	/**
	 * "Are screenshots private?" status. Checked at most once a day on its own, or on "Check again"
	 * (a button tied by its form attribute to the separate #eh-folder-check form).
	 */
	private static function render_folder_check() {
		$check = Eh_Feedback_Files::last_check();
		if ( null === $check || (int) $check['checked_at'] < time() - DAY_IN_SECONDS ) {
			$check = Eh_Feedback_Files::check_reachable();
		}
		$folder = (string) wp_parse_url( Eh_Feedback_Files::url(), PHP_URL_PATH );
		$texts  = array(
			'protected' => array( 'notice-success', __( 'Screenshots are private: their folder cannot be opened from outside.', 'eh-feedback' ) ),
			/* translators: %s: folder address, e.g. /wp-content/uploads/eh-feedback/ */
			'exposed'   => array( 'notice-error', sprintf( __( 'Warning: files in the screenshot folder (%s) can be opened from outside. Your web server ignores the protection file (common with nginx). File names are random and hard to guess, but please ask your host to block this folder. For nginx the rule is: location ^~ /wp-content/uploads/eh-feedback/ { deny all; }', 'eh-feedback' ), $folder ) ),
			/* translators: %s: folder address, e.g. /wp-content/uploads/eh-feedback/ */
			'unknown'   => array( 'notice-warning', sprintf( __( 'We could not check whether the screenshot folder (%s) is private: this site could not reach itself, or its uploads are stored elsewhere. Please ask your host to make sure files in that folder cannot be opened from a browser.', 'eh-feedback' ), $folder ) ),
		);
		$row    = isset( $texts[ $check['status'] ] ) ? $texts[ $check['status'] ] : $texts['unknown'];
		?>
		<div class="notice inline <?php echo esc_attr( $row[0] ); ?>" style="margin:0 0 8px"><p><?php echo esc_html( $row[1] ); ?></p></div>
		<?php
		submit_button(
			__( 'Check again', 'eh-feedback' ),
			'secondary',
			'submit',
			false,
			array(
				'form' => 'eh-folder-check',
				'id'   => 'eh-check-again',
			)
		);
		?>
		<p class="description">
			<?php
			/* translators: %s: how long ago, e.g. "5 mins" */
			echo esc_html( sprintf( __( 'Checked %s ago by asking this site for a test file in the folder. Nothing is sent anywhere else.', 'eh-feedback' ), human_time_diff( (int) $check['checked_at'] ) ) );
			?>
		</p>
		<?php
	}

	/**
	 * "Check again": nonce, owner check, then the check. Redirects back to the page.
	 */
	public static function check_folder() {
		check_admin_referer( self::CHECK_ACTION );
		if ( ! current_user_can( Eh_Feedback_Roles::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'eh-feedback' ), 403 );
		}
		Eh_Feedback_Files::check_reachable();
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Saves the form: nonce, then owner check, then cleaning. Redirects back to the page.
	 */
	public static function save() {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Eh_Feedback_Roles::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'eh-feedback' ), 403 );
		}
		$raw_roles = isset( $_POST['eh_roles'] ) && is_array( $_POST['eh_roles'] )
			? map_deep( wp_unslash( $_POST['eh_roles'] ), 'sanitize_key' )
			: array();
		$raw_set   = isset( $_POST['eh_settings'] ) && is_array( $_POST['eh_settings'] )
			? map_deep( wp_unslash( $_POST['eh_settings'] ), 'sanitize_text_field' )
			: array();
		$client    = isset( $_POST['eh_client_visibility'] ) ? sanitize_key( wp_unslash( $_POST['eh_client_visibility'] ) ) : 'own';
		$days      = isset( $_POST['eh_archive_days'] ) ? sanitize_text_field( wp_unslash( $_POST['eh_archive_days'] ) ) : null;

		self::apply( $raw_roles, $raw_set, $client, $days );
		wp_safe_redirect( add_query_arg( 'eh-saved', '1', self::page_url() ) );
		exit;
	}

	/**
	 * Stores cleaned values. Separate from save() so tests can call it without a redirect.
	 *
	 * @param array<string,string> $roles    Role slug => Eh? role or 'default'.
	 * @param array<string,mixed>  $settings Settings form values.
	 * @param string               $client   'own' or 'all_clients'.
	 * @param string|null          $days     "Archive Done tickets after" days: digits 1-3650, '' = never, null = leave as it is.
	 */
	public static function apply( $roles, $settings, $client, $days = null ) {
		update_option( Eh_Feedback_Roles::OPTION, Eh_Feedback_Roles::sanitize( $roles ), true );
		update_option( Eh_Feedback_Settings::OPTION, Eh_Feedback_Settings::sanitize( $settings ), true );
		$project = Eh_Feedback_Store::default_project();
		if ( is_array( $project ) ) {
			Eh_Feedback_Store::update(
				'projects',
				$project['id'],
				array( 'client_visibility' => 'all_clients' === $client ? 'all_clients' : 'own' )
			);
			if ( null !== $days ) {
				$number = ( 1 === preg_match( '/^[0-9]{1,4}$/', trim( (string) $days ) ) ) ? (int) $days : 0;
				Eh_Feedback_Store::update( 'projects', $project['id'], array( 'archive_after_days' => ( $number >= 1 && $number <= 3650 ) ? $number : null ) );
			}
		}
		Eh_Feedback_Permissions::flush();
	}
}
