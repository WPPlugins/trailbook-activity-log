<?php
/**
 * Settings, all in one option. Defaults are the quiet, private choice.
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION = 'trailbook_settings';

	/** Virtual capability, worked out on the fly from the settings (nothing is written to the roles). */
	const VIEW_CAP = 'trailbook_view_log';

	public static function defaults(): array {
		return array(
			'retention'  => 90,       // Days. 0 = keep forever.
			'viewers'    => 'admins', // admins | roles.
			'roles'      => array(),  // Extra roles that may read the log when viewers = roles.
			'log_logins' => 0,
			'log_ip'     => 0,
		);
	}

	public static function init(): void {
		add_filter( 'user_has_cap', array( __CLASS__, 'grant_view_cap' ), 10, 4 );
	}

	public static function all(): array {
		$all = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		// 0.1.0 had a simple "editors" switch.
		if ( 'editors' === $all['viewers'] ) {
			$all['viewers'] = 'roles';
			$all['roles']   = array( 'editor' );
		}
		return $all;
	}

	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/** The retention periods to choose from, in days. 0 = forever. */
	public static function retention_choices(): array {
		return array( 30, 90, 365, 0 );
	}

	public static function retention_days(): int {
		$days = (int) self::get( 'retention' );
		return in_array( $days, self::retention_choices(), true ) ? $days : 90;
	}

	/** Roles (other than administrator) that may read the log. */
	public static function view_roles(): array {
		if ( 'roles' !== self::get( 'viewers' ) ) {
			return array();
		}
		return array_values( array_intersect( (array) self::get( 'roles' ), array_keys( wp_roles()->get_names() ) ) );
	}

	/**
	 * Hand out our virtual capability. Administrators (manage_options) always get it,
	 * plus anyone with one of the selected roles. Add-ons can narrow or widen it with
	 * the trailbook_can_view filter (e.g. "only these people").
	 */
	public static function grant_view_cap( $allcaps, $caps, $args, $user ) {
		if ( ! in_array( self::VIEW_CAP, (array) $caps, true ) || ! $user instanceof \WP_User ) {
			return $allcaps;
		}
		$ok = ! empty( $allcaps['manage_options'] ) || (bool) array_intersect( (array) $user->roles, self::view_roles() );

		$allcaps[ self::VIEW_CAP ] = (bool) apply_filters( 'trailbook_can_view', $ok, $user );
		return $allcaps;
	}

	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$days  = (int) ( $input['retention'] ?? 90 );
		$roles = array_map( 'sanitize_key', (array) ( $input['roles'] ?? array() ) );
		$roles = array_values( array_diff( array_intersect( $roles, array_keys( wp_roles()->get_names() ) ), array( 'administrator' ) ) );

		$clean = array(
			'retention'  => in_array( $days, self::retention_choices(), true ) ? $days : 90,
			'viewers'    => ( 'roles' === ( $input['viewers'] ?? '' ) && $roles ) ? 'roles' : 'admins',
			'roles'      => $roles,
			'log_logins' => empty( $input['log_logins'] ) ? 0 : 1,
			'log_ip'     => empty( $input['log_ip'] ) ? 0 : 1,
		);

		// Add-ons keep their own keys in the same option.
		return (array) apply_filters( 'trailbook_sanitize_settings', $clean, $input );
	}
}
