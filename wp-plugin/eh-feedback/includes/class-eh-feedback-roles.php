<?php
/**
 * WordPress roles -> Eh? roles, and our own capabilities.
 *
 * Eh? roles: owner > team > client > none. Guests are logged-out visitors (user ID 0), not a role.
 * Each WordPress role on the site (including custom ones from other plugins, added at any time)
 * maps to one Eh? role. The owner picks it on the settings page; a role nobody picked yet gets a
 * default from what it can do in WordPress (never from its name):
 *   manage_options -> owner, edit_others_posts -> team, read -> client, else none.
 * A role with manage_options is always owner: it can change any plugin anyway, so limiting it
 * here would only lock the site's admins out of our settings.
 *
 * Our capabilities are computed on the fly (filter `user_has_cap`) from that mapping and never
 * saved into WordPress roles, so nothing is left behind and nothing can drift:
 *   eh_feedback_manage  owner: plugin settings
 *   eh_feedback_team    owner + team: see all tickets, move, assign, edit the board
 *   eh_feedback_client  owner + team + client: send feedback, see own tickets
 * Code checks these capabilities or Eh_Feedback_Permissions, never a role name.
 *
 * @package EhFeedback
 */

defined( 'ABSPATH' ) || exit;

/**
 * Role mapping and capabilities.
 */
class Eh_Feedback_Roles {

	const OPTION = 'eh_feedback_roles';

	const OWNER  = 'owner';
	const TEAM   = 'team';
	const CLIENT = 'client';
	const NONE   = 'none';

	const CAP_MANAGE = 'eh_feedback_manage';
	const CAP_TEAM   = 'eh_feedback_team';
	const CAP_CLIENT = 'eh_feedback_client';

	/**
	 * WordPress capabilities a guest-made account may have. Anything more (posting, uploading,
	 * editing) is refused, whatever the Eh? mapping says.
	 */
	const GUEST_ACCOUNT_CAPS = array( 'read', 'level_0' );

	/**
	 * Hook up.
	 */
	public static function init() {
		add_filter( 'user_has_cap', array( __CLASS__, 'filter_user_caps' ), 10, 4 );
	}

	/**
	 * Eh? roles from highest to lowest.
	 *
	 * @return string[]
	 */
	public static function levels() {
		return array( self::OWNER, self::TEAM, self::CLIENT, self::NONE );
	}

	/**
	 * Rank for comparing roles (higher = more access). Unknown values rank as none.
	 *
	 * @param string $eh_role Eh? role.
	 * @return int
	 */
	public static function rank( $eh_role ) {
		$ranks = array(
			self::OWNER  => 3,
			self::TEAM   => 2,
			self::CLIENT => 1,
		);
		return is_string( $eh_role ) && isset( $ranks[ $eh_role ] ) ? $ranks[ $eh_role ] : 0;
	}

	/**
	 * Capabilities a WordPress role has (true ones only). Empty for an unknown role.
	 *
	 * @param string $slug Role slug.
	 * @return array<string,bool>
	 */
	private static function role_caps( $slug ) {
		$role = wp_roles()->get_role( $slug );
		if ( ! $role || ! is_array( $role->capabilities ) ) {
			return array();
		}
		return array_filter( $role->capabilities );
	}

	/** WordPress' own roles that are clients by default. */
	const CORE_CLIENT_ROLES = array( 'subscriber', 'contributor', 'author' );

	/**
	 * Default Eh? role of a WordPress role nobody has chosen for yet:
	 * manage_options = Owner, edit_others_posts = Team member, WordPress' own Subscriber,
	 * Contributor and Author = Client. A role from another plugin that can only read (a shop's
	 * "customer", a membership level) gets No access until the owner picks: those are usually
	 * every customer of the site, who should not get the feedback button by surprise. A role from
	 * another plugin that can do more than read (but not edit others' posts) is a Client.
	 *
	 * @param array<string,bool> $caps Capabilities.
	 * @param string             $slug Role slug ('' = judge by capabilities only).
	 * @return string
	 */
	public static function default_for_caps( array $caps, $slug = '' ) {
		if ( ! empty( $caps['manage_options'] ) ) {
			return self::OWNER;
		}
		if ( ! empty( $caps['edit_others_posts'] ) ) {
			return self::TEAM;
		}
		if ( empty( $caps['read'] ) ) {
			return self::NONE;
		}
		if ( in_array( $slug, self::CORE_CLIENT_ROLES, true ) ) {
			return self::CLIENT;
		}
		$more = array_diff( array_keys( array_filter( $caps ) ), array( 'read', 'level_0' ) );
		return array() === $more ? self::NONE : self::CLIENT;
	}

	/**
	 * Whether a WordPress role is fixed to owner (it has manage_options).
	 *
	 * @param string $slug Role slug.
	 * @return bool
	 */
	public static function is_locked_owner( $slug ) {
		$caps = self::role_caps( $slug );
		return ! empty( $caps['manage_options'] );
	}

	/**
	 * The owner's saved choices (only valid entries).
	 *
	 * @return array<string,string> Role slug => Eh? role.
	 */
	public static function saved_map() {
		$saved = get_option( self::OPTION, array() );
		$out   = array();
		if ( ! is_array( $saved ) ) {
			return $out;
		}
		foreach ( $saved as $slug => $eh_role ) {
			if ( is_string( $slug ) && is_string( $eh_role ) && in_array( $eh_role, self::levels(), true ) ) {
				$out[ $slug ] = $eh_role;
			}
		}
		return $out;
	}

	/**
	 * Eh? role of one WordPress role. Unknown roles (deleted, misspelled) get none.
	 *
	 * @param string $slug Role slug.
	 * @return string
	 */
	public static function for_role( $slug ) {
		if ( ! is_string( $slug ) || null === wp_roles()->get_role( $slug ) ) {
			return self::NONE;
		}
		if ( self::is_locked_owner( $slug ) ) {
			return self::OWNER;
		}
		$saved = self::saved_map();
		if ( isset( $saved[ $slug ] ) ) {
			return $saved[ $slug ];
		}
		return self::default_for_caps( self::role_caps( $slug ), $slug );
	}

	/**
	 * Every role on the site with its Eh? role, for the settings page.
	 *
	 * @return array<string,array{name:string,eh_role:string,is_default:bool,locked:bool}>
	 */
	public static function table() {
		$saved = self::saved_map();
		$out   = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$out[ $slug ] = array(
				'name'       => translate_user_role( $name ),
				'eh_role'    => self::for_role( $slug ),
				'is_default' => ! isset( $saved[ $slug ] ),
				'locked'     => self::is_locked_owner( $slug ),
			);
		}
		return $out;
	}

	/**
	 * Cleans the settings form: only roles that exist, only known Eh? roles. Locked owner roles
	 * are not stored (they are always owner). A role left on "default" is not stored either, so
	 * it keeps following its WordPress capabilities.
	 *
	 * @param mixed $input Raw value (role slug => Eh? role or 'default').
	 * @return array<string,string>
	 */
	public static function sanitize( $input ) {
		$out = array();
		if ( ! is_array( $input ) ) {
			return $out;
		}
		$names = wp_roles()->get_names();
		foreach ( $input as $slug => $eh_role ) {
			if ( ! is_string( $slug ) || ! isset( $names[ $slug ] ) || ! is_string( $eh_role ) ) {
				continue;
			}
			if ( self::is_locked_owner( $slug ) || ! in_array( $eh_role, self::levels(), true ) ) {
				continue;
			}
			$out[ $slug ] = $eh_role;
		}
		return $out;
	}

	/**
	 * Eh? role of a user on the current site. Logged-out (0) and unknown users get none.
	 * Multisite: super admins are owners on every site; anyone else needs a role on this site.
	 *
	 * @param int|WP_User $user User ID or object.
	 * @return string
	 */
	public static function for_user( $user ) {
		if ( ! $user instanceof WP_User ) {
			$user = $user ? get_userdata( (int) $user ) : false;
		}
		if ( ! $user instanceof WP_User || ! $user->exists() ) {
			return self::NONE;
		}
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			return self::OWNER;
		}
		return self::from_roles_and_caps( (array) $user->roles, (array) $user->allcaps );
	}

	/**
	 * Highest Eh? role among the user's WordPress roles. A user given manage_options directly
	 * (not through a role) is an owner too.
	 *
	 * @param string[]           $roles   Role slugs on this site.
	 * @param array<string,bool> $allcaps The user's capabilities on this site.
	 * @return string
	 */
	private static function from_roles_and_caps( array $roles, array $allcaps ) {
		if ( ! empty( $allcaps['manage_options'] ) ) {
			return self::OWNER;
		}
		$best = self::NONE;
		foreach ( $roles as $slug ) {
			$eh_role = self::for_role( $slug );
			if ( self::rank( $eh_role ) > self::rank( $best ) ) {
				$best = $eh_role;
			}
		}
		return $best;
	}

	/**
	 * Our capabilities for an Eh? role.
	 *
	 * @param string $eh_role Eh? role.
	 * @return array<string,bool>
	 */
	public static function caps_for( $eh_role ) {
		$rank = self::rank( $eh_role );
		return array(
			self::CAP_MANAGE => $rank >= 3,
			self::CAP_TEAM   => $rank >= 2,
			self::CAP_CLIENT => $rank >= 1,
		);
	}

	/**
	 * `user_has_cap` filter: sets our three capabilities from the mapping and removes any copy
	 * that another plugin or a role editor stored, so the mapping is the only source.
	 *
	 * @param array<string,bool> $allcaps All the user's capabilities.
	 * @param string[]           $caps    Requested primitive capabilities (unused).
	 * @param array<int,mixed>   $args    Arguments of the check (unused).
	 * @param WP_User            $user    The user.
	 * @return array<string,bool>
	 */
	public static function filter_user_caps( $allcaps, $caps, $args, $user ) {
		unset( $caps, $args );
		$allcaps = is_array( $allcaps ) ? $allcaps : array();
		$eh_role = ( $user instanceof WP_User && $user->exists() )
			? self::from_roles_and_caps( (array) $user->roles, $allcaps )
			: self::NONE;
		foreach ( self::caps_for( $eh_role ) as $cap => $granted ) {
			if ( $granted ) {
				$allcaps[ $cap ] = true;
			} else {
				unset( $allcaps[ $cap ] );
			}
		}
		return $allcaps;
	}

	/**
	 * The WordPress role a guest's new account may get (W2b), or '' if none is safe.
	 * Safe = the role exists, maps to exactly Client, and has no WordPress capability beyond
	 * reading. Anything else fails closed: no account is created.
	 *
	 * @param string|null $slug Wanted role; null = the saved setting.
	 * @return string
	 */
	public static function safe_guest_role( $slug = null ) {
		if ( null === $slug ) {
			$slug = (string) Eh_Feedback_Settings::get( 'guest_account_role' );
		}
		if ( ! is_string( $slug ) || '' === $slug || null === wp_roles()->get_role( $slug ) ) {
			return '';
		}
		if ( self::CLIENT !== self::for_role( $slug ) ) {
			return '';
		}
		$extra = array_diff( array_keys( self::role_caps( $slug ) ), self::GUEST_ACCOUNT_CAPS );
		return array() === $extra ? $slug : '';
	}
}
