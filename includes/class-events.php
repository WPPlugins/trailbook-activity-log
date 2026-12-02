<?php
/**
 * The events we listen for. Deliberately a short list: the things a site
 * owner or a client actually asks about ("who changed this page?", "when was
 * that plugin updated?"). No page views, no option-by-option noise.
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class Events {

	/** Post types that are never interesting on their own. */
	const SKIP_POST_TYPES = array( 'revision', 'attachment', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_font_face', 'wp_font_family', 'shop_order', 'shop_order_refund', 'shop_order_placehold' );

	/** Site editor types are hidden from the menu but very much worth logging. */
	const SITE_EDITOR_TYPES = array( 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_block' );

	private static array $old_versions  = array();
	private static array $pending_names = array();

	public static function init(): void {
		// Content.
		add_action( 'transition_post_status', array( __CLASS__, 'post_status' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( __CLASS__, 'post_saved' ), 20, 4 );
		add_action( 'before_delete_post', array( __CLASS__, 'post_deleted' ), 10, 2 );

		// Media.
		add_action( 'add_attachment', array( __CLASS__, 'media_added' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'media_deleted' ), 10, 2 );

		// Menus.
		add_action( 'wp_create_nav_menu', array( __CLASS__, 'menu_created' ), 10, 2 );
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'menu_updated' ), 10, 1 );
		add_action( 'pre_delete_term', array( __CLASS__, 'menu_deleted' ), 10, 2 );

		// Plugins, themes, core.
		add_filter( 'upgrader_pre_install', array( __CLASS__, 'remember_version' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'upgraded' ), 10, 2 );
		add_action( 'activated_plugin', array( __CLASS__, 'plugin_activated' ), 10, 2 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'plugin_deactivated' ), 10, 2 );
		add_action( 'delete_plugin', array( __CLASS__, 'remember_plugin_name' ) );
		add_action( 'deleted_plugin', array( __CLASS__, 'plugin_deleted' ), 10, 2 );
		add_action( 'switch_theme', array( __CLASS__, 'theme_switched' ), 10, 3 );
		add_action( 'delete_theme', array( __CLASS__, 'remember_theme_name' ) );
		add_action( 'deleted_theme', array( __CLASS__, 'theme_deleted' ), 10, 2 );

		// Users.
		add_action( 'user_register', array( __CLASS__, 'user_created' ), 10, 1 );
		add_action( 'set_user_role', array( __CLASS__, 'user_role_changed' ), 10, 3 );
		add_action( 'delete_user', array( __CLASS__, 'user_deleted' ), 10, 1 );
		add_action( 'profile_update', array( __CLASS__, 'user_updated' ), 10, 2 );
		add_action( 'after_password_reset', array( __CLASS__, 'password_reset' ), 10, 1 );
		add_action( 'wp_login', array( __CLASS__, 'logged_in' ), 10, 2 );

		// Settings.
		add_action( 'updated_option', array( __CLASS__, 'option_updated' ), 10, 3 );
	}

	/* ------------------------------------------------------------------
	 * Content
	 * ------------------------------------------------------------------ */

	public static function tracks_post_type( string $type ): bool {
		if ( in_array( $type, self::SKIP_POST_TYPES, true ) ) {
			$ok = false;
		} elseif ( in_array( $type, self::SITE_EDITOR_TYPES, true ) ) {
			$ok = true;
		} else {
			$obj = get_post_type_object( $type );
			$ok  = $obj && $obj->show_ui;
		}
		return (bool) apply_filters( 'trailbook_track_post_type', $ok, $type );
	}

	private static function skip_post( \WP_Post $post ): bool {
		return ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			|| wp_is_post_revision( $post )
			|| ! self::tracks_post_type( $post->post_type );
	}

	private static function post_base( \WP_Post $post ): array {
		$obj   = get_post_type_object( $post->post_type );
		$title = trim( wp_strip_all_tags( $post->post_title ) );
		$base  = array(
			'object_type'    => 'content',
			'object_subtype' => $post->post_type,
			'object_id'      => (int) $post->ID,
			'object_name'    => '' !== $title ? $title : sprintf( '#%d', $post->ID ),
			'context'        => array(
				'type_label'  => $obj ? $obj->labels->singular_name : $post->post_type,
				'type_plural' => $obj ? $obj->labels->name : $post->post_type,
				// The address name, so other Quiet Plugins can ask "what happened to /old-pricing/?".
				'slug'        => self::slug( $post ),
			),
		);
		// Multilingual sites: "Om oss" and "About us" are different pages, so say which language.
		if ( class_exists( 'QuietPlugins\\Languages' ) && \QuietPlugins\Languages::active() ) {
			$lang = \QuietPlugins\Languages::post_language( (int) $post->ID );
			if ( '' !== $lang ) {
				$base['context']['lang'] = $lang;
			}
		}
		return $base;
	}

	/**
	 * The slug without WordPress's "__trashed" suffix. When another page with the same
	 * address is already in the trash, WordPress adds a number too ("about__trashed-2").
	 */
	private static function slug( \WP_Post $post ): string {
		$slug = (string) $post->post_name;
		if ( preg_match( '/^(.*)__trashed(-\d+)?$/', $slug, $m ) ) {
			$want = (string) get_post_meta( $post->ID, '_wp_desired_post_slug', true );
			$slug = '' !== $want ? $want : $m[1];
		}
		return $slug;
	}

	/** Created, published, scheduled, unpublished, trashed, restored. */
	public static function post_status( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || $new_status === $old_status || self::skip_post( $post ) ) {
			return;
		}
		if ( in_array( $new_status, array( 'auto-draft', 'inherit' ), true ) ) {
			return;
		}

		$event = self::post_base( $post );

		if ( in_array( $old_status, array( 'new', 'auto-draft' ), true ) ) {
			$event['action']            = 'created';
			$event['context']['status'] = $new_status;
		} elseif ( 'trash' === $new_status ) {
			$event = self::grouped_list( $event, 'trashed' );
		} elseif ( 'trash' === $old_status ) {
			$event = self::grouped_list( $event, 'restored' );
		} elseif ( 'publish' === $new_status ) {
			$event['action'] = 'published';
		} elseif ( 'future' === $new_status ) {
			$event['action']          = 'scheduled';
			$event['context']['date'] = $post->post_date;
		} elseif ( 'publish' === $old_status ) {
			$event['action']            = 'unpublished';
			$event['context']['status'] = $new_status;
		} else {
			$event['action']          = 'status_changed';
			$event['context']['from'] = $old_status;
			$event['context']['to']   = $new_status;
		}

		Logger::log( $event );
	}

	/**
	 * Content edits. Runs after the revision for this save exists, so we can
	 * link straight to WordPress's own "compare revisions" screen.
	 */
	public static function post_saved( $post_id, $post, $update, $post_before ): void {
		if ( ! $update || ! $post instanceof \WP_Post || ! $post_before instanceof \WP_Post || self::skip_post( $post ) ) {
			return;
		}
		if ( 'auto-draft' === $post->post_status || $post->post_status !== $post_before->post_status ) {
			return; // Status changes were logged by post_status().
		}

		$fields = array();
		foreach ( array(
			'post_title'   => 'title',
			'post_content' => 'content',
			'post_excerpt' => 'excerpt',
			'post_name'    => 'slug',
			'post_parent'  => 'parent',
		) as $field => $label ) {
			if ( (string) $post->$field !== (string) $post_before->$field ) {
				$fields[] = $label;
			}
		}
		if ( ! $fields ) {
			return; // Meta-box second save, or nothing a person would call a change.
		}

		$event                      = self::post_base( $post );
		$event['action']            = 'updated';
		$event['context']['fields'] = $fields;
		if ( in_array( 'slug', $fields, true ) ) {
			$event['context']['old_slug'] = (string) $post_before->post_name;
		}

		$revs = array_keys( wp_get_post_revisions( $post_id, array( 'posts_per_page' => 2 ) ) );
		if ( count( $revs ) === 2 ) {
			$event['context']['to_rev']   = (int) $revs[0];
			$event['context']['from_rev'] = (int) $revs[1];
		}

		$event['group'] = 'updated:' . $post_id;
		$event['merge'] = static function ( array $old, array $new ): array {
			$merged           = array_merge( $old, $new );
			$merged['fields'] = array_values( array_unique( array_merge( $old['fields'] ?? array(), $new['fields'] ?? array() ) ) );
			if ( ! empty( $old['old_slug'] ) ) {
				$merged['old_slug'] = $old['old_slug']; // The address before the first save in the group.
			}
			if ( ! empty( $old['from_rev'] ) ) {
				$merged['from_rev'] = $old['from_rev']; // Compare from before the first edit in the group.
			} else {
				// The first edit had no revision to start from (post created by code), so a
				// compare link would only show part of the changes. Better none than a half truth.
				$merged['no_compare'] = true;
			}
			return $merged;
		};

		Logger::log( $event );
	}

	public static function post_deleted( $post_id, $post = null ): void {
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post || 'auto-draft' === $post->post_status || self::skip_post( $post ) ) {
			return;
		}
		Logger::log( self::grouped_list( self::post_base( $post ), 'deleted' ) );
	}

	/** Bulk actions (emptying the trash) become one row: "deleted 12 pages". */
	private static function grouped_list( array $event, string $action ): array {
		$event['action']           = $action;
		$event['group']            = $action . ':' . $event['object_subtype'];
		$event['window']           = 5 * MINUTE_IN_SECONDS;
		$event['context']['names'] = array( $event['object_name'] );
		$event['context']['ids']   = array( (int) $event['object_id'] );
		$event['context']['titles'] = array( $event['object_name'] ); // Same order as ids and slugs.
		$event['context']['slugs'] = array( (string) ( $event['context']['slug'] ?? '' ) );
		$event['merge']            = array( __CLASS__, 'merge_names' );
		return $event;
	}

	public static function merge_names( array $old, array $new ): array {
		$merged          = array_merge( $old, $new );
		$merged['names'] = array_slice( array_merge( $old['names'] ?? array(), $new['names'] ?? array() ), 0, 10 );
		// Ids and slugs keep more than the 10 names shown, so "who trashed /old-pricing/?" still finds it.
		// The NEWEST 200 are kept: the page someone asks about is usually the one just removed.
		foreach ( array( 'ids', 'slugs', 'titles' ) as $k ) {
			if ( isset( $old[ $k ] ) || isset( $new[ $k ] ) ) {
				$merged[ $k ] = array_slice( array_merge( (array) ( $old[ $k ] ?? array() ), (array) ( $new[ $k ] ?? array() ) ), -200 );
			}
		}
		return $merged;
	}

	/* ------------------------------------------------------------------
	 * Media
	 * ------------------------------------------------------------------ */

	public static function media_added( $post_id ): void {
		self::media_event( (int) $post_id, 'uploaded' );
	}

	public static function media_deleted( $post_id, $post = null ): void {
		self::media_event( (int) $post_id, 'media_deleted' );
	}

	private static function media_event( int $post_id, string $action ): void {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$file = basename( (string) get_attached_file( $post_id ) );
		$name = '' !== $file ? $file : $post->post_title;

		Logger::log(
			array(
				'action'      => $action,
				'object_type' => 'media',
				'object_id'   => $post_id,
				'object_name' => $name,
				'context'     => array( 'names' => array( $name ) ),
				'group'       => $action,
				'window'      => 10 * MINUTE_IN_SECONDS,
				'merge'       => array( __CLASS__, 'merge_names' ),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Menus
	 * ------------------------------------------------------------------ */

	public static function menu_created( $term_id, $data = array() ): void {
		$menu = wp_get_nav_menu_object( $term_id );
		Logger::log(
			array(
				'action'      => 'menu_created',
				'object_type' => 'menu',
				'object_id'   => (int) $term_id,
				'object_name' => $menu ? $menu->name : (string) ( $data['menu-name'] ?? '' ),
				// Saving a brand new menu also fires an update right after; fold it in.
				'group'       => 'menu:' . (int) $term_id,
				'window'      => 10 * MINUTE_IN_SECONDS,
			)
		);
	}

	public static function menu_updated( $menu_id ): void {
		$menu = wp_get_nav_menu_object( $menu_id );
		if ( ! $menu ) {
			return;
		}
		Logger::log(
			array(
				'action'      => 'menu_updated',
				'object_type' => 'menu',
				'object_id'   => (int) $menu_id,
				'object_name' => $menu->name,
				'group'       => 'menu:' . (int) $menu_id,
				'window'      => 10 * MINUTE_IN_SECONDS,
				'merge'       => static fn( array $old, array $new ): array => $old,
			)
		);
	}

	public static function menu_deleted( $term_id, $taxonomy ): void {
		if ( 'nav_menu' !== $taxonomy ) {
			return;
		}
		$menu = wp_get_nav_menu_object( $term_id );
		Logger::log(
			array(
				'action'      => 'menu_deleted',
				'object_type' => 'menu',
				'object_id'   => (int) $term_id,
				'object_name' => $menu ? $menu->name : '',
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Plugins, themes, core
	 * ------------------------------------------------------------------ */

	/** Before an update overwrites the files, note the version we're coming from. */
	public static function remember_version( $response, $hook_extra ) {
		if ( ! empty( $hook_extra['plugin'] ) ) {
			$data = self::plugin_data( (string) $hook_extra['plugin'] );
			self::$old_versions[ 'plugin:' . $hook_extra['plugin'] ] = $data['Version'] ?? '';
		} elseif ( ! empty( $hook_extra['theme'] ) ) {
			$data = self::theme_data( (string) $hook_extra['theme'] );
			self::$old_versions[ 'theme:' . $hook_extra['theme'] ] = $data['Version'] ?? '';
		}
		return $response;
	}

	public static function upgraded( $upgrader, $options ): void {
		$type   = $options['type'] ?? '';
		$action = $options['action'] ?? '';

		if ( 'plugin' === $type && 'install' === $action ) {
			$file = method_exists( $upgrader, 'plugin_info' ) ? (string) $upgrader->plugin_info() : '';
			$data = $file ? self::plugin_data( $file ) : array();
			if ( ! empty( $data['Name'] ) ) {
				self::log_extension( 'plugin_installed', 'plugin', $file, $data['Name'], array( 'to' => $data['Version'] ) );
			}
		} elseif ( 'plugin' === $type && 'update' === $action ) {
			$files = (array) ( $options['plugins'] ?? ( isset( $options['plugin'] ) ? array( $options['plugin'] ) : array() ) );
			foreach ( $files as $file ) {
				$data = self::plugin_data( (string) $file );
				$from = self::$old_versions[ 'plugin:' . $file ] ?? '';
				if ( empty( $data['Name'] ) || ( '' !== $from && $from === $data['Version'] ) ) {
					continue; // Failed or no-op update.
				}
				self::log_extension( 'plugin_updated', 'plugin', (string) $file, $data['Name'], array( 'from' => $from, 'to' => $data['Version'] ) );
			}
		} elseif ( 'theme' === $type && 'install' === $action ) {
			$theme = method_exists( $upgrader, 'theme_info' ) ? $upgrader->theme_info() : null;
			if ( $theme instanceof \WP_Theme ) {
				self::log_extension( 'theme_installed', 'theme', $theme->get_stylesheet(), (string) $theme->get( 'Name' ), array( 'to' => (string) $theme->get( 'Version' ) ) );
			}
		} elseif ( 'theme' === $type && 'update' === $action ) {
			$themes = (array) ( $options['themes'] ?? ( isset( $options['theme'] ) ? array( $options['theme'] ) : array() ) );
			foreach ( $themes as $stylesheet ) {
				$data = self::theme_data( (string) $stylesheet );
				$from = self::$old_versions[ 'theme:' . $stylesheet ] ?? '';
				if ( empty( $data['Name'] ) || ( '' !== $from && $from === $data['Version'] ) ) {
					continue;
				}
				self::log_extension( 'theme_updated', 'theme', (string) $stylesheet, $data['Name'], array( 'from' => $from, 'to' => $data['Version'] ) );
			}
		} elseif ( 'core' === $type ) {
			global $wp_version; // Still the old version in this request.
			$new = self::core_version_on_disk();
			if ( '' !== $new && $new !== $wp_version ) {
				self::log_extension( 'core_updated', 'core', 'wordpress', 'WordPress', array( 'from' => (string) $wp_version, 'to' => $new ) );
			}
		}
	}

	public static function plugin_activated( $plugin, $network_wide = false ): void {
		$data = self::plugin_data( (string) $plugin );
		self::log_extension( 'plugin_activated', 'plugin', (string) $plugin, $data['Name'] ?? (string) $plugin );
	}

	public static function plugin_deactivated( $plugin, $network_wide = false ): void {
		$data = self::plugin_data( (string) $plugin );
		self::log_extension( 'plugin_deactivated', 'plugin', (string) $plugin, $data['Name'] ?? (string) $plugin );
	}

	public static function remember_plugin_name( $plugin ): void {
		$data = self::plugin_data( (string) $plugin );
		self::$pending_names[ 'plugin:' . $plugin ] = array( $data['Name'] ?? (string) $plugin, $data['Version'] ?? '' );
	}

	public static function plugin_deleted( $plugin, $deleted ): void {
		if ( ! $deleted ) {
			return;
		}
		$info = self::$pending_names[ 'plugin:' . $plugin ] ?? array( (string) $plugin, '' );
		self::log_extension( 'plugin_deleted', 'plugin', (string) $plugin, $info[0], array( 'from' => $info[1] ) );
	}

	public static function theme_switched( $new_name, $new_theme = null, $old_theme = null ): void {
		$from = $old_theme instanceof \WP_Theme ? (string) $old_theme->get( 'Name' ) : '';
		$slug = $new_theme instanceof \WP_Theme ? $new_theme->get_stylesheet() : '';
		self::log_extension( 'theme_switched', 'theme', $slug, (string) $new_name, array( 'from' => $from ) );
	}

	public static function remember_theme_name( $stylesheet ): void {
		$data = self::theme_data( (string) $stylesheet );
		self::$pending_names[ 'theme:' . $stylesheet ] = array( $data['Name'] ?? (string) $stylesheet, $data['Version'] ?? '' );
	}

	public static function theme_deleted( $stylesheet, $deleted ): void {
		if ( ! $deleted ) {
			return;
		}
		$info = self::$pending_names[ 'theme:' . $stylesheet ] ?? array( (string) $stylesheet, '' );
		self::log_extension( 'theme_deleted', 'theme', (string) $stylesheet, $info[0], array( 'from' => $info[1] ) );
	}

	private static function log_extension( string $action, string $type, string $slug, string $name, array $context = array() ): void {
		$context = array_filter( $context, static fn( $v ) => '' !== $v );
		Logger::log(
			array(
				'action'         => $action,
				'object_type'    => $type,
				'object_subtype' => mb_substr( $slug, 0, 50 ),
				'object_name'    => $name,
				'context'        => $context,
			)
		);
	}

	/** Read the plugin header from disk (not the cached plugin list, which is stale mid-update). */
	private static function plugin_data( string $file ): array {
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( '' === $file || ! is_file( $path ) ) {
			return array();
		}
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return get_plugin_data( $path, false, false );
	}

	/** Same for themes: WP_Theme caches headers for the whole request. */
	private static function theme_data( string $stylesheet ): array {
		$path = get_theme_root( $stylesheet ) . '/' . $stylesheet . '/style.css';
		if ( '' === $stylesheet || ! is_file( $path ) ) {
			return array();
		}
		return get_file_data(
			$path,
			array(
				'Name'    => 'Theme Name',
				'Version' => 'Version',
			)
		);
	}

	/** The version WordPress itself will report after this update (read the way core's updater does). */
	private static function core_version_on_disk(): string {
		$file = ABSPATH . WPINC . '/version.php';
		if ( ! is_readable( $file ) ) {
			return '';
		}
		$read = static function ( string $path ): string {
			include $path; // Only sets variables, in this function's own scope.
			return isset( $wp_version ) ? (string) $wp_version : '';
		};
		return $read( $file );
	}

	/* ------------------------------------------------------------------
	 * Users
	 * ------------------------------------------------------------------ */

	private static function user_name( \WP_User $user ): string {
		return (string) ( $user->display_name ?: $user->user_login );
	}

	public static function user_created( $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		Logger::log(
			array(
				'action'      => 'user_created',
				'object_type' => 'user',
				'object_id'   => (int) $user_id,
				'object_name' => self::user_name( $user ),
				'context'     => array(
					'role'     => self::role_name( $user->roles ? reset( $user->roles ) : '' ),
					'role_key' => $user->roles ? (string) reset( $user->roles ) : '',
				),
			)
		);
	}

	public static function user_role_changed( $user_id, $role, $old_roles ): void {
		$old_roles = (array) $old_roles;
		if ( ! $old_roles || array( $role ) === array_values( $old_roles ) ) {
			return; // Brand new user (logged as created), or nothing changed.
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		Logger::log(
			array(
				'action'      => 'user_role_changed',
				'object_type' => 'user',
				'object_id'   => (int) $user_id,
				'object_name' => self::user_name( $user ),
				'context'     => array(
					'from' => self::role_name( (string) reset( $old_roles ) ),
					'to'   => self::role_name( (string) $role ),
					'to_key' => (string) $role,
				),
			)
		);
	}

	public static function user_deleted( $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		Logger::log(
			array(
				'action'      => 'user_deleted',
				'object_type' => 'user',
				'object_id'   => (int) $user_id,
				'object_name' => self::user_name( $user ),
				'context'     => array( 'role' => self::role_name( $user->roles ? reset( $user->roles ) : '' ) ),
			)
		);
	}

	/** Email and password changes. We note THAT it changed, never the values. */
	public static function user_updated( $user_id, $old_user ): void {
		$user = get_userdata( $user_id );
		if ( ! $user || ! $old_user instanceof \WP_User ) {
			return;
		}
		$base = array(
			'object_type' => 'user',
			'object_id'   => (int) $user_id,
			'object_name' => self::user_name( $user ),
		);
		if ( $user->user_email !== $old_user->user_email ) {
			Logger::log( $base + array( 'action' => 'user_email_changed' ) );
		}
		if ( $user->user_pass !== $old_user->user_pass ) {
			Logger::log( $base + array( 'action' => 'user_password_changed' ) );
		}
	}

	public static function password_reset( $user ): void {
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		Logger::log(
			array(
				'action'      => 'user_password_reset',
				'object_type' => 'user',
				'object_id'   => (int) $user->ID,
				'object_name' => self::user_name( $user ),
				'user'        => $user,
			)
		);
	}

	/** Off by default; a security plugin is the right tool for login monitoring. */
	public static function logged_in( $login, $user ): void {
		if ( ! Settings::get( 'log_logins' ) || ! $user instanceof \WP_User ) {
			return;
		}
		Logger::log(
			array(
				'action'      => 'logged_in',
				'object_type' => 'login',
				'object_id'   => (int) $user->ID,
				'object_name' => self::user_name( $user ),
				'user'        => $user,
				'group'       => 'login',
				'window'      => HOUR_IN_SECONDS,
			)
		);
	}

	public static function role_name( string $role ): string {
		if ( '' === $role ) {
			return '';
		}
		$roles = wp_roles()->get_names();
		return isset( $roles[ $role ] ) ? translate_user_role( $roles[ $role ] ) : $role;
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------ */

	public static function option_updated( $option, $old, $value ): void {
		if ( ! in_array( $option, Describer::OPTION_KEYS, true ) ) {
			return;
		}
		$change = array();
		// Our own settings are an array; just note that they changed.
		if ( 'trailbook_settings' !== $option ) {
			$change['from'] = self::option_value( $option, $old );
			$change['to']   = self::option_value( $option, $value );
			if ( $change['from'] === $change['to'] ) {
				return;
			}
		}

		// One "Save Changes" click is one row, however many options it touched.
		Logger::log(
			array(
				'action'      => 'settings_changed',
				'object_type' => 'settings',
				// Translations may not be loaded yet before init; the screen translates by key anyway.
				'object_name' => did_action( 'init' ) ? Describer::option_labels()[ $option ] : $option,
				'context'     => array( 'changes' => array( $option => $change ) ),
				'group'       => 'settings',
				'window'      => 2 * MINUTE_IN_SECONDS,
				'merge'       => static function ( array $old_ctx, array $new_ctx ): array {
					$changes = $old_ctx['changes'] ?? array();
					foreach ( $new_ctx['changes'] ?? array() as $key => $c ) {
						if ( array_key_exists( 'from', $changes[ $key ] ?? array() ) ) {
							$c['from'] = $changes[ $key ]['from'];
						}
						// Changed and changed back again: nothing to report for this one.
						if ( isset( $c['from'], $c['to'] ) && $c['from'] === $c['to'] ) {
							unset( $changes[ $key ] );
							continue;
						}
						$changes[ $key ] = $c;
					}
					return array( 'changes' => $changes );
				},
			)
		);
	}

	/** A short, human version of an option value. */
	private static function option_value( string $option, $value ): string {
		if ( in_array( $option, array( 'page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy' ), true ) ) {
			$value = (int) $value;
			return $value ? get_the_title( $value ) : '-';
		}
		if ( 'blog_public' === $option ) {
			return (int) $value ? __( 'Visible', 'trailbook-activity-log' ) : __( 'Discouraged', 'trailbook-activity-log' );
		}
		if ( in_array( $option, array( 'users_can_register', 'comment_moderation', 'comment_registration' ), true ) ) {
			return (int) $value ? __( 'On', 'trailbook-activity-log' ) : __( 'Off', 'trailbook-activity-log' );
		}
		if ( 'default_role' === $option ) {
			return self::role_name( (string) $value );
		}
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '-';
		}
		return mb_strlen( $value ) > 80 ? mb_substr( $value, 0, 79 ) . '...' : $value;
	}
}
