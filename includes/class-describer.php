<?php
/**
 * Turns a row into a sentence a client can read:
 * "Anna updated the page About us". Everything returned here is escaped HTML.
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class Describer {

	/** Core options we watch (see option_labels() for the readable names). */
	const OPTION_KEYS = array( 'blogname', 'blogdescription', 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role', 'WPLANG', 'timezone_string', 'blog_public', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'permalink_structure', 'category_base', 'tag_base', 'default_comment_status', 'comment_moderation', 'comment_registration', 'wp_page_for_privacy_policy', 'trailbook_settings' );

	/** Readable labels for the core options we watch. */
	public static function option_labels(): array {
		return array(
			'blogname'                   => __( 'Site title', 'trailbook-activity-log' ),
			'blogdescription'            => __( 'Tagline', 'trailbook-activity-log' ),
			'siteurl'                    => __( 'WordPress address', 'trailbook-activity-log' ),
			'home'                       => __( 'Site address', 'trailbook-activity-log' ),
			'admin_email'                => __( 'Administration email', 'trailbook-activity-log' ),
			'users_can_register'         => __( 'Anyone can register', 'trailbook-activity-log' ),
			'default_role'               => __( 'New user default role', 'trailbook-activity-log' ),
			'WPLANG'                     => __( 'Site language', 'trailbook-activity-log' ),
			'timezone_string'            => __( 'Timezone', 'trailbook-activity-log' ),
			'blog_public'                => __( 'Search engine visibility', 'trailbook-activity-log' ),
			'show_on_front'              => __( 'Homepage displays', 'trailbook-activity-log' ),
			'page_on_front'              => __( 'Homepage', 'trailbook-activity-log' ),
			'page_for_posts'             => __( 'Posts page', 'trailbook-activity-log' ),
			'posts_per_page'             => __( 'Blog pages show at most', 'trailbook-activity-log' ),
			'permalink_structure'        => __( 'Permalink structure', 'trailbook-activity-log' ),
			'category_base'              => __( 'Category base', 'trailbook-activity-log' ),
			'tag_base'                   => __( 'Tag base', 'trailbook-activity-log' ),
			'default_comment_status'     => __( 'Allow comments on new posts', 'trailbook-activity-log' ),
			'comment_moderation'         => __( 'Comments must be manually approved', 'trailbook-activity-log' ),
			'comment_registration'       => __( 'Users must be logged in to comment', 'trailbook-activity-log' ),
			'wp_page_for_privacy_policy' => __( 'Privacy policy page', 'trailbook-activity-log' ),
			'trailbook_settings'         => __( 'TrailBook settings', 'trailbook-activity-log' ),
		);
	}

	public static function actor( object $row ): string {
		switch ( $row->actor ) {
			case 'cron':
				return __( 'WordPress (automatic)', 'trailbook-activity-log' );
			case 'cli':
				return __( 'WP-CLI', 'trailbook-activity-log' );
			case 'visitor':
				return __( 'A visitor', 'trailbook-activity-log' );
		}
		return '' !== $row->user_name ? $row->user_name : __( 'A deleted user', 'trailbook-activity-log' );
	}

	/**
	 * " (Svenska)" after a title on a multilingual site (Polylang, WPML), so two
	 * translations of the same page don't read like the same thing. The language
	 * is stored when the event is logged; older rows, and posts that got their
	 * language a moment after being created, are looked up now.
	 */
	private static function language_suffix( object $row, array $c ): string {
		if ( 'content' !== ( $row->object_type ?? '' ) || ! class_exists( 'QuietPlugins\\Languages' ) || ! \QuietPlugins\Languages::active() ) {
			return '';
		}
		$lang = (string) ( $c['lang'] ?? '' );
		if ( '' === $lang && ! empty( $row->object_id ) ) {
			$lang = \QuietPlugins\Languages::post_language( (int) $row->object_id );
		}
		return '' === $lang ? '' : ' (' . esc_html( \QuietPlugins\Languages::name( $lang ) ) . ')';
	}

	/** The sentence, without the actor (the actor is shown on its own). */
	public static function sentence( object $row ): string {
		$c     = json_decode( (string) $row->context, true ) ?: array();
		$label = (string) $row->object_name;
		if ( '' === $label && in_array( $row->object_type ?? '', array( 'user', 'login' ), true ) ) {
			$label = __( 'a removed user', 'trailbook-activity-log' ); // Erased on request (Tools > Erase Personal Data).
		}
		$name  = '<strong>' . esc_html( $label ) . '</strong>' . self::language_suffix( $row, $c );
		// Add-ons can hand us rows they built themselves, so don't trust every column to be there.
		$type  = esc_html( self::type_label( (string) ( $c['type_label'] ?? $row->object_subtype ?? '' ) ) );
		$from  = esc_html( (string) ( $c['from'] ?? '' ) );
		$to    = esc_html( (string) ( $c['to'] ?? '' ) );
		$count = (int) $row->count;

		switch ( $row->action ) {
			// Content.
			case 'created':
				$status = $c['status'] ?? '';
				if ( 'publish' === $status ) {
					/* translators: 1: post type, e.g. "page". 2: title. */
					return sprintf( esc_html__( 'created and published the %1$s %2$s', 'trailbook-activity-log' ), $type, $name );
				}
				if ( 'draft' === $status ) {
					/* translators: 1: post type. 2: title. */
					return sprintf( esc_html__( 'created a draft %1$s %2$s', 'trailbook-activity-log' ), $type, $name );
				}
				/* translators: 1: post type. 2: title. */
				return sprintf( esc_html__( 'created the %1$s %2$s', 'trailbook-activity-log' ), $type, $name );
			case 'updated':
				/* translators: 1: post type. 2: title. */
				return sprintf( esc_html__( 'updated the %1$s %2$s', 'trailbook-activity-log' ), $type, $name );
			case 'published':
				/* translators: 1: post type. 2: title. */
				return sprintf( esc_html__( 'published the %1$s %2$s', 'trailbook-activity-log' ), $type, $name );
			case 'scheduled':
				$date = ! empty( $c['date'] ) ? mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $c['date'] ) : '';
				/* translators: 1: post type. 2: title. 3: date. */
				return sprintf( esc_html__( 'scheduled the %1$s %2$s for %3$s', 'trailbook-activity-log' ), $type, $name, esc_html( $date ) );
			case 'unpublished':
				/* translators: 1: post type. 2: title. 3: new status, e.g. "Draft". */
				return sprintf( esc_html__( 'unpublished the %1$s %2$s (now %3$s)', 'trailbook-activity-log' ), $type, $name, esc_html( self::status_label( $c['status'] ?? '' ) ) );
			case 'status_changed':
				/* translators: 1: post type. 2: title. 3: old status. 4: new status. */
				return sprintf( esc_html__( 'changed the %1$s %2$s from %3$s to %4$s', 'trailbook-activity-log' ), $type, $name, esc_html( self::status_label( (string) ( $c['from'] ?? '' ) ) ), esc_html( self::status_label( (string) ( $c['to'] ?? '' ) ) ) );
			case 'trashed':
			case 'restored':
			case 'deleted':
				return self::list_sentence( $row->action, $count, $type, esc_html( self::type_label( $c['type_plural'] ?? $row->object_subtype ) ), $name, $c );

			// Media.
			case 'uploaded':
				if ( $count > 1 ) {
					/* translators: 1: number of files. 2: list of file names. */
					return sprintf( esc_html( _n( 'uploaded %1$s file: %2$s', 'uploaded %1$s files: %2$s', $count, 'trailbook-activity-log' ) ), number_format_i18n( $count ), self::names( $c, $count ) );
				}
				/* translators: %s: file name. */
				return sprintf( esc_html__( 'uploaded %s', 'trailbook-activity-log' ), $name );
			case 'media_deleted':
				if ( $count > 1 ) {
					/* translators: 1: number of files. 2: list of file names. */
					return sprintf( esc_html( _n( 'deleted %1$s file from the media library: %2$s', 'deleted %1$s files from the media library: %2$s', $count, 'trailbook-activity-log' ) ), number_format_i18n( $count ), self::names( $c, $count ) );
				}
				/* translators: %s: file name. */
				return sprintf( esc_html__( 'deleted %s from the media library', 'trailbook-activity-log' ), $name );

			// Menus.
			case 'menu_created':
				/* translators: %s: menu name. */
				return sprintf( esc_html__( 'created the menu %s', 'trailbook-activity-log' ), $name );
			case 'menu_updated':
				/* translators: %s: menu name. */
				return sprintf( esc_html__( 'updated the menu %s', 'trailbook-activity-log' ), $name );
			case 'menu_deleted':
				/* translators: %s: menu name. */
				return sprintf( esc_html__( 'deleted the menu %s', 'trailbook-activity-log' ), $name );

			// Plugins.
			case 'plugin_installed':
				/* translators: 1: plugin name. 2: version. */
				return sprintf( esc_html__( 'installed the plugin %1$s %2$s', 'trailbook-activity-log' ), $name, $to );
			case 'plugin_updated':
				if ( '' === $from ) {
					/* translators: 1: plugin name. 2: new version. */
					return sprintf( esc_html__( 'updated the plugin %1$s to %2$s', 'trailbook-activity-log' ), $name, $to );
				}
				/* translators: 1: plugin name. 2: old version. 3: new version. */
				return sprintf( esc_html__( 'updated the plugin %1$s from %2$s to %3$s', 'trailbook-activity-log' ), $name, $from, $to );
			case 'plugin_activated':
				/* translators: %s: plugin name. */
				return sprintf( esc_html__( 'activated the plugin %s', 'trailbook-activity-log' ), $name );
			case 'plugin_deactivated':
				/* translators: %s: plugin name. */
				return sprintf( esc_html__( 'deactivated the plugin %s', 'trailbook-activity-log' ), $name );
			case 'plugin_deleted':
				/* translators: %s: plugin name. */
				return sprintf( esc_html__( 'deleted the plugin %s', 'trailbook-activity-log' ), $name );

			// Themes and core.
			case 'theme_installed':
				/* translators: 1: theme name. 2: version. */
				return sprintf( esc_html__( 'installed the theme %1$s %2$s', 'trailbook-activity-log' ), $name, $to );
			case 'theme_updated':
				if ( '' === $from ) {
					/* translators: 1: theme name. 2: new version. */
					return sprintf( esc_html__( 'updated the theme %1$s to %2$s', 'trailbook-activity-log' ), $name, $to );
				}
				/* translators: 1: theme name. 2: old version. 3: new version. */
				return sprintf( esc_html__( 'updated the theme %1$s from %2$s to %3$s', 'trailbook-activity-log' ), $name, $from, $to );
			case 'theme_switched':
				if ( '' === $from ) {
					/* translators: %s: theme name. */
					return sprintf( esc_html__( 'switched the theme to %s', 'trailbook-activity-log' ), $name );
				}
				/* translators: 1: old theme. 2: new theme. */
				return sprintf( esc_html__( 'switched the theme from %1$s to %2$s', 'trailbook-activity-log' ), $from, $name );
			case 'theme_deleted':
				/* translators: %s: theme name. */
				return sprintf( esc_html__( 'deleted the theme %s', 'trailbook-activity-log' ), $name );
			case 'core_updated':
				/* translators: 1: old version. 2: new version. */
				return sprintf( esc_html__( 'updated WordPress from %1$s to %2$s', 'trailbook-activity-log' ), $from, $to );

			// Users.
			case 'user_created':
				if ( 'visitor' === $row->actor ) {
					/* translators: 1: user name. 2: role. */
					return sprintf( esc_html__( 'signed up as %1$s (%2$s)', 'trailbook-activity-log' ), $name, esc_html( (string) ( $c['role'] ?? '' ) ) );
				}
				/* translators: 1: user name. 2: role. */
				return sprintf( esc_html__( 'added the user %1$s as %2$s', 'trailbook-activity-log' ), $name, esc_html( (string) ( $c['role'] ?? '' ) ) );
			case 'user_role_changed':
				/* translators: 1: user name. 2: old role. 3: new role. */
				return sprintf( esc_html__( 'changed the role of %1$s from %2$s to %3$s', 'trailbook-activity-log' ), $name, $from, $to );
			case 'user_deleted':
				/* translators: %s: user name. */
				return sprintf( esc_html__( 'deleted the user %s', 'trailbook-activity-log' ), $name );
			case 'user_email_changed':
				if ( self::is_self( $row ) ) {
					return esc_html__( 'changed their email address', 'trailbook-activity-log' );
				}
				/* translators: %s: user name. */
				return sprintf( esc_html__( 'changed the email address of %s', 'trailbook-activity-log' ), $name );
			case 'user_password_changed':
				if ( self::is_self( $row ) ) {
					return esc_html__( 'changed their password', 'trailbook-activity-log' );
				}
				/* translators: %s: user name. */
				return sprintf( esc_html__( 'changed the password of %s', 'trailbook-activity-log' ), $name );
			case 'user_password_reset':
				return esc_html__( 'reset their password with a reset link', 'trailbook-activity-log' );
			case 'logged_in':
				if ( $count > 1 ) {
					/* translators: %s: number of times. */
					return sprintf( esc_html( _n( 'logged in (%s time)', 'logged in (%s times)', $count, 'trailbook-activity-log' ) ), number_format_i18n( $count ) );
				}
				return esc_html__( 'logged in', 'trailbook-activity-log' );

			// Settings.
			case 'settings_changed':
				return self::settings_sentence( $c );
		}

		// Events added by add-ons describe themselves. The filter must return escaped HTML.
		$custom = (string) apply_filters( 'trailbook_sentence', '', $row, $c );
		if ( '' !== $custom ) {
			return $custom;
		}
		/* translators: 1: action key. 2: object name. */
		return sprintf( esc_html__( '%1$s %2$s', 'trailbook-activity-log' ), esc_html( $row->action ), $name );
	}

	/** Link to WordPress's own revision compare screen, when we have one. */
	public static function compare_url( object $row ): string {
		if ( ! in_array( $row->action, array( 'updated', 'link_fixed' ), true ) ) {
			return '';
		}
		$c = json_decode( (string) $row->context, true ) ?: array();
		if ( ! empty( $c['no_compare'] ) || empty( $c['from_rev'] ) || empty( $c['to_rev'] ) || ! get_post( (int) $c['to_rev'] ) || ! current_user_can( 'edit_post', (int) $row->object_id ) ) {
			return '';
		}
		return add_query_arg(
			array(
				'from' => (int) $c['from_rev'],
				'to'   => (int) $c['to_rev'],
			),
			admin_url( 'revision.php' )
		);
	}

	/** Edit link for the object, if it still exists and the viewer may edit it. */
	public static function object_url( object $row ): string {
		$id = (int) $row->object_id;
		switch ( $row->object_type ) {
			case 'content':
				// Deleted posts are gone, and a grouped trash/restore row is about several posts.
				if ( 'deleted' === $row->action || ( (int) $row->count > 1 && in_array( $row->action, array( 'trashed', 'restored' ), true ) ) ) {
					return '';
				}
				return ( get_post( $id ) && current_user_can( 'edit_post', $id ) ) ? (string) get_edit_post_link( $id, 'raw' ) : '';
			case 'user':
				return ( 'user_deleted' !== $row->action && get_userdata( $id ) && current_user_can( 'edit_user', $id ) ) ? get_edit_user_link( $id ) : '';
			case 'menu':
				return ( 'menu_deleted' !== $row->action && current_user_can( 'edit_theme_options' ) && wp_get_nav_menu_object( $id ) ) ? admin_url( 'nav-menus.php?action=edit&menu=' . $id ) : '';
		}
		return '';
	}

	/** Lower-case "page", "post", but keep languages where nouns are capitalised. */
	private static function type_label( string $label ): string {
		return str_starts_with( get_user_locale(), 'de' ) ? $label : mb_strtolower( $label );
	}

	private static function status_label( string $status ): string {
		$obj = get_post_status_object( $status );
		return $obj ? (string) $obj->label : $status;
	}

	private static function is_self( object $row ): bool {
		return 'user' === $row->actor && (int) $row->user_id === (int) $row->object_id;
	}

	private static function names( array $c, int $count ): string {
		$names = array_map( 'esc_html', (array) ( $c['names'] ?? array() ) );
		$shown = implode( ', ', array_slice( $names, 0, 5 ) );
		$more  = $count - min( 5, count( $names ) );
		if ( $more > 0 ) {
			/* translators: 1: list of names. 2: how many more. */
			$shown = sprintf( esc_html__( '%1$s and %2$s more', 'trailbook-activity-log' ), $shown, number_format_i18n( $more ) );
		}
		return $shown;
	}

	private static function list_sentence( string $action, int $count, string $type, string $plural, string $name, array $c ): string {
		if ( $count > 1 ) {
			$names = self::names( $c, $count );
			$n     = number_format_i18n( $count );
			switch ( $action ) {
				case 'trashed':
					/* translators: 1: number. 2: post type, plural (e.g. "pages"). 3: list of titles. */
					return sprintf( esc_html__( 'moved %1$s %2$s to the trash: %3$s', 'trailbook-activity-log' ), $n, $plural, $names );
				case 'restored':
					/* translators: 1: number. 2: post type, plural. 3: list of titles. */
					return sprintf( esc_html__( 'restored %1$s %2$s from the trash: %3$s', 'trailbook-activity-log' ), $n, $plural, $names );
				default:
					/* translators: 1: number. 2: post type, plural. 3: list of titles. */
					return sprintf( esc_html__( 'permanently deleted %1$s %2$s: %3$s', 'trailbook-activity-log' ), $n, $plural, $names );
			}
		}
		switch ( $action ) {
			case 'trashed':
				/* translators: 1: post type. 2: title. */
				return sprintf( esc_html__( 'moved the %1$s %2$s to the trash', 'trailbook-activity-log' ), $type, $name );
			case 'restored':
				/* translators: 1: post type. 2: title. */
				return sprintf( esc_html__( 'restored the %1$s %2$s from the trash', 'trailbook-activity-log' ), $type, $name );
			default:
				/* translators: 1: post type. 2: title. */
				return sprintf( esc_html__( 'permanently deleted the %1$s %2$s', 'trailbook-activity-log' ), $type, $name );
		}
	}

	private static function settings_sentence( array $c ): string {
		$labels = self::option_labels();
		$parts  = array();
		foreach ( (array) ( $c['changes'] ?? array() ) as $key => $change ) {
			$label = '<strong>' . esc_html( $labels[ $key ] ?? (string) $key ) . '</strong>';
			if ( isset( $change['from'], $change['to'] ) ) {
				/* translators: 1: setting name. 2: old value. 3: new value. */
				$parts[] = sprintf( esc_html__( '%1$s from "%2$s" to "%3$s"', 'trailbook-activity-log' ), $label, esc_html( (string) $change['from'] ), esc_html( (string) $change['to'] ) );
			} else {
				$parts[] = $label;
			}
		}
		/* translators: %s: list of changed settings. */
		return sprintf( esc_html__( 'changed %s', 'trailbook-activity-log' ), implode( ', ', $parts ) );
	}
}
