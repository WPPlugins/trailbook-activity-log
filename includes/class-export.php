<?php
/**
 * CSV export of exactly what the log screen shows (same filters).
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class Export {

	const ACTION = 'trailbook_csv';
	const LIMIT  = 50000;

	public static function init(): void {
		add_action( 'trailbook_filters_after', array( __CLASS__, 'button' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'download' ) );
	}

	/** Download link for a CSV with these filters (what, who, when, s), as the Activity tab uses them. */
	public static function url( array $args = array() ): string {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => self::ACTION ), $args ), admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	public static function button( array $filters ): void {
		$args = array_filter( $filters['raw'], static fn( $v, $k ) => 'paged' !== $k && '' !== $v && 0 !== $v, ARRAY_FILTER_USE_BOTH );
		echo '<a class="button trailbook-export" href="' . esc_url( self::url( $args ) ) . '">' . esc_html__( 'Export CSV', 'trailbook-activity-log' ) . '</a>';
	}

	public static function download(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Settings::VIEW_CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export the activity log.', 'trailbook-activity-log' ), '', array( 'response' => 403 ) );
		}

		$filters = Admin::current_filters();
		$name    = 'activity-log-' . sanitize_title( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . wp_date( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- not a file: PHP's output stream, so a big log streams to the browser without being held in memory.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- same stream; the byte-order mark makes Excel read the file as UTF-8.
		fputcsv( $out, array( __( 'Date', 'trailbook-activity-log' ), __( 'Time', 'trailbook-activity-log' ), __( 'Who', 'trailbook-activity-log' ), __( 'Role', 'trailbook-activity-log' ), __( 'What happened', 'trailbook-activity-log' ), __( 'Type', 'trailbook-activity-log' ), __( 'Object', 'trailbook-activity-log' ), __( 'Times', 'trailbook-activity-log' ), __( 'IP address', 'trailbook-activity-log' ) ) );

		$page = 1;
		$done = 0;
		do {
			$res = DB::query( $filters['query'] + array( 'per_page' => 1000, 'page' => $page ) );
			foreach ( $res['rows'] as $row ) {
				$ts = strtotime( $row->updated_at . ' UTC' );
				fputcsv(
					$out,
					array_map(
						array( __CLASS__, 'cell' ),
						array(
							wp_date( 'Y-m-d', $ts ),
							wp_date( 'H:i', $ts ),
							Describer::actor( $row ),
							'' !== $row->user_role ? Events::role_name( $row->user_role ) : '',
							html_entity_decode( wp_strip_all_tags( Describer::actor( $row ) . ' ' . Describer::sentence( $row ) ), ENT_QUOTES ),
							$row->object_type,
							$row->object_name,
							(string) $row->count,
							$row->ip,
						)
					)
				);
				++$done;
			}
			++$page;
		} while ( $res['rows'] && $done < min( self::LIMIT, (int) $res['total'] ) );

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the output stream opened above.
		exit;
	}

	/** Spreadsheets run cells starting with = + - @ as formulas. Neutralise them. */
	public static function cell( $value ): string {
		$value = (string) $value;
		return ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? "'" . $value : $value;
	}
}
