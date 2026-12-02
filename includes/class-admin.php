<?php
/**
 * Quiet Plugins > TrailBook. A plain timeline grouped by day, a few filters, and
 * a small settings tab. No widgets, no notices. The menu, header and tabs come
 * from the shared Quiet Plugins core (quiet-core/).
 *
 * @package Trailbook
 */

namespace Trailbook;

defined( 'ABSPATH' ) || exit;

class Admin {

	const SLUG     = 'trailbook';
	const PER_PAGE = 50;

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		// WordPress refuses the old address before admin_init runs, so catch it right there.
		add_action( 'admin_page_access_denied', array( __CLASS__, 'old_url_redirect' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TRAILBOOK_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/** Our entry in the shared Quiet Plugins menu. */
	public static function product( array $products ): array {
		$products[ self::SLUG ] = array(
			'name'    => 'TrailBook',
			'icon'    => TRAILBOOK_URL . 'assets/icon-128.png',
			'tint'    => '#e4f7f5',
			'ink'     => '#016a66',
			'cap'     => Settings::VIEW_CAP,
			'render'  => array( __CLASS__, 'render' ),
			'summary' => array( __CLASS__, 'summary' ),
			'order'   => 20,
			'dashicon' => 'dashicons-book-alt',
			'help'    => 'https://quietplugins.com/trailbook/help/',
			'reviews' => 'https://wordpress.org/support/plugin/trailbook-activity-log/reviews/#new-post',
			'color'   => '#0f766e', // TrailBook teal, on its reports.
			// Shown once, quietly, in our own Settings tab. TrailBook Pro sets 'active'.
			'pro'     => array(
				'url'      => 'https://quietplugins.com/trailbook/',
				'title'    => __( 'Know about important changes right away', 'trailbook-activity-log' ),
				'features' => array(
					__( 'Instant alerts by email, Slack, Discord or webhook', 'trailbook-activity-log' ),
					__( 'Weekly or monthly client reports, emailed and saved', 'trailbook-activity-log' ),
					__( 'A private log, only for the people you pick', 'trailbook-activity-log' ),
					__( 'WooCommerce and other plugins\' settings changes', 'trailbook-activity-log' ),
				),
			),
		);
		return $products;
	}

	/** Link to the log (or a tab of it). Works anywhere, emails and cron included. */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/** The log used to live under Dashboard. Old bookmarks still land in the right place. */
	public static function old_url_redirect(): void {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- an old bookmark; it only redirects, nothing is changed.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'index.php' === $pagenow && self::SLUG === $page ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same redirect.
			$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
			wp_safe_redirect( self::url( $tab ? array( 'tab' => $tab ) : array() ) );
			exit;
		}
	}

	/** This week in numbers, for the header and the Quiet Plugins home. */
	public static function week(): array {
		$since = gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS );
		$r     = DB::query(
			array(
				'since'    => $since,
				'per_page' => 1,
			)
		);
		return array(
			'changes' => (int) $r['total'],
			'people'  => DB::people_since( $since ),
		);
	}

	public static function headline( int $changes ): string {
		return $changes
			/* translators: %s: number of changes. */
			? sprintf( _n( '%s change this week', '%s changes this week', $changes, 'trailbook-activity-log' ), number_format_i18n( $changes ) )
			: __( 'All quiet this week', 'trailbook-activity-log' );
	}

	public static function summary(): array {
		$w = self::week();
		return array(
			'line'  => __( 'Activity log', 'trailbook-activity-log' ),
			'stats' => array(
				array( number_format_i18n( $w['changes'] ), __( 'changes this week', 'trailbook-activity-log' ) ),
				array( number_format_i18n( $w['people'] ), _n( 'person', 'people', $w['people'], 'trailbook-activity-log' ) ),
			),
		);
	}

	public static function register_settings(): void {
		register_setting(
			'trailbook',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Trailbook\\Settings', 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	public static function privacy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'This site keeps an activity log of changes made in the admin area: who created, edited or deleted content, changed settings, or installed, updated or removed plugins and themes. Entries store the user name and role, never passwords. Logins and IP addresses are only stored if the site owner turns that on. Entries are deleted automatically after the period set by the site owner, unless the site owner chose to keep them.','trailbook-activity-log' ) . '</p>'
			. '<p>' . esc_html__( 'The log stays on this site and is not sent anywhere. Personal data in it is included in WordPress\'s "Export personal data" and removed by "Erase personal data" (the entries themselves stay, without the name).', 'trailbook-activity-log' ) . '</p>';
		wp_add_privacy_policy_content( 'TrailBook', wp_kses_post( $text ) );
	}

	public static function assets( $hook ): void {
		if ( ! class_exists( 'QuietPlugins\\Core' ) || '' === $hook || \QuietPlugins\Core::hook( self::SLUG ) !== $hook ) {
			return;
		}
		wp_enqueue_style( 'trailbook-admin', TRAILBOOK_URL . 'assets/admin.css', array( 'quiet-plugins-core' ), TRAILBOOK_VERSION );
	}

	public static function action_links( array $links ): array {
		if ( current_user_can( Settings::VIEW_CAP ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Activity log', 'trailbook-activity-log' ) . '</a>' );
		}
		return $links;
	}

	/** Filter groups shown in the "What" dropdown: key => [label, object types]. */
	public static function type_groups(): array {
		return (array) apply_filters(
			'trailbook_type_groups',
			array(
				'content'  => array( __( 'Content, media & menus', 'trailbook-activity-log' ), array( 'content', 'media', 'menu' ) ),
				'plugins'  => array( __( 'Plugins, themes & updates', 'trailbook-activity-log' ), array( 'plugin', 'theme', 'core' ) ),
				'users'    => array( __( 'Users', 'trailbook-activity-log' ), array( 'user', 'login' ) ),
				'settings' => array( __( 'Settings', 'trailbook-activity-log' ), array( 'settings' ) ),
			)
		);
	}

	public static function whens(): array {
		return array(
			'today' => __( 'Today', 'trailbook-activity-log' ),
			'7'     => __( 'Last 7 days', 'trailbook-activity-log' ),
			'30'    => __( 'Last 30 days', 'trailbook-activity-log' ),
		);
	}

	/**
	 * The current screen filters from the URL, raw (for the form) and as DB::query() args.
	 * Public so add-ons (CSV export) can export exactly what the screen shows.
	 */
	public static function current_filters(): array {
		// The filter form of a list: it only picks what to show, nothing is changed.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$raw = array(
			'what'  => isset( $_GET['what'] ) ? sanitize_key( wp_unslash( $_GET['what'] ) ) : '',
			'who'   => isset( $_GET['who'] ) ? absint( wp_unslash( $_GET['who'] ) ) : 0,
			'when'  => isset( $_GET['when'] ) ? sanitize_key( wp_unslash( $_GET['when'] ) ) : '',
			's'     => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'paged' => isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' !== $raw['what'] && ! isset( self::type_groups()[ $raw['what'] ] ) ) {
			$raw['what'] = ''; // Not a group we have.
		}
		if ( '' !== $raw['when'] && 'today' !== $raw['when'] && ! isset( self::whens()[ $raw['when'] ] ) ) {
			$raw['when'] = '';
		}

		$since = '';
		if ( 'today' === $raw['when'] ) {
			$since = get_gmt_from_date( wp_date( 'Y-m-d 00:00:00' ) );
		} elseif ( isset( self::whens()[ $raw['when'] ] ) ) {
			$since = gmdate( 'Y-m-d H:i:s', time() - (int) $raw['when'] * DAY_IN_SECONDS );
		}
		$groups = self::type_groups();

		return array(
			'raw'      => $raw,
			'query'    => array(
				'types'  => isset( $groups[ $raw['what'] ] ) ? $groups[ $raw['what'] ][1] : array(),
				'user'   => $raw['who'],
				'since'  => $since,
				'search' => $raw['s'],
			),
			'filtered' => $raw['what'] || $raw['who'] || $since || '' !== $raw['s'],
		);
	}

	/**
	 * Our header and tabs around someone else's screen, with $tab shown as active.
	 * Add-ons call frame_open(), print their own screen, then frame_close(), so
	 * their extra screens look like part of TrailBook.
	 */
	public static function frame_open( string $tab ): void {
		if ( ! class_exists( 'QuietPlugins\\Core' ) ) {
			echo '<div class="wrap">';
			return;
		}
		$week = self::week();
		echo '<div class="wrap qp-wrap trailbook qp-framed">';
		\QuietPlugins\Core::header( self::SLUG, self::headline( $week['changes'] ) );
		echo '<div class="qp-body">';
		\QuietPlugins\Core::tabs( self::tabs(), $tab, array( __CLASS__, 'tab_url' ), __( 'TrailBook sections', 'trailbook-activity-log' ) );
		echo '<div class="qp-panel">';
	}

	/** Closes what frame_open() opened. */
	public static function frame_close(): void {
		echo class_exists( 'QuietPlugins\\Core' ) ? '</div></div></div>' : '</div>';
	}

	/** Where a tab links to. Add-ons can point a tab elsewhere (Pro: License -> the account screen). */
	public static function tab_url( string $id ): string {
		$url = 'log' === $id ? self::url() : self::url( array( 'tab' => $id ) );
		return (string) apply_filters( 'trailbook_tab_url', $url, $id );
	}

	/** Tabs: id => label. Add-ons add theirs with the trailbook_admin_tabs filter. */
	private static function tabs(): array {
		$tabs = (array) apply_filters( 'trailbook_admin_tabs', array( 'log' => __( 'Activity', 'trailbook-activity-log' ) ) );
		unset( $tabs['settings'] );
		if ( current_user_can( 'manage_options' ) ) {
			$tabs['settings'] = __( 'Settings', 'trailbook-activity-log' );
		}
		// Same order in every Quiet Plugin: main view, features, Alerts, Reports, Settings, License.
		return class_exists( 'QuietPlugins\\Core' ) ? \QuietPlugins\Core::order_tabs( $tabs ) : $tabs;
	}

	public static function render(): void {
		if ( ! current_user_can( Settings::VIEW_CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view the activity log.', 'trailbook-activity-log' ) );
		}

		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a link that only picks which tab to show; nothing is changed.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'log';
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'log';
		$base = self::url();
		$week = self::week();

		$sub = array();
		if ( $week['people'] ) {
			/* translators: %s: number of people. */
			$sub[] = sprintf( _n( 'By %s person', 'By %s people', $week['people'], 'trailbook-activity-log' ), number_format_i18n( $week['people'] ) );
		}
		$days  = Settings::retention_days();
		$sub[] = $days
			/* translators: %s: number of days. */
			? sprintf( _n( 'History kept for %s day', 'History kept for %s days', $days, 'trailbook-activity-log' ), number_format_i18n( $days ) )
			: __( 'History kept forever', 'trailbook-activity-log' );
		$sub = (array) apply_filters( 'trailbook_header_subline', $sub, $week );
		?>
		<div class="wrap qp-wrap trailbook">
			<?php
			if ( class_exists( 'QuietPlugins\\Core' ) ) {
				\QuietPlugins\Core::header( self::SLUG, self::headline( $week['changes'] ), implode( " \u{00B7} ", $sub ) );
			} else {
				echo '<h1>' . esc_html__( 'Activity log', 'trailbook-activity-log' ) . '</h1>';
			}
			?>
			<div class="qp-body">
				<?php
				if ( class_exists( 'QuietPlugins\\Core' ) ) {
					\QuietPlugins\Core::tabs(
						$tabs,
						$tab,
						array( __CLASS__, 'tab_url' ),
						__( 'TrailBook sections', 'trailbook-activity-log' )
					);
				}

				if ( 'log' === $tab ) {
					self::render_log( $base );
				} else {
					$panel = static function () use ( $tab ): void {
						echo '<div class="qp-panel">';
						if ( 'settings' === $tab ) {
							self::render_settings();
						} else {
							do_action( 'trailbook_render_tab_' . $tab );
						}
						echo '</div>';
					};
					if ( 'settings' === $tab && class_exists( 'QuietPlugins\\Core' ) ) {
						\QuietPlugins\Core::settings_layout( self::SLUG, $panel ); // Pro card beside it, only when Pro isn't installed.
					} else {
						$panel();
					}
				}
				?>
			</div>
		</div>
		<?php
	}

	private static function render_log( string $base ): void {
		$f        = self::current_filters();
		$what     = $f['raw']['what'];
		$who      = $f['raw']['who'];
		$when     = $f['raw']['when'];
		$search   = $f['raw']['s'];
		$paged    = $f['raw']['paged'];
		$groups   = self::type_groups();
		$whens    = self::whens();
		$filtered = $f['filtered'];

		$result = DB::query(
			$f['query'] + array(
				'per_page' => self::PER_PAGE,
				'page'     => $paged,
			)
		);
		/** Notices above the log, e.g. "The order of the pages is back". */
		do_action( 'trailbook_log_notices' );
		?>
		<form method="get" class="trailbook-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<label class="screen-reader-text" for="trailbook-what"><?php esc_html_e( 'What', 'trailbook-activity-log' ); ?></label>
			<select name="what" id="trailbook-what">
				<option value=""><?php esc_html_e( 'Everything', 'trailbook-activity-log' ); ?></option>
				<?php foreach ( $groups as $key => $group ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $what, $key ); ?>><?php echo esc_html( $group[0] ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="trailbook-who"><?php esc_html_e( 'Who', 'trailbook-activity-log' ); ?></label>
			<select name="who" id="trailbook-who">
				<option value="0"><?php esc_html_e( 'Anyone', 'trailbook-activity-log' ); ?></option>
				<?php foreach ( DB::users() as $u ) : ?>
					<option value="<?php echo esc_attr( $u->user_id ); ?>" <?php selected( $who, (int) $u->user_id ); ?>><?php echo esc_html( $u->user_name ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="trailbook-when"><?php esc_html_e( 'When', 'trailbook-activity-log' ); ?></label>
			<select name="when" id="trailbook-when">
				<option value=""><?php esc_html_e( 'Any time', 'trailbook-activity-log' ); ?></option>
				<?php foreach ( $whens as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $when, (string) $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="trailbook-search"><?php esc_html_e( 'Search', 'trailbook-activity-log' ); ?></label>
			<input type="search" id="trailbook-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search a page, plugin or person', 'trailbook-activity-log' ); ?>">
			<?php submit_button( __( 'Filter', 'trailbook-activity-log' ), 'secondary', '', false ); ?>
			<?php if ( $filtered ) : ?>
				<a class="trailbook-reset" href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Clear filters', 'trailbook-activity-log' ); ?></a>
			<?php endif; ?>
			<?php do_action( 'trailbook_filters_after', $f ); ?>
		</form>

		<?php
		if ( ! $result['rows'] ) {
			echo '<div class="trailbook-empty"><p>';
			if ( $filtered ) {
				esc_html_e( 'Nothing matches these filters.', 'trailbook-activity-log' );
			} else {
				esc_html_e( 'Nothing logged yet. TrailBook records changes from the moment it was activated: edit a page or update a plugin and it shows up here.', 'trailbook-activity-log' );
			}
			echo '</p></div>';
			return;
		}

		$day = '';
		echo '<div class="trailbook-log">';
		foreach ( $result['rows'] as $row ) {
			$ts       = strtotime( $row->updated_at . ' UTC' );
			$this_day = wp_date( 'Y-m-d', $ts );
			if ( $this_day !== $day ) {
				if ( '' !== $day ) {
					echo '</ol>';
				}
				$day = $this_day;
				echo '<h2 class="trailbook-day">' . esc_html( self::day_label( $ts ) ) . '</h2><ol class="trailbook-items">';
			}
			self::render_row( $row, $ts );
		}
		echo '</ol></div>';

		$pages = (int) ceil( $result['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
	}

	private static function render_row( object $row, int $ts ): void {
		$actor   = Describer::actor( $row );
		$compare = Describer::compare_url( $row );
		$open    = Describer::object_url( $row );
		$count   = (int) $row->count;
		$meta    = array();

		if ( 'user' === $row->actor && '' !== $row->user_role ) {
			$meta[] = esc_html( Events::role_name( $row->user_role ) );
		}
		if ( $count > 1 && 'updated' === $row->action ) {
			$first = strtotime( $row->created_at . ' UTC' );
			/* translators: 1: number of saves. 2: time of the first save. */
			$meta[] = esc_html( sprintf( _n( '%1$s save since %2$s', '%1$s saves since %2$s', $count, 'trailbook-activity-log' ), number_format_i18n( $count ), wp_date( get_option( 'time_format' ), $first ) ) );
		}
		if ( $compare ) {
			$meta[] = '<a href="' . esc_url( $compare ) . '">' . esc_html__( 'See what changed', 'trailbook-activity-log' ) . '</a>';
		}
		if ( $open ) {
			$meta[] = '<a href="' . esc_url( $open ) . '">' . esc_html__( 'Open', 'trailbook-activity-log' ) . '</a>';
		}
		if ( '' !== $row->ip ) {
			$meta[] = esc_html( $row->ip );
		}
		/**
		 * Links under a log line, e.g. "Restore this order". Escaped HTML: only <a href>.
		 *
		 * @param string[] $meta Pieces shown separated by dots.
		 * @param object   $row  The log row.
		 */
		$meta = (array) apply_filters( 'trailbook_row_meta', $meta, $row );
		?>
		<li class="trailbook-item trailbook-type-<?php echo esc_attr( $row->object_type ); ?>">
			<time datetime="<?php echo esc_attr( gmdate( 'c', $ts ) ); ?>"><?php echo esc_html( wp_date( get_option( 'time_format' ), $ts ) ); ?></time>
			<span class="trailbook-avatar trailbook-actor-<?php echo esc_attr( $row->actor ); ?>" style="--tb-hue: <?php echo esc_attr( (string) ( ( (int) $row->user_id * 47 ) % 360 ) ); ?>" aria-hidden="true"><?php echo esc_html( self::initials( $actor, $row->actor ) ); ?></span>
			<div class="trailbook-text">
				<p><strong class="trailbook-who"><?php echo esc_html( $actor ); ?></strong> <?php echo wp_kses( Describer::sentence( $row ), array( 'strong' => array() ) ); ?></p>
				<?php if ( $meta ) : ?>
					<p class="trailbook-meta"><?php echo wp_kses( implode( ' <span aria-hidden="true">&middot;</span> ', $meta ), array( 'a' => array( 'href' => array() ), 'span' => array( 'aria-hidden' => array() ) ) ); ?></p>
				<?php endif; ?>
			</div>
		</li>
		<?php
	}

	private static function day_label( int $ts ): string {
		$day = wp_date( 'Y-m-d', $ts );
		if ( wp_date( 'Y-m-d' ) === $day ) {
			return __( 'Today', 'trailbook-activity-log' );
		}
		if ( wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) === $day ) {
			return __( 'Yesterday', 'trailbook-activity-log' );
		}
		return wp_date( 'l j F Y', $ts );
	}

	private static function initials( string $name, string $actor ): string {
		if ( 'user' !== $actor ) {
			return 'cli' === $actor ? '>_' : 'W';
		}
		$parts = preg_split( '/\s+/', trim( $name ) ) ?: array();
		$out   = '';
		foreach ( array_slice( $parts, 0, 2 ) as $p ) {
			$out .= mb_strtoupper( mb_substr( $p, 0, 1 ) );
		}
		return '' !== $out ? $out : '?';
	}

	private static function render_settings(): void {
		$s = Settings::all();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows "Settings saved." after WordPress's own redirect; nothing is changed.
		if ( isset( $_GET['settings-updated'] ) && ! \QuietPlugins\Core::wp_shows_saved_notice() ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'trailbook-activity-log' ) . '</p></div>';
		}
		?>
		<form method="post" action="options.php" class="trailbook-settings">
			<?php settings_fields( 'trailbook' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="trailbook-retention"><?php esc_html_e( 'Keep history for', 'trailbook-activity-log' ); ?></label></th>
					<td>
						<select name="<?php echo esc_attr( Settings::OPTION ); ?>[retention]" id="trailbook-retention">
							<?php foreach ( Settings::retention_choices() as $days ) : ?>
								<option value="<?php echo esc_attr( (string) $days ); ?>" <?php selected( (int) $s['retention'], $days ); ?>>
									<?php
									if ( 0 === $days ) {
										esc_html_e( 'Forever', 'trailbook-activity-log' );
									} elseif ( 365 === $days ) {
										esc_html_e( '1 year', 'trailbook-activity-log' );
									} else {
										/* translators: %s: number of days. */
										echo esc_html( sprintf( _n( '%s day', '%s days', $days, 'trailbook-activity-log' ), number_format_i18n( $days ) ) );
									}
									?>
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Older entries are deleted automatically once a day. With "Forever" nothing is deleted because of its age. The log never grows past one million lines: beyond that the oldest go first.', 'trailbook-activity-log' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Who can see the log', 'trailbook-activity-log' ); ?></th>
					<td>
						<fieldset class="trailbook-viewers">
							<label><input type="radio" name="<?php echo esc_attr( Settings::OPTION ); ?>[viewers]" value="admins" <?php checked( $s['viewers'], 'admins' ); ?>> <?php esc_html_e( 'Administrators only', 'trailbook-activity-log' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( Settings::OPTION ); ?>[viewers]" value="roles" <?php checked( $s['viewers'], 'roles' ); ?>> <?php esc_html_e( 'Administrators and these roles:', 'trailbook-activity-log' ); ?></label>
							<div class="trailbook-roles">
								<?php foreach ( wp_roles()->get_names() as $role => $role_name ) : ?>
									<?php
									if ( 'administrator' === $role ) {
										continue;
									}
									?>
									<label><input type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[roles][]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, (array) $s['roles'], true ) ); ?>> <?php echo esc_html( translate_user_role( $role_name ) ); ?></label>
								<?php endforeach; ?>
							</div>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Every role on this site is listed, including roles added by other plugins. The log shows who changed what, so only pick roles you trust with that. Only administrators can change these settings.', 'trailbook-activity-log' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Extra details', 'trailbook-activity-log' ); ?></th>
					<td>
						<fieldset>
							<label><input type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[log_logins]" value="1" <?php checked( (int) $s['log_logins'], 1 ); ?>> <?php esc_html_e( 'Log when people log in', 'trailbook-activity-log' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[log_ip]" value="1" <?php checked( (int) $s['log_ip'], 1 ); ?>> <?php esc_html_e( 'Store IP addresses', 'trailbook-activity-log' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Both are off by default. IP addresses are personal data, so only turn this on if you need it and mention it in your privacy policy.', 'trailbook-activity-log' ); ?></p>
					</td>
				</tr>
			</table>
			<?php
			/**
			 * Add-ons add their own settings sections here, in the same form. They
			 * register their option in the 'trailbook' settings group to be saved.
			 */
			do_action( 'trailbook_settings_sections' );
			\QuietPlugins\Core::menu_fields( self::SLUG );
			?>
			<?php submit_button(); ?>
		</form>
		<?php
	}
}
