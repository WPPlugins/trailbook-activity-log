<?php
/**
 * Glue for GooseWatch (the Quiet Plugins site checkup) and any plugin that sends the same
 * signals: when a check changes from fine to "Look at this" or "Problem" (and back), and
 * when someone turns two-factor login on or off, the log says so in plain words.
 *
 * It also answers GooseWatch's question "what changed lately that could explain this?",
 * so a red result can say "Anna added the administrator Bob on 3 Nov".
 *
 * Nothing runs unless such a plugin is active: the signals are simply never sent.
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class GooseWatch {

	const TYPE = 'security';

	/** The states a check can be in when it is worth a line. */
	const STATES = array( 'ok', 'look', 'problem' );

	/** What the two-factor signal can say. */
	const TWO_FACTOR = array( 'on', 'off', 'reset', 'codes' );

	public static function init(): void {
		// Hook names, not Together::on(): the core boots later than this runs.
		add_action( 'quiet_plugins_signal_security_changed', array( __CLASS__, 'changed' ) );
		add_action( 'quiet_plugins_signal_security_2fa_changed', array( __CLASS__, 'two_factor' ) );
		add_filter( 'quiet_plugins_ask_changed_recently', array( __CLASS__, 'changed_recently' ), 10, 2 );
		add_filter( 'trailbook_sentence', array( __CLASS__, 'sentence' ), 10, 3 );
		add_filter( 'trailbook_type_groups', array( __CLASS__, 'type_groups' ) );
		add_filter( 'quiet_plugins_together', array( __CLASS__, 'together' ) );
	}

	/**
	 * Signal "security_changed".
	 *
	 * @param array $d product, check, title, from, to (each of ok, look, problem).
	 */
	public static function changed( $d ): void {
		$d     = (array) $d;
		$check = sanitize_key( (string) ( $d['check'] ?? '' ) );
		$from  = (string) ( $d['from'] ?? '' );
		$to    = (string) ( $d['to'] ?? '' );
		if ( '' === $check || ! in_array( $from, self::STATES, true ) || ! in_array( $to, self::STATES, true ) || $from === $to ) {
			return;
		}
		Logger::log(
			array(
				'action'      => 'security_changed',
				'object_type' => self::TYPE,
				'object_name' => (string) ( $d['title'] ?? $check ),
				'context'     => array(
					'check'   => $check,
					'from'    => $from,
					'to'      => $to,
					'product' => sanitize_key( (string) ( $d['product'] ?? '' ) ),
				),
				// A check that flips back and forth during one afternoon is one line.
				'group'       => 'security:' . $check,
				'window'      => 6 * HOUR_IN_SECONDS,
				'merge'       => array( __CLASS__, 'merge' ),
			)
		);
	}

	/** A folded line keeps where the check started and where it is now. */
	public static function merge( array $old, array $new ): array {
		return array_merge( $old, $new, array( 'from' => $old['from'] ?? ( $new['from'] ?? '' ) ) );
	}

	/**
	 * Signal "security_2fa_changed".
	 *
	 * @param array $d product, user (id), what (on, off, reset, codes).
	 */
	public static function two_factor( $d ): void {
		$d    = (array) $d;
		$what = (string) ( $d['what'] ?? '' );
		$user = get_userdata( (int) ( $d['user'] ?? 0 ) );
		if ( ! in_array( $what, self::TWO_FACTOR, true ) || ! $user ) {
			return;
		}
		Logger::log(
			array(
				'action'      => 'two_factor_' . $what,
				'object_type' => 'user',
				'object_id'   => (int) $user->ID,
				'object_name' => (string) ( $user->display_name ?: $user->user_login ),
				'context'     => array( 'product' => sanitize_key( (string) ( $d['product'] ?? '' ) ) ),
			)
		);
	}

	/** Escaped HTML, like every sentence. */
	public static function sentence( $html, $row, $c ) {
		$action = (string) ( $row->action ?? '' );
		if ( '' !== $html ) {
			return $html;
		}
		$name = '<strong>' . esc_html( (string) $row->object_name ) . '</strong>';
		switch ( $action ) {
			case 'security_changed':
				$to = (string) ( $c['to'] ?? '' );
				if ( 'problem' === $to ) {
					/* translators: %s: name of a check, e.g. "Private files that can be opened". */
					return sprintf( esc_html__( 'ran a GooseWatch check: %s now says Problem', 'trailbook-activity-log' ), $name );
				}
				if ( 'look' === $to ) {
					/* translators: %s: name of a check. */
					return sprintf( esc_html__( 'ran a GooseWatch check: %s now says Look at this', 'trailbook-activity-log' ), $name );
				}
				/* translators: %s: name of a check. */
				return sprintf( esc_html__( 'ran a GooseWatch check: %s is fine now', 'trailbook-activity-log' ), $name );
			case 'two_factor_on':
				return esc_html__( 'turned on two-factor login for their account', 'trailbook-activity-log' );
			case 'two_factor_off':
				return esc_html__( 'turned off two-factor login for their account', 'trailbook-activity-log' );
			case 'two_factor_codes':
				return esc_html__( 'made new recovery codes for two-factor login', 'trailbook-activity-log' );
			case 'two_factor_reset':
				/* translators: %s: a person's name. */
				return sprintf( esc_html__( 'turned off two-factor login for %s', 'trailbook-activity-log' ), $name );
		}
		return $html;
	}

	/** Check results belong with settings in the "What" filter. */
	public static function type_groups( array $groups ): array {
		if ( isset( $groups['settings'][1] ) && is_array( $groups['settings'][1] ) ) {
			$groups['settings'][1][] = self::TYPE;
		}
		return $groups;
	}

	/**
	 * Together question "changed_recently". $about: check, area (plugins, users, settings), status.
	 * Only the areas TrailBook really logs get an answer, and only for people who may read the log.
	 */
	public static function changed_recently( $answers, $about ) {
		$answers = (array) $answers;
		$about   = (array) $about;
		$area    = (string) ( $about['area'] ?? '' );
		if ( ! current_user_can( Settings::VIEW_CAP ) ) {
			return $answers;
		}
		if ( 'users' === $area ) {
			$types = array( 'user' );
			$want  = array( 'user_created', 'user_role_changed', 'user_deleted' );
		} elseif ( 'plugins' === $area ) {
			$types = array( 'plugin', 'theme', 'core' );
			$want  = array( 'plugin_installed', 'plugin_updated', 'plugin_activated', 'plugin_deactivated', 'plugin_deleted', 'theme_installed', 'theme_updated', 'theme_switched', 'core_updated' );
		} else {
			return $answers;
		}
		$found = DB::query(
			array(
				'types'    => $types,
				'since'    => gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
				'per_page' => 30,
			)
		);
		$lines = array();
		foreach ( $found['rows'] as $row ) {
			if ( ! in_array( $row->action, $want, true ) ) {
				continue;
			}
			$lines[] = sprintf(
				/* translators: 1: person, 2: what they did, e.g. "updated the plugin X", 3: date. */
				esc_html__( '%1$s %2$s on %3$s.', 'trailbook-activity-log' ),
				'<strong>' . esc_html( Describer::actor( $row ) ) . '</strong>',
				Describer::sentence( $row ),
				esc_html( wp_date( get_option( 'date_format' ), strtotime( $row->updated_at . ' UTC' ) ) )
			);
			if ( count( $lines ) >= 2 ) {
				break;
			}
		}
		foreach ( $lines as $i => $line ) {
			$answers[] = array(
				'product' => 'trailbook',
				'text'    => ( 0 === $i ? esc_html__( 'In the last week: ', 'trailbook-activity-log' ) : '' ) . $line,
				'actions' => 0 === $i ? array( array( __( 'See it in the activity log', 'trailbook-activity-log' ), Admin::url() ) ) : array(),
			);
		}
		return $answers;
	}

	/** Listed on the Quiet Plugins home, only when GooseWatch is really there. */
	public static function together( array $items ): array {
		if ( defined( 'GOOSEWATCH_VERSION' ) ) {
			$items['trailbook-goosewatch'] = array(
				'title'    => __( 'Checkup results in the log', 'trailbook-activity-log' ),
				'text'     => __( 'When a GooseWatch check starts saying Look at this or Problem, or someone turns two-factor login on or off, TrailBook writes it down.', 'trailbook-activity-log' ),
				'products' => array( 'goosewatch', 'trailbook' ),
				'lead'     => 'trailbook',
			);
		}
		return $items;
	}
}
