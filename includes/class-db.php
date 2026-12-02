<?php
/**
 * One small table for the log. Kept out of wp_posts/wp_options so a busy site
 * doesn't bloat the core tables, and so pruning is a single cheap DELETE.
 *
 * Every SQL statement of the plugin lives in this file.
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

// Our own table has no WordPress API, so it is queried directly. The table name goes
// in as an %i identifier and every value as a placeholder: no variable is ever written into SQL.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

class DB {

	const SCHEMA_VERSION = '1';
	const PRUNE_HOOK     = 'trailbook_daily';

	// Hard ceiling so a runaway import can't fill the disk, whatever the retention says.
	const MAX_ROWS = 1000000;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'trailbook_events';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_name varchar(100) NOT NULL DEFAULT '',
				user_role varchar(50) NOT NULL DEFAULT '',
				actor varchar(20) NOT NULL DEFAULT 'user',
				action varchar(40) NOT NULL,
				object_type varchar(30) NOT NULL DEFAULT '',
				object_subtype varchar(50) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_name varchar(255) NOT NULL DEFAULT '',
				group_key char(32) NOT NULL DEFAULT '',
				count int(10) unsigned NOT NULL DEFAULT 1,
				context longtext NULL,
				ip varchar(45) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY updated_at (updated_at),
				KEY group_key (group_key, updated_at),
				KEY user_id (user_id),
				KEY object_type (object_type)
			) {$charset};"
		);

		update_option( 'trailbook_db_version', self::SCHEMA_VERSION, true ); // Read on every request.
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'trailbook_db_version' ) !== self::SCHEMA_VERSION ) {
			self::install();
		}
	}

	public static function activate(): void {
		self::install();
		if ( ! wp_next_scheduled( self::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PRUNE_HOOK );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::PRUNE_HOOK );
	}

	/** Insert a row, return its id. */
	public static function insert( array $row ): int {
		global $wpdb;
		$ok = $wpdb->insert( self::table(), $row );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/** The newest row with this group key that was touched after $since (GMT). */
	public static function find_group( string $key, string $since ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE group_key = %s AND updated_at >= %s ORDER BY id DESC LIMIT 1', self::table(), $key, $since ) );
		return $row ?: null;
	}

	public static function bump( int $id, string $now, array $context ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET count = count + 1, updated_at = %s, context = %s WHERE id = %d', self::table(), $now, wp_json_encode( $context ), $id ) );
	}

	/**
	 * Read a page of events.
	 *
	 * Every filter is always in the query and switches itself off when it is empty
	 * ("( %s = '' OR ... )"), so the SQL text never changes with the input.
	 *
	 * @param array $args types, user, since (GMT), until (GMT), search, per_page, page.
	 * @return array{rows: object[], total: int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$types    = implode( ',', array_map( 'sanitize_key', (array) ( $args['types'] ?? array() ) ) );
		$user     = (int) ( $args['user'] ?? 0 );
		// No date filter = the widest dates MySQL knows (an empty string is not a date in strict mode).
		$since    = '' !== (string) ( $args['since'] ?? '' ) ? (string) $args['since'] : '1000-01-01 00:00:00';
		$until    = '' !== (string) ( $args['until'] ?? '' ) ? (string) $args['until'] : '9999-12-31 23:59:59';
		$search   = (string) ( $args['search'] ?? '' );
		$like     = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		$per_page = max( 1, (int) ( $args['per_page'] ?? 50 ) );
		$offset   = max( 0, ( (int) ( $args['page'] ?? 1 ) - 1 ) * $per_page );

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE ( %s = '' OR FIND_IN_SET( object_type, %s ) ) AND ( %d = 0 OR user_id = %d )
				AND updated_at >= %s AND updated_at < %s AND ( %s = '' OR object_name LIKE %s OR user_name LIKE %s )",
				self::table(),
				$types,
				$types,
				$user,
				$user,
				$since,
				$until,
				$like,
				$like,
				$like
			)
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ( %s = '' OR FIND_IN_SET( object_type, %s ) ) AND ( %d = 0 OR user_id = %d )
				AND updated_at >= %s AND updated_at < %s AND ( %s = '' OR object_name LIKE %s OR user_name LIKE %s )
				ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d",
				self::table(),
				$types,
				$types,
				$user,
				$user,
				$since,
				$until,
				$like,
				$like,
				$like,
				$per_page,
				$offset
			)
		);

		return array(
			'rows'  => $rows ?: array(),
			'total' => $total,
		);
	}

	/** Rows by id, newest first. */
	public static function get_rows( array $ids ): array {
		global $wpdb;
		$ids = implode( ',', array_filter( array_map( 'absint', $ids ) ) );
		if ( '' === $ids ) {
			return array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE FIND_IN_SET( id, %s ) ORDER BY updated_at DESC, id DESC', self::table(), $ids ) ) ?: array();
	}

	/**
	 * The latest line that explains why a page's address stopped working: trashed,
	 * deleted, unpublished, or its address (slug) changed. Matched by post id or slug,
	 * also inside grouped lines ("trashed 4 pages").
	 */
	public static function find_content_event( int $post_id, string $slug ): ?object {
		if ( ! $post_id && '' === $slug ) {
			return null;
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE object_type = 'content' AND action IN ('trashed','deleted','unpublished','updated') ORDER BY updated_at DESC, id DESC LIMIT 400", self::table() ) );
		// The event that explains the page's state NOW: in the trash -> who trashed it,
		// a draft -> who unpublished it, gone -> who deleted it or changed its address.
		$status = $post_id ? get_post_status( $post_id ) : false;
		if ( 'trash' === $status ) {
			$want = array( 'trashed' );
		} elseif ( $status && 'publish' !== $status ) {
			$want = array( 'unpublished' );
		} elseif ( $status ) {
			$want = array( 'updated' );
		} else {
			$want = array( 'deleted', 'updated', 'trashed', 'unpublished' );
		}
		// Several things in the same second (a test, a bulk action): the first in $want wins.
		$best = null;
		foreach ( (array) $rows as $row ) {
			if ( $best && $row->updated_at !== $best->updated_at ) {
				break;
			}
			$r = array_search( $row->action, $want, true );
			if ( false !== $r && self::explains( $row, $post_id, $slug ) && ( ! $best || $r < array_search( $best->action, $want, true ) ) ) {
				$best = $row;
			}
		}
		return $best;
	}

	private static function explains( object $row, int $post_id, string $slug ): bool {
		$c = json_decode( (string) $row->context, true ) ?: array();
		if ( 'updated' === $row->action ) {
			// Only an address change counts, and only one away from THIS slug.
			return '' !== $slug && ( $c['old_slug'] ?? '' ) === $slug && ( $c['slug'] ?? '' ) !== $slug;
		}
		$ids   = array_map( 'intval', (array) ( $c['ids'] ?? array() ) );
		$slugs = (array) ( $c['slugs'] ?? array() );
		if ( $post_id && ( (int) $row->object_id === $post_id || in_array( $post_id, $ids, true ) ) ) {
			return true;
		}
		return '' !== $slug && ( ( $c['slug'] ?? '' ) === $slug || in_array( $slug, $slugs, true ) );
	}

	/** The newest search-field changes of one page or term (MeerScout's "who hid this?"). */
	public static function seo_rows( string $type, int $object_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE action = 'seo_changed' AND object_type = %s AND object_id = %d ORDER BY updated_at DESC, id DESC LIMIT 20", self::table(), $type, $object_id ) );
	}

	/** Users that appear in the log, for the filter dropdown. */
	public static function users(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, MAX(user_name) AS user_name FROM %i WHERE user_id > 0 GROUP BY user_id ORDER BY user_name LIMIT 200', self::table() ) ) ?: array();
	}

	/** How many different people changed something between two GMT times (for the header and reports). */
	public static function people_since( string $since, string $until = '' ): int {
		global $wpdb;
		$until = '' !== $until ? $until : '9999-12-31 23:59:59';
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT user_id) FROM %i WHERE user_id > 0 AND updated_at >= %s AND updated_at < %s', self::table(), $since, $until ) );
	}

	/** Daily cleanup: drop rows older than the retention period, then enforce the row ceiling. */
	public static function prune(): void {
		global $wpdb;
		$table = self::table();
		$days  = Settings::retention_days();

		if ( $days > 0 ) { // 0 = keep forever.
			$limit = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE updated_at < %s', $table, $limit ) );
		}

		$max   = self::MAX_ROWS;
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		if ( $total > $max ) {
			$cut = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $table, $max ) );
			if ( $cut ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d', $table, $cut ) );
			}
		}
	}

	/* ------------------------------------------------------------------
	 * Personal data (Tools > Export / Erase Personal Data)
	 * ------------------------------------------------------------------ */

	/** One page of rows that are about this user: things they did, or things done to their account. */
	public static function rows_for_user( int $user_id, int $per_page, int $page ): array {
		global $wpdb;
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE user_id = %d OR ( object_type IN ('user','login') AND object_id = %d ) ORDER BY id ASC LIMIT %d OFFSET %d",
				self::table(),
				$user_id,
				$user_id,
				$per_page,
				max( 0, ( $page - 1 ) * $per_page )
			)
		);
	}

	/**
	 * Remove this user's name and IP address from the log. The lines stay (what happened
	 * to the site), they just read "A deleted user" from then on.
	 *
	 * @return int Rows changed.
	 */
	public static function anonymize_user( int $user_id ): int {
		global $wpdb;
		$table = self::table();
		$n     = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET user_id = 0, user_name = '', user_role = '', ip = '' WHERE user_id = %d", $table, $user_id ) );
		$n    += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET object_name = '' WHERE object_type IN ('user','login') AND object_id = %d AND object_name <> ''", $table, $user_id ) );
		return $n;
	}

	public static function drop_table(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) );
	}
}
