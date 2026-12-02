<?php
/**
 * Writes events. Works out who did it, and folds repeated events
 * (14 saves of the same page in an hour) into a single row with a count.
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class Logger {

	/**
	 * Log one event.
	 *
	 * @param array $event {
	 *     @type string   $action         e.g. 'updated', 'plugin_updated'.
	 *     @type string   $object_type    content | plugin | theme | core | user | settings | media | menu | login.
	 *     @type string   $object_subtype Post type, option group etc.
	 *     @type int      $object_id
	 *     @type string   $object_name
	 *     @type array    $context        Small extra details (versions, revision ids). Never secrets.
	 *     @type string   $group          Events with the same group key from the same person inside $window are merged.
	 *     @type int      $window         Seconds. Default 1 hour.
	 *     @type callable $merge          fn( array $old, array $new ): array, for the merged row's context.
	 *     @type WP_User  $user           Override the actor (e.g. on login, before the current user is set).
	 * }
	 * @return int Row id, 0 when skipped.
	 */
	public static function log( array $event ): int {
		$event = wp_parse_args(
			$event,
			array(
				'action'         => '',
				'object_type'    => '',
				'object_subtype' => '',
				'object_id'      => 0,
				'object_name'    => '',
				'context'        => array(),
				'group'          => '',
				'window'         => HOUR_IN_SECONDS,
				'merge'          => null,
				'user'           => null,
			)
		);

		if ( '' === $event['action'] || ! apply_filters( 'trailbook_should_log', true, $event ) ) {
			return 0;
		}

		$actor = self::actor( $event['user'] );
		$now   = gmdate( 'Y-m-d H:i:s' );

		// Merge into a recent matching row instead of adding a new one.
		if ( '' !== $event['group'] ) {
			$key  = md5( $actor['actor'] . '|' . $actor['user_id'] . '|' . $event['group'] );
			$prev = DB::find_group( $key, gmdate( 'Y-m-d H:i:s', time() - (int) $event['window'] ) );
			if ( $prev ) {
				$old     = json_decode( (string) $prev->context, true ) ?: array();
				$context = is_callable( $event['merge'] ) ? call_user_func( $event['merge'], $old, $event['context'] ) : array_merge( $old, $event['context'] );
				DB::bump( (int) $prev->id, $now, $context );
				do_action( 'trailbook_logged', (int) $prev->id, $event, true );
				return (int) $prev->id;
			}
		} else {
			$key = '';
		}

		$id = DB::insert(
			array(
				'created_at'     => $now,
				'updated_at'     => $now,
				'user_id'        => $actor['user_id'],
				'user_name'      => mb_substr( $actor['user_name'], 0, 100 ),
				'user_role'      => mb_substr( $actor['user_role'], 0, 50 ),
				'actor'          => $actor['actor'],
				'action'         => mb_substr( $event['action'], 0, 40 ),
				'object_type'    => mb_substr( $event['object_type'], 0, 30 ),
				'object_subtype' => mb_substr( (string) $event['object_subtype'], 0, 50 ),
				'object_id'      => (int) $event['object_id'],
				'object_name'    => mb_substr( wp_strip_all_tags( (string) $event['object_name'] ), 0, 255 ),
				'group_key'      => $key,
				'count'          => 1,
				'context'        => $event['context'] ? wp_json_encode( $event['context'] ) : null,
				'ip'             => self::ip(),
			)
		);

		if ( $id ) {
			do_action( 'trailbook_logged', $id, $event, false );
		}
		return $id;
	}

	/** Who is doing this right now. */
	public static function actor( $user = null ): array {
		if ( ! $user instanceof \WP_User ) {
			$user = wp_get_current_user();
		}

		if ( $user && $user->exists() ) {
			return array(
				'actor'     => 'user',
				'user_id'   => (int) $user->ID,
				'user_name' => (string) ( $user->display_name ?: $user->user_login ),
				'user_role' => (string) ( $user->roles ? reset( $user->roles ) : '' ),
			);
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$actor = 'cli';
		} elseif ( wp_doing_cron() ) {
			$actor = 'cron';
		} else {
			$actor = 'visitor';
		}

		return array(
			'actor'     => $actor,
			'user_id'   => 0,
			'user_name' => '',
			'user_role' => '',
		);
	}

	/** Only when the site owner turned it on, and only the direct connection address (headers can be faked). */
	private static function ip(): string {
		if ( ! Settings::get( 'log_ip' ) || ! isset( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}
		$ip = filter_var( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ), FILTER_VALIDATE_IP );
		return $ip ? (string) $ip : '';
	}
}
