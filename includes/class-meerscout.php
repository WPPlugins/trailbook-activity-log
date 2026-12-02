<?php
/**
 * Search-field glue: when a page's search title, description or "hide from
 * search" changes in MeerScout (or any Quiet Plugin that sends "seo_changed"),
 * the log says so in plain words: "hid About us from search results".
 *
 * It also answers MeerScout's question "who hid this page from search?", so the
 * hint in the editor can say who did it and when.
 *
 * Nothing runs unless such a plugin is active: the signals are simply never sent.
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class MeerScout {

	const TYPE = 'seo';

	/** Fields we describe; anything else in a signal is ignored. */
	const FIELDS = array( 'title', 'description', 'noindex', 'canonical', 'og_title', 'og_description', 'og_image' );

	public static function init(): void {
		// Hook names, not Together::on(): the core boots later than this runs.
		add_action( 'quiet_plugins_signal_seo_changed', array( __CLASS__, 'changed' ) );
		add_action( 'quiet_plugins_signal_seo_imported', array( __CLASS__, 'imported' ) );
		add_filter( 'quiet_plugins_ask_seo_hidden_by', array( __CLASS__, 'hidden_by' ), 10, 2 );
		add_filter( 'trailbook_sentence', array( __CLASS__, 'sentence' ), 10, 3 );
		add_filter( 'trailbook_type_groups', array( __CLASS__, 'type_groups' ) );
		add_filter( 'quiet_plugins_together', array( __CLASS__, 'together' ) );
	}

	/**
	 * Signal "seo_changed".
	 *
	 * @param array $d product, kind ('post'|'term'), id, name, subtype, fields (field => [ from, to ]).
	 */
	public static function changed( $d ): void {
		$d    = (array) $d;
		$kind = 'term' === ( $d['kind'] ?? '' ) ? 'term' : 'post';
		$id   = (int) ( $d['id'] ?? 0 );
		$sub  = sanitize_key( (string) ( $d['subtype'] ?? '' ) );
		if ( ! $id || ( 'post' === $kind && ! Events::tracks_post_type( $sub ) ) ) {
			return;
		}
		$fields = self::clean_fields( (array) ( $d['fields'] ?? array() ) );
		if ( ! $fields ) {
			return;
		}
		Logger::log(
			array(
				'action'         => 'seo_changed',
				'object_type'    => self::TYPE,
				'object_subtype' => $sub,
				'object_id'      => $id,
				'object_name'    => (string) ( $d['name'] ?? '' ),
				'context'        => array(
					'kind'    => $kind,
					'fields'  => $fields,
					'product' => sanitize_key( (string) ( $d['product'] ?? '' ) ),
				),
				// Typing a title in several saves is one change: fold it into one line.
				'group'          => 'seo:' . $kind . ':' . $id,
				'window'         => 15 * MINUTE_IN_SECONDS,
				'merge'          => array( __CLASS__, 'merge' ),
			)
		);
	}

	/** Short, plain values only: these rows are for reading, not a backup. */
	private static function clean_fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $field => $pair ) {
			if ( ! in_array( $field, self::FIELDS, true ) || ! is_array( $pair ) || 2 !== count( $pair ) ) {
				continue;
			}
			$pair = array_values( $pair );
			if ( 'noindex' === $field ) {
				$pair = array( (bool) $pair[0], (bool) $pair[1] );
			} else {
				$pair = array( mb_substr( wp_strip_all_tags( (string) $pair[0] ), 0, 200 ), mb_substr( wp_strip_all_tags( (string) $pair[1] ), 0, 200 ) );
			}
			if ( $pair[0] !== $pair[1] ) {
				$out[ $field ] = $pair;
			}
		}
		return $out;
	}

	/** Folded lines keep the earliest "from" and the latest "to" of each field. */
	public static function merge( array $old, array $new ): array {
		$fields = (array) ( $old['fields'] ?? array() );
		foreach ( (array) ( $new['fields'] ?? array() ) as $field => $pair ) {
			$fields[ $field ] = array( isset( $fields[ $field ] ) ? $fields[ $field ][0] : $pair[0], $pair[1] );
			if ( $fields[ $field ][0] === $fields[ $field ][1] ) {
				unset( $fields[ $field ] ); // Changed and changed back.
			}
		}
		return array_merge( $old, $new, array( 'fields' => $fields ) );
	}

	/** Signal "seo_imported": product, source, items, fields. */
	public static function imported( $d ): void {
		$d = (array) $d;
		if ( empty( $d['items'] ) ) {
			return;
		}
		Logger::log(
			array(
				'action'      => 'seo_imported',
				'object_type' => self::TYPE,
				'object_name' => sanitize_text_field( (string) ( $d['source'] ?? '' ) ),
				'context'     => array(
					'items'   => (int) $d['items'],
					'product' => sanitize_key( (string) ( $d['product'] ?? '' ) ),
				),
			)
		);
	}

	/** Escaped HTML, like every sentence. */
	public static function sentence( $html, $row, $c ) {
		$action = (string) ( $row->action ?? '' );
		if ( '' !== $html || ! in_array( $action, array( 'seo_changed', 'seo_imported' ), true ) ) {
			return $html;
		}
		$name = '<strong>' . esc_html( (string) $row->object_name ) . '</strong>';
		if ( 'seo_imported' === $action ) {
			$n = (int) ( $c['items'] ?? 0 );
			/* translators: 1: number of pages, 2: plugin name, e.g. "Yoast SEO". */
			return sprintf( esc_html( _n( 'brought the search titles and descriptions of %1$s page over from %2$s', 'brought the search titles and descriptions of %1$s pages over from %2$s', $n, 'trailbook-activity-log' ) ), esc_html( number_format_i18n( $n ) ), $name );
		}

		$fields = (array) ( $c['fields'] ?? array() );
		$parts  = array();
		$labels = array(
			'title'          => __( 'search title', 'trailbook-activity-log' ),
			'description'    => __( 'search description', 'trailbook-activity-log' ),
			'canonical'      => __( 'canonical address', 'trailbook-activity-log' ),
			'og_title'       => __( 'share details', 'trailbook-activity-log' ),
			'og_description' => __( 'share details', 'trailbook-activity-log' ),
			'og_image'       => __( 'share details', 'trailbook-activity-log' ),
		);
		foreach ( $labels as $field => $label ) {
			if ( isset( $fields[ $field ] ) ) {
				$parts[ $label ] = esc_html( $label );
			}
		}
		$hide = isset( $fields['noindex'] ) ? (bool) $fields['noindex'][1] : null;
		$what = $parts ? wp_sprintf_l( '%l', array_values( $parts ) ) : '';

		if ( true === $hide ) {
			return $what
				/* translators: 1: page title, 2: e.g. "search title and search description". */
				? sprintf( esc_html__( 'hid %1$s from search results and changed its %2$s', 'trailbook-activity-log' ), $name, $what )
				/* translators: %s: page title. */
				: sprintf( esc_html__( 'hid %s from search results', 'trailbook-activity-log' ), $name );
		}
		if ( false === $hide ) {
			return $what
				/* translators: 1: page title, 2: e.g. "search title". */
				? sprintf( esc_html__( 'let %1$s show in search results again and changed its %2$s', 'trailbook-activity-log' ), $name, $what )
				/* translators: %s: page title. */
				: sprintf( esc_html__( 'let %s show in search results again', 'trailbook-activity-log' ), $name );
		}
		/* translators: 1: e.g. "search title and search description", 2: page title. */
		return sprintf( esc_html__( 'changed the %1$s of %2$s', 'trailbook-activity-log' ), $what, $name );
	}

	/** Search changes belong with content in the "What" filter. */
	public static function type_groups( array $groups ): array {
		if ( isset( $groups['content'][1] ) && is_array( $groups['content'][1] ) ) {
			$groups['content'][1][] = self::TYPE;
		}
		return $groups;
	}

	/**
	 * Together question "seo_hidden_by". $about: kind ('post'|'term'), id.
	 * Only answers people who may read the log (a private log stays private).
	 */
	public static function hidden_by( $answers, $about ) {
		$answers = (array) $answers;
		$about   = (array) $about;
		$id      = (int) ( $about['id'] ?? 0 );
		$kind    = 'term' === ( $about['kind'] ?? '' ) ? 'term' : 'post';
		if ( ! $id || ! current_user_can( Settings::VIEW_CAP ) ) {
			return $answers;
		}
		foreach ( DB::seo_rows( self::TYPE, $id ) as $row ) {
			$c = json_decode( (string) $row->context, true ) ?: array();
			if ( ( $c['kind'] ?? 'post' ) !== $kind || ! isset( $c['fields']['noindex'] ) ) {
				continue;
			}
			if ( true !== (bool) $c['fields']['noindex'][1] ) {
				break; // The latest change showed it again: nobody "hid" it since.
			}
			$answers[] = array(
				'product' => 'trailbook',
				/* translators: 1: person, 2: date. */
				'text'    => sprintf( esc_html__( '%1$s hid this page from search results on %2$s.', 'trailbook-activity-log' ), '<strong>' . esc_html( Describer::actor( $row ) ) . '</strong>', esc_html( wp_date( get_option( 'date_format' ), strtotime( $row->updated_at . ' UTC' ) ) ) ),
				'actions' => array(
					array( __( 'See it in the activity log', 'trailbook-activity-log' ), Admin::url( array( 's' => (string) $row->object_name ) ) ),
				),
			);
			break;
		}
		return $answers;
	}

	/** Listed on the Quiet Plugins home, only when MeerScout is really there. */
	public static function together( array $items ): array {
		if ( defined( 'MEERSCOUT_VERSION' ) ) {
			$items['trailbook-meerscout'] = array(
				'title'    => __( 'Search changes in the log', 'trailbook-activity-log' ),
				'text'     => __( 'When someone hides a page from search or changes its search title or description in MeerScout, TrailBook writes it down.', 'trailbook-activity-log' ),
				'products' => array( 'meerscout', 'trailbook' ),
				'lead'     => 'trailbook',
			);
		}
		return $items;
	}
}
