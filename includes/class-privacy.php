<?php
/**
 * WordPress's own privacy tools (Tools > Export Personal Data / Erase Personal Data)
 * know about the log: an export lists the lines a person appears in, an erase takes
 * their name and IP address out of those lines. The lines themselves stay, because
 * they describe what happened to the site, not the person.
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class Privacy {

	const PER_PAGE = 200;

	public static function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	public static function register_exporter( array $exporters ): array {
		$exporters['trailbook-activity-log'] = array(
			'exporter_friendly_name' => __( 'TrailBook activity log', 'trailbook-activity-log' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( array $erasers ): array {
		$erasers['trailbook-activity-log'] = array(
			'eraser_friendly_name' => __( 'TrailBook activity log', 'trailbook-activity-log' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/** One page of the export. WordPress calls this again with the next page until done is true. */
	public static function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$page = max( 1, (int) $page );
		$rows = DB::rows_for_user( (int) $user->ID, self::PER_PAGE, $page );
		$data = array();
		foreach ( $rows as $row ) {
			$item = array(
				array(
					'name'  => __( 'Date', 'trailbook-activity-log' ),
					'value' => wp_date( 'Y-m-d H:i', strtotime( $row->updated_at . ' UTC' ) ),
				),
				array(
					'name'  => __( 'What happened', 'trailbook-activity-log' ),
					'value' => html_entity_decode( wp_strip_all_tags( Describer::actor( $row ) . ' ' . Describer::sentence( $row ) ), ENT_QUOTES ),
				),
			);
			if ( '' !== (string) $row->ip ) {
				$item[] = array(
					'name'  => __( 'IP address', 'trailbook-activity-log' ),
					'value' => (string) $row->ip,
				);
			}
			$data[] = array(
				'group_id'    => 'trailbook-activity-log',
				'group_label' => __( 'Activity log', 'trailbook-activity-log' ),
				'item_id'     => 'trailbook-' . (int) $row->id,
				'data'        => $item,
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/** Takes the person's name and IP address out of every line, in one go. */
	public static function erase( $email, $page = 1 ): array {
		$user    = get_user_by( 'email', (string) $email );
		$removed = $user ? DB::anonymize_user( (int) $user->ID ) : 0;
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
