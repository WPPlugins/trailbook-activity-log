<?php
/**
 * Link glue (LinkHound, or any Quiet Plugin that sends the same signals):
 *
 * - A link fix becomes one clear line: "fixed a broken link on Pricing", with the
 *   old and new address and "See what changed", instead of a plain "edited Pricing".
 * - When a link checker asks "why is this link broken?", the log answers who
 *   trashed, deleted or unpublished the page, or changed its address, and when.
 *
 * Nothing runs unless such a plugin is active: no signal, no question.
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class Links {

	/** Post ids being edited by a link fix right now: their plain "edited" line is skipped. */
	private static $fixing = array();

	public static function init(): void {
		// Hook names, not Together::on(): the core boots later than this runs.
		add_action( 'quiet_plugins_signal_link_fixing', array( __CLASS__, 'fixing' ) );
		add_action( 'quiet_plugins_signal_link_fixed', array( __CLASS__, 'fixed' ) );
		add_filter( 'quiet_plugins_ask_why_broken', array( __CLASS__, 'why_broken' ), 10, 2 );
		add_filter( 'trailbook_should_log', array( __CLASS__, 'skip_plain_edit' ), 10, 2 );
		add_filter( 'trailbook_sentence', array( __CLASS__, 'sentence' ), 10, 3 );
		add_filter( 'trailbook_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_filter( 'quiet_plugins_together', array( __CLASS__, 'together' ) );
	}

	/* ------------------------------------------------------------------
	 * Fixes
	 * ------------------------------------------------------------------ */

	public static function fixing( $d ): void {
		foreach ( (array) ( ( (array) $d )['posts'] ?? array() ) as $id ) {
			self::$fixing[ (int) $id ] = true;
		}
	}

	public static function skip_plain_edit( $ok, $event ) {
		if ( $ok && 'updated' === ( $event['action'] ?? '' ) && isset( self::$fixing[ (int) ( $event['object_id'] ?? 0 ) ] ) ) {
			return false;
		}
		return $ok;
	}

	/**
	 * Signal "link_fixed": product, url, new_url ('' = removed), how ('replace'|'unlink'),
	 * status (before the fix), posts (ids edited), other (fixes in menus, builders...).
	 */
	public static function fixed( $d ): void {
		$d     = (array) $d;
		$posts = array_values( array_filter( array_map( 'intval', (array) ( $d['posts'] ?? array() ) ) ) );
		self::$fixing = array();

		$how = 'unlink' === ( $d['how'] ?? '' ) ? 'unlink' : 'replace';
		if ( 'replace' === $how && 'redirect' === ( $d['status'] ?? '' ) ) {
			$how = 'update'; // "Update to final URL" on a redirected link isn't a repair.
		}
		$pair = array(
			'from' => (string) ( $d['url'] ?? '' ),
			'to'   => (string) ( $d['new_url'] ?? '' ),
		);

		$first   = $posts ? get_post( $posts[0] ) : null;
		$context = array(
			'how'     => $how,
			'product' => sanitize_key( (string) ( $d['product'] ?? '' ) ),
			'pairs'   => array( $pair ),
			'pages'   => count( $posts ),
			'other'   => (int) ( $d['other'] ?? 0 ),
		);
		if ( 1 === count( $posts ) ) {
			$revs = array_keys( wp_get_post_revisions( $posts[0], array( 'posts_per_page' => 2 ) ) );
			if ( count( $revs ) === 2 ) {
				$context['to_rev']   = (int) $revs[0];
				$context['from_rev'] = (int) $revs[1];
			}
		}
		$title = $first ? trim( wp_strip_all_tags( $first->post_title ) ) : '';

		Logger::log(
			array(
				'action'         => 'link_fixed',
				'object_type'    => 'content',
				'object_subtype' => $first ? $first->post_type : '',
				'object_id'      => $first ? (int) $first->ID : 0,
				'object_name'    => $first ? ( '' !== $title ? $title : sprintf( '#%d', $first->ID ) ) : '',
				'context'        => $context,
				// Fixing five links on one page is one sitting: one line, "fixed 5 broken links on Pricing".
				'group'          => 'link_fixed:' . $how . ':' . implode( ',', $posts ),
				'window'         => 15 * MINUTE_IN_SECONDS,
				'merge'          => array( __CLASS__, 'merge' ),
			)
		);
	}

	public static function merge( array $old, array $new ): array {
		$merged          = array_merge( $old, $new );
		$merged['pairs'] = array_slice( array_merge( (array) ( $old['pairs'] ?? array() ), (array) ( $new['pairs'] ?? array() ) ), 0, 20 );
		if ( ! empty( $old['from_rev'] ) ) {
			$merged['from_rev'] = $old['from_rev']; // Compare from before the first fix.
		}
		return $merged;
	}

	/** Escaped HTML, like every sentence. */
	public static function sentence( $html, $row, $c ) {
		if ( '' !== $html || 'link_fixed' !== ( $row->action ?? '' ) ) {
			return $html;
		}
		$n     = max( 1, (int) ( $row->count ?? 1 ) );
		$pages = (int) ( $c['pages'] ?? 0 );
		$where = $pages > 1
			/* translators: %s: number of pages. */
			? esc_html( sprintf( _n( '%s page', '%s pages', $pages, 'trailbook-activity-log' ), number_format_i18n( $pages ) ) )
			: '<strong>' . esc_html( (string) $row->object_name ) . '</strong>';

		$how = (string) ( $c['how'] ?? 'replace' );
		if ( 1 === $n ) {
			if ( ! $pages ) {
				return esc_html__( 'fixed a broken link in a menu or page builder content', 'trailbook-activity-log' );
			}
			if ( 'unlink' === $how ) {
				/* translators: %s: page title or "3 pages". */
				return sprintf( esc_html__( 'removed a broken link from %s', 'trailbook-activity-log' ), $where );
			}
			if ( 'update' === $how ) {
				/* translators: %s: page title or "3 pages". */
				return sprintf( esc_html__( 'updated a forwarded link on %s to its new address', 'trailbook-activity-log' ), $where );
			}
			/* translators: %s: page title or "3 pages". */
			return sprintf( esc_html__( 'fixed a broken link on %s', 'trailbook-activity-log' ), $where );
		}
		if ( ! $pages ) {
			/* translators: %s: number of links. */
			return esc_html( sprintf( _n( 'fixed %s broken link in menus or page builder content', 'fixed %s broken links in menus or page builder content', $n, 'trailbook-activity-log' ), number_format_i18n( $n ) ) );
		}
		switch ( $how ) {
			case 'unlink':
				/* translators: 1: number of links. 2: page title or "3 pages". */
				$text = _n( 'removed %1$s broken link from %2$s', 'removed %1$s broken links from %2$s', $n, 'trailbook-activity-log' );
				break;
			case 'update':
				/* translators: 1: number of links. 2: page title or "3 pages". */
				$text = _n( 'updated %1$s forwarded link on %2$s to its new address', 'updated %1$s forwarded links on %2$s to their new addresses', $n, 'trailbook-activity-log' );
				break;
			default:
				/* translators: 1: number of links. 2: page title or "3 pages". */
				$text = _n( 'fixed %1$s broken link on %2$s', 'fixed %1$s broken links on %2$s', $n, 'trailbook-activity-log' );
		}
		return sprintf( esc_html( $text ), esc_html( number_format_i18n( $n ) ), $where );
	}

	/** "/old-page -> /new-page" under the line (the first pair; the rest are in "See what changed"). */
	public static function row_meta( array $meta, $row ): array {
		if ( 'link_fixed' !== ( $row->action ?? '' ) || ! class_exists( 'QuietPlugins\\Together' ) ) {
			return $meta;
		}
		$c    = json_decode( (string) $row->context, true ) ?: array();
		$pair = ( (array) ( $c['pairs'] ?? array() ) )[0] ?? null;
		if ( ! $pair ) {
			return $meta;
		}
		$from = esc_html( \QuietPlugins\Together::short_url( (string) $pair['from'] ) );
		$to   = '' !== (string) $pair['to'] ? esc_html( \QuietPlugins\Together::short_url( (string) $pair['to'] ) ) : esc_html__( 'link removed', 'trailbook-activity-log' );
		array_unshift( $meta, $from . ' &rarr; ' . $to );
		return $meta;
	}

	/* ------------------------------------------------------------------
	 * "Why is this link broken?"
	 * ------------------------------------------------------------------ */

	/**
	 * Together question "why_broken". $about: url, slug, post_id, post_type.
	 * Only answers people who may read the log (a private log stays private).
	 */
	public static function why_broken( $answers, $about ) {
		$answers = (array) $answers;
		$about   = (array) $about;
		if ( ! current_user_can( Settings::VIEW_CAP ) ) {
			return $answers;
		}
		$slug    = (string) ( $about['slug'] ?? '' );
		$post_id = (int) ( $about['post_id'] ?? 0 );
		$row     = DB::find_content_event( $post_id, $slug );
		if ( ! $row ) {
			return $answers;
		}
		$c     = json_decode( (string) $row->context, true ) ?: array();
		$who   = esc_html( Describer::actor( $row ) );
		$what  = self::page_name( $row, $c, $post_id, $slug );
		$when  = esc_html( wp_date( get_option( 'date_format' ), strtotime( $row->updated_at . ' UTC' ) ) );

		switch ( $row->action ) {
			case 'trashed':
				/* translators: 1: person. 2: page title. 3: date. */
				$text = sprintf( esc_html__( '%1$s moved %2$s to the trash on %3$s.', 'trailbook-activity-log' ), $who, $what, $when );
				break;
			case 'deleted':
				/* translators: 1: person. 2: page title. 3: date. */
				$text = sprintf( esc_html__( '%1$s deleted %2$s for good on %3$s.', 'trailbook-activity-log' ), $who, $what, $when );
				break;
			case 'updated':
				/* translators: 1: person. 2: page title. 3: date. 4: the new address. */
				$text = sprintf( esc_html__( '%1$s changed the address of %2$s on %3$s. It\'s now %4$s.', 'trailbook-activity-log' ), $who, $what, $when, '<strong>/' . esc_html( (string) ( $c['slug'] ?? '' ) ) . '/</strong>' );
				break;
			default:
				/* translators: 1: person. 2: page title. 3: date. */
				$text = sprintf( esc_html__( '%1$s unpublished %2$s on %3$s.', 'trailbook-activity-log' ), $who, $what, $when );
		}

		$answers[] = array(
			'product' => 'trailbook',
			'text'    => $text,
			'actions' => array(
				array(
					__( 'See it in the activity log', 'trailbook-activity-log' ),
					Admin::url(
						array(
							's' => wp_strip_all_tags( $what ),
						)
					),
				),
			),
		);
		return $answers;
	}

	/** The page's name for the sentence: the one this row is about, even on a grouped "trashed 4 pages" row. */
	private static function page_name( object $row, array $c, int $post_id, string $slug ): string {
		$i     = false;
		$ids   = (array) ( $c['ids'] ?? array() );
		$slugs = (array) ( $c['slugs'] ?? array() );
		if ( $post_id ) {
			$i = array_search( $post_id, array_map( 'intval', $ids ), true );
		}
		if ( false === $i && '' !== $slug ) {
			$i = array_search( $slug, $slugs, true );
		}
		// titles line up with ids and slugs (names is only the first ten, for the sentence).
		$names = (array) ( $c['titles'] ?? ( $c['names'] ?? array() ) );
		$name  = false !== $i && isset( $names[ $i ] ) ? (string) $names[ $i ] : (string) $row->object_name;
		return '<strong>' . esc_html( $name ) . '</strong>';
	}

	/** Listed on the Quiet Plugins home, only when a plugin that sends link signals is there. */
	public static function together( array $items ): array {
		if ( defined( 'LINKHOUND_VERSION' ) ) {
			$items['trailbook-linkhound-fixes'] = array(
				'title'    => __( 'Link fixes in the log', 'trailbook-activity-log' ),
				'text'     => __( 'When a broken link is fixed in LinkHound, TrailBook writes down where, from what to what, with a link to the changes.', 'trailbook-activity-log' ),
				'products' => array( 'linkhound', 'trailbook' ),
				'lead'     => 'trailbook',
			);
			$items['trailbook-linkhound-why'] = array(
				'title'    => __( 'Why a link broke', 'trailbook-activity-log' ),
				'text'     => __( 'When a link to your own site breaks, LinkHound shows who trashed, unpublished or moved that page, and when, from TrailBook.', 'trailbook-activity-log' ),
				'products' => array( 'linkhound', 'trailbook' ),
				'lead'     => 'trailbook',
			);
		}
		return $items;
	}
}
