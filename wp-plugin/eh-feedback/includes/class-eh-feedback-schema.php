<?php
/**
 * Our own database tables: creating, upgrading, default board, and removal on uninstall.
 *
 * Every table has a random `id` (UUID) and an `updated_at` time on every row, so a later sync
 * add-on can tell rows apart across sites and find what changed. Times are UTC.
 * People are WordPress user IDs (bigint); 0/NULL means "nobody" (for example a guest).
 *
 * dbDelta is picky: one column per line, two spaces after PRIMARY KEY, KEY (not INDEX),
 * lowercase types. A test checks that running the installer twice changes nothing.
 *
 * @package EhFeedback
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own tables: WordPress has no API for them (see phpcs.xml.dist). Values always go through $wpdb->prepare().

defined( 'ABSPATH' ) || exit;

/**
 * Table definitions and installer.
 */
class Eh_Feedback_Schema {

	/** Bump when a table changes; the upgrade runs on the next request. */
	const VERSION = '13'; // 13 (0.15.1): no table change; re-runs ensure_stages() for Notes & resources.

	/** Option holding the installed schema version (per site). */
	const VERSION_OPTION = 'eh_feedback_db_version';

	/** Install lock (a row in the options table), and after how many seconds it counts as stale. */
	const LOCK_OPTION = 'eh_feedback_install_lock';
	const LOCK_TTL    = 300;

	/** The connector plugin's old option (step 10); removed on upgrade. */
	const LEGACY_OPTION = 'eh_feedback_options';

	/** Folder under uploads for screenshots and recordings (Eh_Feedback_Files). */
	const UPLOAD_DIR = 'eh-feedback';

	/**
	 * Our table names without the WordPress prefix. Anything not listed here is never touched.
	 *
	 * @return string[]
	 */
	public static function table_keys() {
		return array(
			'projects',
			'column_groups',
			'columns',
			'ticket_types',
			'tickets',
			'ticket_contacts',
			'comments',
			'mentions',
			'tags',
			'ticket_tags',
			'activity',
			'notifications',
			'ticket_reads',
			'column_group_prefs',
			'rate_limits',
			'signups',
			'attachments',
		);
	}

	/**
	 * Full table name, for example wp_eh_tickets. Throws on an unknown key (never builds a name
	 * from outside input).
	 *
	 * @param string $key One of table_keys().
	 * @return string
	 * @throws InvalidArgumentException On an unknown key.
	 */
	public static function table( $key ) {
		global $wpdb;
		if ( ! in_array( $key, self::table_keys(), true ) ) {
			throw new InvalidArgumentException( 'Unknown Eh? Feedback table.' );
		}
		return $wpdb->prefix . 'eh_' . $key;
	}

	/**
	 * CREATE TABLE statements for dbDelta.
	 *
	 * @return string[]
	 */
	public static function create_statements() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		$t = array();
		foreach ( self::table_keys() as $key ) {
			$t[ $key ] = self::table( $key );
		}

		return array(
			// One row per board. The MVP has exactly one (the site), see PLAN.md section W.
			"CREATE TABLE {$t['projects']} (
  id char(36) NOT NULL,
  name varchar(120) NOT NULL DEFAULT '',
  ticket_prefix varchar(8) NOT NULL DEFAULT 'EH',
  client_visibility varchar(16) NOT NULL DEFAULT 'own',
  archive_after_days int(11) DEFAULT NULL,
  next_ticket_number bigint(20) unsigned NOT NULL DEFAULT 1,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY updated_at (updated_at)
) $c;",
			"CREATE TABLE {$t['column_groups']} (
  id char(36) NOT NULL,
  project_id char(36) NOT NULL,
  name varchar(80) NOT NULL DEFAULT '',
  position int(11) NOT NULL DEFAULT 0,
  collapsed_default tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY project_id (project_id,position),
  KEY updated_at (updated_at)
) $c;",
			"CREATE TABLE {$t['columns']} (
  id char(36) NOT NULL,
  project_id char(36) NOT NULL,
  group_id char(36) DEFAULT NULL,
  name varchar(80) NOT NULL DEFAULT '',
  position int(11) NOT NULL DEFAULT 0,
  is_done tinyint(1) NOT NULL DEFAULT 0,
  no_action tinyint(1) NOT NULL DEFAULT 0,
  stage varchar(8) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY project_id (project_id,position),
  KEY updated_at (updated_at)
) $c;",
			// fields: JSON list [{key,label,hint?,max?}], same as the hosted version.
			"CREATE TABLE {$t['ticket_types']} (
  id char(36) NOT NULL,
  project_id char(36) NOT NULL,
  type_key varchar(32) NOT NULL DEFAULT '',
  name varchar(60) NOT NULL DEFAULT '',
  icon varchar(16) NOT NULL DEFAULT '',
  fields longtext NOT NULL,
  position int(11) NOT NULL DEFAULT 0,
  is_default tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_type (project_id,type_key),
  KEY updated_at (updated_at)
) $c;",
			// The guest's email is NOT here: it lives in ticket_contacts (team only), so a
			// careless "select everything from tickets" cannot leak it to a client.
			"CREATE TABLE {$t['tickets']} (
  id char(36) NOT NULL,
  project_id char(36) NOT NULL,
  number bigint(20) unsigned NOT NULL,
  type_id char(36) NOT NULL,
  column_id char(36) NOT NULL,
  position double NOT NULL DEFAULT 0,
  title varchar(200) NOT NULL DEFAULT '',
  body longtext NOT NULL,
  body_format varchar(8) NOT NULL DEFAULT 'text',
  edited_at datetime DEFAULT NULL,
  split_from char(36) DEFAULT NULL,
  custom_fields longtext NOT NULL,
  priority varchar(10) NOT NULL DEFAULT 'normal',
  assignee_id bigint(20) unsigned DEFAULT NULL,
  reviewer_id bigint(20) unsigned DEFAULT NULL,
  next_action varchar(20) NOT NULL DEFAULT '',
  step_by bigint(20) unsigned DEFAULT NULL,
  due_date date DEFAULT NULL,
  visibility varchar(10) NOT NULL DEFAULT 'client',
  reporter_id bigint(20) unsigned DEFAULT NULL,
  guest_name varchar(120) NOT NULL DEFAULT '',
  signoff varchar(10) DEFAULT NULL,
  archived_at datetime DEFAULT NULL,
  page_url text NOT NULL,
  element_selector text NOT NULL,
  pin_x double DEFAULT NULL,
  pin_y double DEFAULT NULL,
  element_offset_x double DEFAULT NULL,
  element_offset_y double DEFAULT NULL,
  viewport_w int(11) DEFAULT NULL,
  viewport_h int(11) DEFAULT NULL,
  screen_w int(11) DEFAULT NULL,
  screen_h int(11) DEFAULT NULL,
  device_pixel_ratio double DEFAULT NULL,
  browser varchar(80) NOT NULL DEFAULT '',
  browser_version varchar(40) NOT NULL DEFAULT '',
  os varchar(80) NOT NULL DEFAULT '',
  device varchar(80) NOT NULL DEFAULT '',
  user_agent varchar(1024) NOT NULL DEFAULT '',
  console_errors longtext NOT NULL,
  screenshot_file varchar(255) NOT NULL DEFAULT '',
  capture_status varchar(24) NOT NULL DEFAULT 'ok',
  capture_reason varchar(500) NOT NULL DEFAULT '',
  recording_file varchar(255) NOT NULL DEFAULT '',
  recording_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  content_before longtext NOT NULL,
  content_after longtext NOT NULL,
  content_dynamic tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_number (project_id,number),
  KEY column_id (column_id,position),
  KEY project_created (project_id,created_at),
  KEY reporter_id (reporter_id),
  KEY assignee_id (assignee_id),
  KEY split_from (split_from),
  KEY updated_at (updated_at)
) $c;",
			// Guest contact details. Team only (Eh_Feedback_Permissions::can_see_contact).
			"CREATE TABLE {$t['ticket_contacts']} (
  id char(36) NOT NULL,
  ticket_id char(36) NOT NULL,
  name varchar(120) NOT NULL DEFAULT '',
  email varchar(320) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ticket_id (ticket_id),
  KEY updated_at (updated_at)
) $c;",
			"CREATE TABLE {$t['comments']} (
  id char(36) NOT NULL,
  ticket_id char(36) NOT NULL,
  parent_id varchar(36) NOT NULL DEFAULT '',
  author_id bigint(20) unsigned DEFAULT NULL,
  body longtext NOT NULL,
  body_format varchar(8) NOT NULL DEFAULT 'text',
  visibility varchar(10) NOT NULL DEFAULT 'members',
  marker varchar(20) NOT NULL DEFAULT '',
  marker_to bigint(20) unsigned DEFAULT NULL,
  marker_action varchar(20) NOT NULL DEFAULT '',
  edited_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ticket_id (ticket_id,created_at),
  KEY updated_at (updated_at)
) $c;",
			// Files on a ticket's text or a comment (0.13.0, Eh_Feedback_Attachments). state: pending
			// (uploaded, not yet part of anything; only its uploader sees it), ticket, comment.
			"CREATE TABLE {$t['attachments']} (
  id char(36) NOT NULL,
  ticket_id char(36) NOT NULL,
  comment_id varchar(36) NOT NULL DEFAULT '',
  state varchar(10) NOT NULL DEFAULT 'pending',
  uploader_id bigint(20) unsigned DEFAULT NULL,
  file varchar(255) NOT NULL DEFAULT '',
  name varchar(255) NOT NULL DEFAULT '',
  mime varchar(100) NOT NULL DEFAULT '',
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ticket_state (ticket_id,state),
  KEY comment_id (comment_id),
  KEY state_created (state,created_at),
  KEY updated_at (updated_at)
) $c;",
			"CREATE TABLE {$t['mentions']} (
  id char(36) NOT NULL,
  comment_id char(36) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY comment_user (comment_id,user_id),
  KEY user_id (user_id),
  KEY updated_at (updated_at)
) $c;",
			"CREATE TABLE {$t['tags']} (
  id char(36) NOT NULL,
  project_id char(36) NOT NULL,
  name varchar(40) NOT NULL DEFAULT '',
  color varchar(7) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY project_id (project_id),
  KEY updated_at (updated_at)
) $c;",
			"CREATE TABLE {$t['ticket_tags']} (
  id char(36) NOT NULL,
  ticket_id char(36) NOT NULL,
  tag_id char(36) NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ticket_tag (ticket_id,tag_id),
  KEY tag_id (tag_id),
  KEY updated_at (updated_at)
) $c;",
			// History. from/to are small JSON values; text edits are logged without the text.
			"CREATE TABLE {$t['activity']} (
  id char(36) NOT NULL,
  ticket_id char(36) NOT NULL,
  actor_id bigint(20) unsigned DEFAULT NULL,
  action varchar(40) NOT NULL DEFAULT '',
  from_value longtext,
  to_value longtext,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY ticket_id (ticket_id,created_at),
  KEY updated_at (updated_at)
) $c;",
			"CREATE TABLE {$t['notifications']} (
  id char(36) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  ticket_id char(36) DEFAULT NULL,
  kind varchar(40) NOT NULL DEFAULT '',
  actor_id bigint(20) unsigned DEFAULT NULL,
  read_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_created (user_id,created_at),
  KEY updated_at (updated_at)
) $c;",
			// When someone last opened a ticket (blue "new activity" dot).
			"CREATE TABLE {$t['ticket_reads']} (
  id char(36) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  ticket_id char(36) NOT NULL,
  seen_at datetime NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY user_ticket (user_id,ticket_id),
  KEY updated_at (updated_at)
) $c;",
			// Each person's own folded state of a column group.
			"CREATE TABLE {$t['column_group_prefs']} (
  id char(36) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  group_id char(36) NOT NULL,
  collapsed tinyint(1) NOT NULL DEFAULT 0,
  seen_at datetime NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY user_group (user_id,group_id),
  KEY updated_at (updated_at)
) $c;",
			// Spam/rate-limit counters (Eh_Feedback_Guard). bucket = salted hash of kind + window + who:
			// no addresses or emails stored. Rows expire with their window. Not synced.
			"CREATE TABLE {$t['rate_limits']} (
  id char(36) NOT NULL,
  bucket char(64) NOT NULL,
  hits int(11) NOT NULL DEFAULT 0,
  expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY bucket (bucket),
  KEY expires_at (expires_at),
  KEY updated_at (updated_at)
) $c;",
			// Guest sign-ups waiting for the emailed link (W2b, Eh_Feedback_Accounts). One row per link;
			// only a keyed hash of the token is stored. No WordPress user exists until the link is used.
			// Rows are removed when used or after keep_until (a few days). Not synced.
			"CREATE TABLE {$t['signups']} (
  id char(36) NOT NULL,
  email varchar(320) NOT NULL DEFAULT '',
  email_hash char(64) NOT NULL,
  token_hash char(64) NOT NULL,
  ticket_ids text NOT NULL,
  expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
  keep_until bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY email_hash (email_hash),
  KEY keep_until (keep_until),
  KEY updated_at (updated_at)
) $c;",
		);
	}

	/**
	 * Runs on every request: installs or upgrades this site's tables when the stored version
	 * differs. Cheap when nothing changed (one option read, autoloaded).
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::VERSION_OPTION ) !== self::VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or upgrades the tables for the current site and adds the default board once.
	 * Only one request at a time does this (see acquire_lock): WordPress runs no activation hook
	 * on updates, so the first page loads after an update can arrive together.
	 *
	 * @return string[]|null What dbDelta changed (empty when nothing had to change), or null when
	 *                       another request is installing right now (it will finish the job).
	 */
	public static function install() {
		if ( ! self::acquire_lock() ) {
			return null;
		}
		try {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$changes = dbDelta( self::create_statements() );
			self::ensure_default_project();
			Eh_Feedback_Board::ensure_stages(); // 0.15.0: fixed stages on every board.
			Eh_Feedback_Files::ensure_dir(); // The private screenshot folder + its guard files.
			delete_option( self::LEGACY_OPTION );
			update_option( self::VERSION_OPTION, self::VERSION, true );
		} finally {
			self::release_lock();
		}
		return $changes;
	}

	/**
	 * Takes the install lock. A plain INSERT IGNORE on the options table's unique option_name is
	 * atomic (add_option() is not: it checks first, then upserts). A lock older than LOCK_TTL
	 * seconds is left over from a crashed request and is taken over.
	 *
	 * @return bool True if this request holds the lock now.
	 */
	public static function acquire_lock() {
		global $wpdb;
		if ( self::try_lock() ) {
			return true;
		}
		$since = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK_OPTION ) );
		if ( null !== $since && (int) $since < time() - self::LOCK_TTL ) {
			// Remove only that stale lock (not one another request just took), then try once more.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK_OPTION, $since ) );
			return self::try_lock();
		}
		return false;
	}

	/**
	 * One attempt to insert the lock row.
	 *
	 * @return bool
	 */
	private static function try_lock() {
		global $wpdb;
		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
				$wpdb->options,
				self::LOCK_OPTION,
				(string) time(),
				'no'
			)
		);
	}

	/**
	 * Releases the install lock.
	 */
	public static function release_lock() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK_OPTION ) );
		wp_cache_delete( self::LOCK_OPTION, 'options' );
	}

	/**
	 * Activation. On a network-wide activation every site gets its tables.
	 *
	 * @param bool $network_wide Whether activated for the whole network.
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( self::site_ids() as $site_id ) {
				switch_to_blog( $site_id );
				self::install();
				Eh_Feedback_Samples::starter_columns(); // 0.15.4: General, Development, Notes.
				Eh_Feedback_Samples::maybe_add(); // 0.15.2: example tickets on a fresh site.
				restore_current_blog();
			}
			return;
		}
		self::install();
		Eh_Feedback_Samples::starter_columns(); // 0.15.4: General, Development, Notes.
		Eh_Feedback_Samples::maybe_add();
	}

	/**
	 * A site added to a network later gets its tables straight away.
	 *
	 * @param WP_Site $site New site.
	 */
	public static function on_new_site( $site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( EH_FEEDBACK_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		Eh_Feedback_Samples::starter_columns(); // 0.15.4: General, Development, Notes.
		Eh_Feedback_Samples::maybe_add();
		restore_current_blog();
	}

	/**
	 * The default board: one project, four columns, five ticket types (same as hosted).
	 * Only added when there is no project yet.
	 */
	public static function ensure_default_project() {
		global $wpdb;
		$projects = self::table( 'projects' );
		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', $projects ) ) ) {
			return;
		}
		$name       = wp_strip_all_tags( (string) get_bloginfo( 'name' ) );
		$project_id = Eh_Feedback_Store::insert(
			'projects',
			array(
				'name'              => '' !== $name ? mb_substr( $name, 0, 120 ) : 'Website',
				'ticket_prefix'     => 'EH',
				'client_visibility' => 'own',
			)
		);
		$columns = array(
			array( 'New', 0, 'new' ),
			array( 'In progress', 0, 'work' ),
			array( 'Ready for review', 0, 'review' ),
			array( 'Done', 1, 'done' ),
		);
		foreach ( $columns as $i => $col ) {
			Eh_Feedback_Store::insert(
				'columns',
				array(
					'project_id' => $project_id,
					'name'       => $col[0],
					'position'   => $i,
					'is_done'    => $col[1],
					'stage'      => $col[2],
				)
			);
		}
		$bug_fields = array(
			array(
				'key'   => 'what_happened',
				'label' => 'What happened?',
				'hint'  => 'Tell us what you saw.',
			),
			array(
				'key'   => 'expected',
				'label' => 'What did you expect?',
				'hint'  => 'What should have happened instead?',
			),
			array(
				'key'   => 'steps',
				'label' => 'How can we see it too?',
				'hint'  => 'The steps you took, one by one.',
			),
		);
		$types      = array(
			array( 'general', 'General', '💬', array() ),
			array( 'bug', 'Bug', '🐞', $bug_fields ),
			array( 'content_change', 'Content change', '✏️', array() ),
			array( 'design_tweak', 'Design tweak', '🎨', array() ),
			array( 'question', 'Question/idea', '💡', array() ),
		);
		foreach ( $types as $i => $type ) {
			Eh_Feedback_Store::insert(
				'ticket_types',
				array(
					'project_id' => $project_id,
					'type_key'   => $type[0],
					'name'       => $type[1],
					'icon'       => $type[2],
					'fields'     => wp_json_encode( $type[3] ),
					'position'   => $i,
					'is_default' => 0 === $i ? 1 : 0,
				)
			);
		}
	}

	/**
	 * Uninstall for every site. Keeps everything unless the owner ticked "delete all Eh? data
	 * on uninstall" on that site.
	 */
	public static function uninstall_all() {
		if ( is_multisite() ) {
			$kept = false;
			foreach ( self::site_ids() as $site_id ) {
				switch_to_blog( $site_id );
				if ( ! self::uninstall_site() ) {
					$kept = true;
				}
				restore_current_blog();
			}
			// The old network-wide setting (before per-site) only goes when no site kept its data.
			if ( ! $kept ) {
				self::delete_legacy_user_meta();
			}
			return;
		}
		if ( self::uninstall_site() ) {
			self::delete_legacy_user_meta();
		}
	}

	/**
	 * Removes the old unprefixed (network-wide) per-person settings. Current ones are per site.
	 */
	public static function delete_legacy_user_meta() {
		foreach ( self::user_meta_keys() as $meta_key ) {
			delete_metadata( 'user', 0, $meta_key, '', true );
		}
	}

	/**
	 * Uninstall for the current site.
	 *
	 * @return bool True if data was deleted.
	 */
	public static function uninstall_site() {
		// The old connector's option held only public values: always safe to remove.
		delete_option( self::LEGACY_OPTION );
		if ( ! Eh_Feedback_Settings::get( 'delete_on_uninstall' ) ) {
			return false;
		}
		global $wpdb;
		foreach ( self::table_keys() as $key ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $key ) ) );
		}
		self::delete_upload_dir();
		delete_option( self::VERSION_OPTION );
		delete_option( Eh_Feedback_Settings::OPTION );
		delete_option( Eh_Feedback_Roles::OPTION );
		delete_option( Eh_Feedback_Files::CHECK_OPTION );
		self::delete_leftovers();
		return true;
	}

	/**
	 * Everything else we may have left behind on this site (W5), found by our name prefix so a
	 * forgotten one (the install lock, a transient, an event added later) cannot stay: options and
	 * transients starting with "eh_feedback_", scheduled events starting with "eh_feedback_", the
	 * per-person settings of this site in user meta (the "new activity" time, the support banner's hour of
	 * quiet) and our capabilities if some role editor stored them on a role. Our capabilities are
	 * normally worked out on the fly and never stored, so there is usually nothing to remove.
	 */
	private static function delete_leftovers() {
		global $wpdb;
		$prefix = $wpdb->esc_like( 'eh_feedback_' );
		$names  = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$prefix . '%',
				$wpdb->esc_like( '_transient_' ) . $prefix . '%',
				$wpdb->esc_like( '_transient_timeout_' ) . $prefix . '%'
			)
		);
		foreach ( $names as $name ) {
			delete_option( $name ); // Through the API, so WordPress' option cache is cleaned too.
		}

		$cron = _get_cron_array();
		foreach ( is_array( $cron ) ? $cron : array() as $hooks ) {
			foreach ( is_array( $hooks ) ? array_keys( $hooks ) : array() as $hook ) {
				if ( 0 === strpos( (string) $hook, 'eh_feedback_' ) ) {
					wp_unschedule_hook( (string) $hook );
				}
			}
		}

		// Per-person settings are kept per site (get_user_option: the key carries this site's table
		// prefix), so only this site's are removed here; other sites of a network keep theirs.
		foreach ( self::user_meta_keys() as $meta_key ) {
			delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . $meta_key, '', true );
		}

		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( array( Eh_Feedback_Roles::CAP_MANAGE, Eh_Feedback_Roles::CAP_TEAM, Eh_Feedback_Roles::CAP_CLIENT ) as $cap ) {
				if ( isset( $role->capabilities[ $cap ] ) ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	/**
	 * Names of the per-person settings we keep in user meta.
	 *
	 * @return string[]
	 */
	public static function user_meta_keys() {
		return array( Eh_Feedback_Features::UNREAD_SINCE_META, Eh_Feedback_Support::DISMISS_META );
	}

	/**
	 * Path of our private uploads folder for the current site ('' if uploads are unavailable).
	 *
	 * @return string
	 */
	public static function upload_dir() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		return trailingslashit( $uploads['basedir'] ) . self::UPLOAD_DIR;
	}

	/**
	 * Deletes our uploads folder. Only that exact folder, never a link to somewhere else.
	 * Tries WordPress' file system first; on hosts where that needs FTP details (none are given
	 * during uninstall) it falls back to plain PHP, so "delete all data" never leaves files behind.
	 */
	public static function delete_upload_dir() {
		$dir = self::upload_dir();
		if ( '' === $dir || is_link( $dir ) || ! is_dir( $dir ) ) {
			return;
		}
		/**
		 * Whether to try WordPress' file system API first (tests switch it off to check the fallback).
		 *
		 * @param bool $use True by default.
		 */
		// W6: WordPress' recursive delete treats a link to a folder as a folder and empties its target.
		// We never make links in our folder; if one is there anyway, only our own link-safe delete runs.
		if ( apply_filters( 'eh_feedback_uninstall_use_wp_filesystem', true ) && ! self::has_links( $dir ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( WP_Filesystem( false, false, true ) ) {
				global $wp_filesystem;
				$wp_filesystem->delete( $dir, true, 'd' );
			}
		}
		if ( is_dir( $dir ) && ! is_link( $dir ) ) {
			self::delete_tree( $dir );
		}
	}

	/**
	 * Whether a folder contains a link anywhere inside it (links are never entered).
	 *
	 * @param string $dir Folder.
	 * @return bool
	 */
	public static function has_links( $dir ) {
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), // No FOLLOW_SYMLINKS.
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $items as $item ) {
			if ( is_link( $item->getPathname() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Plain-PHP recursive delete of a folder. Links are removed as links (their targets are never
	 * entered or touched).
	 *
	 * @param string $dir Folder.
	 * @return bool True if the folder is gone.
	 */
	public static function delete_tree( $dir ) {
		if ( is_link( $dir ) || ! is_dir( $dir ) ) {
			return false;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), // No FOLLOW_SYMLINKS.
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$path = $item->getPathname();
			if ( is_link( $path ) || ! is_dir( $path ) ) {
				wp_delete_file( $path );
			} else {
				rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Fallback when WP_Filesystem is unavailable.
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Same.
		return ! file_exists( $dir );
	}

	/**
	 * All site IDs of the network.
	 *
	 * @return int[]
	 */
	private static function site_ids() {
		return array_map(
			'intval',
			get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			)
		);
	}
}
