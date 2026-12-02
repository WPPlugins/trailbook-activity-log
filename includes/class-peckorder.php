<?php
/**
 * Order glue: when someone changes the order of a list (PeckOrder, or any Quiet
 * Plugin that sends the "order_changed" signal), the log gets one line
 * ("changed the order of the pages") instead of nothing. Those plugins write
 * the order straight to the database on purpose, so without this the change
 * would be invisible here.
 *
 * Each line also remembers the order from BEFORE the change, so the log can put
 * it back later: "Restore the order from before this" (a request to the plugin
 * that owns the order).
 *
 * Nothing runs unless such a plugin is active: the signal is simply never sent.
 *
 * @package Trailbook
 */

namespace Trailbook;

use QuietPlugins\Together;

defined( 'ABSPATH' ) || exit;

class PeckOrder {

	const TYPE = 'reorder';

	/** Bigger lists than this don't get a restore link (keeps log rows small). */
	const MAX_BEFORE = 1000;

	/** Set while we restore, so that line says "back to how it was on ...". */
	private static $restoring = null;

	public static function init(): void {
		// Hook name, not Together::on(): the core boots later than this runs.
		add_action( 'quiet_plugins_signal_order_changed', array( __CLASS__, 'changed' ) );
		add_filter( 'trailbook_sentence', array( __CLASS__, 'sentence' ), 10, 3 );
		add_filter( 'trailbook_type_groups', array( __CLASS__, 'type_groups' ) );
		add_filter( 'quiet_plugins_together', array( __CLASS__, 'together' ) );
		add_filter( 'trailbook_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_post_trailbook_restore_order', array( __CLASS__, 'restore' ) );
		add_action( 'trailbook_log_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * Signal "order_changed".
	 *
	 * @param array $d product, kind ('post'|'term'), name (post type or taxonomy), changed,
	 *                 how ('moved'|'reset'|'undo'|'restore'), before (id => position).
	 */
	public static function changed( $d ): void {
		$d       = (array) $d;
		$kind    = (string) ( $d['kind'] ?? '' );
		$name    = (string) ( $d['name'] ?? '' );
		$changed = (int) ( $d['changed'] ?? 0 );
		$how     = in_array( $d['how'] ?? '', array( 'moved', 'reset', 'undo', 'restore' ), true ) ? $d['how'] : 'moved';
		if ( ! $changed ) {
			return;
		}

		if ( 'post' === $kind ) {
			$obj = get_post_type_object( $name );
			if ( ! $obj || ! Events::tracks_post_type( $name ) ) {
				return;
			}
		} elseif ( 'term' === $kind ) {
			$obj = get_taxonomy( $name );
			if ( ! $obj ) {
				return;
			}
		} else {
			return;
		}

		$before  = array_map( 'intval', (array) ( $d['before'] ?? array() ) );
		$context = array(
			'kind'    => $kind,
			'how'     => $how,
			'product' => sanitize_key( (string) ( $d['product'] ?? '' ) ),
		);
		if ( $before && count( $before ) <= self::MAX_BEFORE ) {
			$context['before'] = $before;
		}
		if ( 'restore' === $how && self::$restoring ) {
			$context['from'] = self::$restoring;
		}

		Logger::log(
			array(
				'action'         => 'reordered',
				'object_type'    => self::TYPE,
				'object_subtype' => $name,
				'object_name'    => (string) $obj->labels->name,
				'context'        => $context,
				// Dragging ten items one by one is one piece of work: fold it into one line.
				'group'          => 'restore' === $how ? '' : 'reorder:' . $kind . ':' . $name . ':' . $how,
				'window'         => 15 * MINUTE_IN_SECONDS,
				'merge'          => array( __CLASS__, 'merge' ),
			)
		);
	}

	/** Folded lines keep the EARLIEST position of every item: "before" means before the first drag. */
	public static function merge( array $old, array $new ): array {
		$merged = array_merge( $old, $new );
		if ( isset( $old['before'] ) || isset( $new['before'] ) ) {
			$both = (array) ( $old['before'] ?? array() ) + (array) ( $new['before'] ?? array() );
			if ( isset( $old['before'] ) && isset( $new['before'] ) && count( $both ) <= self::MAX_BEFORE ) {
				$merged['before'] = $both;
			} else {
				unset( $merged['before'] ); // One part is missing or too big: a restore would be half a truth.
			}
		}
		return $merged;
	}

	/** "Restore the order from before this", when the plugin that owns the list says this user may. */
	public static function row_meta( array $meta, $row ): array {
		if ( 'reordered' !== ( $row->action ?? '' ) ) {
			return $meta;
		}
		$c = json_decode( (string) $row->context, true ) ?: array();
		if ( empty( $c['before'] ) || ! class_exists( Together::class ) ) {
			return $meta;
		}
		$may = Together::request(
			'restore_order',
			array(
				'product' => (string) ( $c['product'] ?? 'peckorder' ),
				'kind'    => (string) ( $c['kind'] ?? 'post' ),
				'name'    => (string) $row->object_subtype,
				'check'   => true,
			)
		);
		if ( true !== $may ) {
			return $meta;
		}
		$url    = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'trailbook_restore_order',
					'row'    => (int) $row->id,
				),
				admin_url( 'admin-post.php' )
			),
			'trailbook_restore_order_' . (int) $row->id
		);
		$meta[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Restore the order from before this', 'trailbook-activity-log' ) . '</a>';
		return $meta;
	}

	public static function restore(): void {
		check_admin_referer( 'trailbook_restore_order_' . ( isset( $_GET['row'] ) ? absint( wp_unslash( $_GET['row'] ) ) : 0 ) );
		$id = isset( $_GET['row'] ) ? absint( wp_unslash( $_GET['row'] ) ) : 0;
		if ( ! current_user_can( Settings::VIEW_CAP ) || ! class_exists( Together::class ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'trailbook-activity-log' ), 403 );
		}
		$rows = DB::get_rows( array( $id ) );
		$row  = $rows[0] ?? null;
		$c    = $row ? ( json_decode( (string) $row->context, true ) ?: array() ) : array();
		$n    = 0;
		if ( $row && 'reordered' === $row->action && ! empty( $c['before'] ) ) {
			self::$restoring = (string) $row->created_at;
			$n               = (int) Together::request(
				'restore_order',
				array(
					'product' => (string) ( $c['product'] ?? 'peckorder' ),
					'kind'    => (string) ( $c['kind'] ?? 'post' ),
					'name'    => (string) $row->object_subtype,
					'before'  => (array) $c['before'],
				)
			);
			self::$restoring = null;
		}
		wp_safe_redirect(
			Admin::url(
				array(
					'trailbook_order' => $n ? 'restored' : 'same',
					'trailbook_list'  => $row ? (string) $row->object_name : '',
				)
			)
		);
		exit;
	}

	public static function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which "done" message to show after our own redirect; nothing is changed.
		$state = isset( $_GET['trailbook_order'] ) ? sanitize_key( wp_unslash( $_GET['trailbook_order'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the list name in that message.
		$list = isset( $_GET['trailbook_list'] ) ? sanitize_text_field( wp_unslash( $_GET['trailbook_list'] ) ) : '';
		if ( 'restored' === $state ) {
			/* translators: %s: list name, e.g. "pages". */
			$text = sprintf( __( 'The %s are back in the order they had before that change. Changed your mind? The new line below can be restored too.', 'trailbook-activity-log' ), self::lower( $list ) );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		} elseif ( 'same' === $state ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'Nothing to restore: the list already has that order.', 'trailbook-activity-log' ) . '</p></div>';
		}
	}

	/** Escaped HTML, like every sentence. */
	public static function sentence( $html, $row, $c ) {
		if ( '' !== $html || 'reordered' !== ( $row->action ?? '' ) ) {
			return $html;
		}
		$list  = '<strong>' . esc_html( self::lower( (string) $row->object_name ) ) . '</strong>';
		$count = (int) ( $row->count ?? 1 );
		$how   = (string) ( $c['how'] ?? 'moved' );

		if ( 'reset' === $how ) {
			/* translators: %s: list name, e.g. "pages". */
			return sprintf( esc_html__( 'put the %s back in their default order', 'trailbook-activity-log' ), $list );
		}
		if ( 'restore' === $how ) {
			if ( ! empty( $c['from'] ) ) {
				$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $c['from'] . ' UTC' ) );
				/* translators: 1: list name, e.g. "pages". 2: date and time. */
				return sprintf( esc_html__( 'put the %1$s back in the order they had before %2$s', 'trailbook-activity-log' ), $list, esc_html( $when ) );
			}
			/* translators: %s: list name, e.g. "pages". */
			return sprintf( esc_html__( 'put an earlier order of the %s back', 'trailbook-activity-log' ), $list );
		}
		if ( 'undo' === $how ) {
			/* translators: %s: list name, e.g. "pages". */
			return sprintf( esc_html__( 'undid a change to the order of the %s', 'trailbook-activity-log' ), $list );
		}
		if ( $count > 1 ) {
			/* translators: 1: list name, e.g. "pages". 2: number of times. */
			return sprintf( esc_html( _n( 'changed the order of the %1$s (%2$s time)', 'changed the order of the %1$s (%2$s times)', $count, 'trailbook-activity-log' ) ), $list, esc_html( number_format_i18n( $count ) ) );
		}
		/* translators: %s: list name, e.g. "pages". */
		return sprintf( esc_html__( 'changed the order of the %s', 'trailbook-activity-log' ), $list );
	}

	/** Reorders belong with content in the "What" filter. */
	public static function type_groups( array $groups ): array {
		if ( isset( $groups['content'][1] ) && is_array( $groups['content'][1] ) ) {
			$groups['content'][1][] = self::TYPE;
		}
		return $groups;
	}

	/** Listed on the Quiet Plugins home, only when PeckOrder is really there. */
	public static function together( array $items ): array {
		if ( defined( 'PECKORDER_VERSION' ) ) {
			$items['trailbook-peckorder'] = array(
				'title'    => __( 'Every order change, undoable', 'trailbook-activity-log' ),
				'text'     => __( 'When someone changes the order of pages, posts or categories in PeckOrder, TrailBook writes it down, and you can put the old order back from the log.', 'trailbook-activity-log' ),
				'products' => array( 'peckorder', 'trailbook' ),
				'lead'     => 'trailbook',
			);
		}
		return $items;
	}

	/** "Pages" -> "pages", but keep languages where nouns are capitalised. */
	private static function lower( string $label ): string {
		return str_starts_with( get_user_locale(), 'de' ) ? $label : mb_strtolower( $label );
	}
}
