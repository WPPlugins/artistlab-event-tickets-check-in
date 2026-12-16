<?php
/**
 * The ArtistLab Event Tickets admin area: its own menu instead of the WordPress post screens.
 *
 *   Event Tickets → Dashboard   sales at a glance, next events with how full they are, latest orders, first steps
 *               → Events      upcoming / past / drafts, search, tickets sold, revenue, edit, view, duplicate, trash
 *               → Add event   the event screen (BFES_Admin_Event_Form)
 *               → Orders      BFES_Admin_Orders
 *               → Categories  the event categories
 *               → Settings    BFES_Settings
 *
 * WordPress's own "add / edit event" links lead to the ArtistLab Event Tickets event screen, so nobody ends up in the block
 * editor by accident.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin {

	const SLUG     = 'bfes';
	const PER_PAGE = 20;

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'get_edit_post_link', array( __CLASS__, 'edit_link' ), 10, 2 );
		add_action( 'load-post-new.php', array( __CLASS__, 'redirect_new' ) );
		add_action( 'load-post.php', array( __CLASS__, 'redirect_edit' ) );
		add_action( 'load-edit.php', array( __CLASS__, 'redirect_list' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_old_pages' ) );
		add_filter( 'wp_redirect', array( __CLASS__, 'after_trash' ) );
		add_action( 'admin_menu', array( $this, 'menu_categories' ), 15 );
		add_action( 'admin_menu', array( __CLASS__, 'merge_menu' ), 999 );
		add_action( 'all_admin_notices', array( __CLASS__, 'group_tabs' ), 1 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'menu_css' ) );
		add_action( 'admin_post_bfes_duplicate', array( $this, 'duplicate' ) );
		add_action( 'admin_post_bfes_bulk', array( $this, 'bulk' ) );
		add_filter( 'parent_file', array( __CLASS__, 'parent_file' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BFES_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
	}

	public static function url( $page = self::SLUG, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
	}

	public static function event_url( $id = 0 ) {
		return self::url( 'bfes-event', $id ? array( 'id' => (int) $id ) : array() );
	}

	public function menu() {
		$cap = 'edit_others_posts'; // Sales, buyers and everyone's events: Editors and Administrators, as for Orders.
		add_menu_page( __( 'ArtistLab Event Tickets', 'artistlab-event-tickets-check-in' ), __( 'Event Tickets', 'artistlab-event-tickets-check-in' ), $cap, self::SLUG, array( $this, 'dashboard' ), 'dashicons-tickets-alt', 26 );
		add_submenu_page( self::SLUG, __( 'Dashboard', 'artistlab-event-tickets-check-in' ), __( 'Dashboard', 'artistlab-event-tickets-check-in' ), $cap, self::SLUG, array( $this, 'dashboard' ) );
		add_submenu_page( self::SLUG, __( 'Events', 'artistlab-event-tickets-check-in' ), __( 'Events', 'artistlab-event-tickets-check-in' ), $cap, 'bfes-events', array( $this, 'events' ) );
		add_submenu_page( self::SLUG, __( 'Add event', 'artistlab-event-tickets-check-in' ), __( 'Add event', 'artistlab-event-tickets-check-in' ), $cap, 'bfes-event', array( 'BFES_Admin_Event_Form', 'page' ) );
	}

	/** After Orders (priority 10), before Settings (20). */
	public function menu_categories() {
		add_submenu_page( self::SLUG, __( 'Categories', 'artistlab-event-tickets-check-in' ), __( 'Categories', 'artistlab-event-tickets-check-in' ), 'manage_categories', 'edit-tags.php?taxonomy=' . BFES_Events::TAXONOMY . '&post_type=' . BFES_Events::TYPE );
	}

	/* ------------------------------------------------------------------ menu groups: one entry, pages as tabs */

	/** The groups' pages (with the user's access) once the menu is built: group => { label, pages: { slug: tab } } */
	private static $groups = array();

	/** Pages that share one menu entry and are shown as tabs. A group with only one of its pages (e.g. without Pro) stays as it was. */
	public static function menu_groups() {
		$cats = 'edit-tags.php?taxonomy=' . BFES_Events::TAXONOMY . '&post_type=' . BFES_Events::TYPE;
		return (array) apply_filters( 'bfes_menu_groups', array(
			'guests'  => array( 'label' => __( 'Guest list', 'artistlab-event-tickets-check-in' ), 'pages' => array( 'bfes-guest-list' => __( 'Guest list', 'artistlab-event-tickets-check-in' ), 'bfes-waitlist' => __( 'Waiting list', 'artistlab-event-tickets-check-in' ) ) ),
			'venues'  => array( 'label' => __( 'Halls & categories', 'artistlab-event-tickets-check-in' ), 'pages' => array( 'bfes-halls' => __( 'Halls', 'artistlab-event-tickets-check-in' ), 'bfes-seats' => __( 'Seats', 'artistlab-event-tickets-check-in' ), $cats => __( 'Categories', 'artistlab-event-tickets-check-in' ) ) ),
			'designs' => array( 'label' => __( 'Designs', 'artistlab-event-tickets-check-in' ), 'pages' => array( 'bfes-templates' => __( 'Event pages', 'artistlab-event-tickets-check-in' ), 'bfes-ticket-designs' => __( 'Tickets', 'artistlab-event-tickets-check-in' ) ) ),
		) );
	}

	/** One menu entry per group: the first page stays (named after the group, with any counts), the others become its tabs. */
	public static function merge_menu() {
		global $submenu;
		if ( empty( $submenu[ self::SLUG ] ) ) {
			return;
		}
		foreach ( self::menu_groups() as $key => $g ) {
			$found = array(); // slug => index in the submenu.
			foreach ( $submenu[ self::SLUG ] as $i => $item ) {
				if ( isset( $g['pages'][ $item[2] ] ) ) {
					$found[ $item[2] ] = $i;
				}
			}
			if ( count( $found ) < 2 ) {
				continue;
			}
			$pages = array_intersect_key( $g['pages'], $found ); // In the group's order.
			$keep  = $found[ array_key_first( $pages ) ];
			$badge = '';
			foreach ( $found as $slug => $i ) {
				if ( preg_match( '#<span class="awaiting-mod.*</span>#s', (string) $submenu[ self::SLUG ][ $i ][0], $m ) ) {
					$badge .= ' ' . $m[0];
				}
			}
			// The first page's entry stays, named after the group; the others stay registered (WordPress needs them
			// in the menu to open them) but are hidden.
			$submenu[ self::SLUG ][ $keep ][0] = esc_html( $g['label'] ) . $badge; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own menu entries.
			foreach ( $found as $slug => $i ) {
				if ( $i !== $keep ) {
					$submenu[ self::SLUG ][ $i ][4] = trim( ( $submenu[ self::SLUG ][ $i ][4] ?? '' ) . ' hidden bfes-menu-hidden' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own menu entries.
				}
			}
			$item = $submenu[ self::SLUG ][ $keep ];
			self::$groups[ $key ] = array( 'label' => $g['label'], 'keep' => $item[2], 'pages' => $pages );
		}
	}

	/** Hides the merged entries on every admin screen (WordPress's own "hidden" class does too, where its CSS loads). */
	public static function menu_css() {
		if ( self::$groups ) {
			wp_add_inline_style( 'admin-menu', '#adminmenu .bfes-menu-hidden{display:none}' );
		}
	}

	/** The screen we are on, as a menu slug (admin.php?page=… or the categories screen). */
	private static function current_slug() {
		global $current_screen;
		if ( $current_screen && BFES_Events::TAXONOMY === $current_screen->taxonomy ) {
			return 'edit-tags.php?taxonomy=' . BFES_Events::TAXONOMY . '&post_type=' . BFES_Events::TYPE;
		}
		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	/** The group of the current screen, or null. */
	private static function current_group() {
		$slug = self::current_slug();
		foreach ( self::$groups as $g ) {
			if ( isset( $g['pages'][ $slug ] ) ) {
				return $g;
			}
		}
		return null;
	}

	/** Tabs on top of each page of a group. */
	public static function group_tabs() {
		$g = self::current_group();
		if ( ! $g ) {
			return;
		}
		$here = self::current_slug();
		echo '<nav class="nav-tab-wrapper bfes-menu-tabs" aria-label="' . esc_attr( $g['label'] ) . '">';
		foreach ( $g['pages'] as $slug => $label ) {
			$url = false !== strpos( $slug, '.php' ) ? admin_url( $slug ) : self::url( $slug );
			echo '<a class="nav-tab' . ( $slug === $here ? ' nav-tab-active' : '' ) . '" href="' . esc_url( $url ) . '"' . ( $slug === $here ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/** Keeps the Event Tickets menu open on the categories screen. */
	public static function parent_file( $file ) {
		global $current_screen;
		return ( $current_screen && BFES_Events::TAXONOMY === $current_screen->taxonomy ) ? self::SLUG : $file;
	}

	public static function submenu_file( $file ) {
		global $current_screen;
		$g = self::current_group();
		if ( $g ) {
			return $g['keep']; // A tab of a group: its menu entry is the current one.
		}
		if ( $current_screen && BFES_Events::TAXONOMY === $current_screen->taxonomy ) {
			return 'edit-tags.php?taxonomy=' . BFES_Events::TAXONOMY . '&post_type=' . BFES_Events::TYPE;
		}
		return $file;
	}

	public function assets( $hook ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 0 !== strpos( $page, 'bfes' ) ) {
			return;
		}
		wp_enqueue_style( 'bfes-admin', plugins_url( 'assets/admin.css', BFES_FILE ), array(), BFES_VERSION );
		if ( 'bfes-event' === $page ) {
			wp_enqueue_media();
			wp_enqueue_script( 'bfes-admin-event', plugins_url( 'assets/admin-event.js', BFES_FILE ), array(), BFES_VERSION, true );
			wp_enqueue_script( 'bfes-admin-event-people', plugins_url( 'assets/admin-event-people.js', BFES_FILE ), array(), BFES_VERSION, true );
			wp_localize_script( 'bfes-admin-event-people', 'BFES_EVENT_PEOPLE', array(
				'api'         => esc_url_raw( rest_url( BFES_Rest::NS . '/' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				/* translators: %s: typed name. */
				'create'      => __( 'Add "%s"', 'artistlab-event-tickets-check-in' ),
				'asSpeaker'   => __( 'as a new speaker (add photo and bio later)', 'artistlab-event-tickets-check-in' ),
				'asOrganiser' => __( 'as a new organiser (add photo and details later)', 'artistlab-event-tickets-check-in' ),
			) );
			wp_localize_script( 'bfes-admin-event', 'BFES_ADMIN', array(
				'choosePoster' => __( 'Choose the event poster', 'artistlab-event-tickets-check-in' ),
				'usePoster'    => __( 'Use this image', 'artistlab-event-tickets-check-in' ),
				'removeTicket' => __( 'This ticket type has sales. It will be hidden from sale instead of deleted, and its tickets stay valid. Continue?', 'artistlab-event-tickets-check-in' ),
				'freeName'     => __( 'Free registration', 'artistlab-event-tickets-check-in' ),
				'notImage'     => __( 'Please drop an image file (JPG, PNG or WebP).', 'artistlab-event-tickets-check-in' ),
				'uploadFailed' => __( 'The upload did not work:', 'artistlab-event-tickets-check-in' ),
				'untitled'     => __( 'Untitled event', 'artistlab-event-tickets-check-in' ),
				'noDate'       => __( 'Date to be announced', 'artistlab-event-tickets-check-in' ),
				'noPlace'      => __( 'Place to be announced', 'artistlab-event-tickets-check-in' ),
				'online'       => __( 'Online', 'artistlab-event-tickets-check-in' ),
				'noTickets'    => __( 'No tickets yet', 'artistlab-event-tickets-check-in' ),
				'free'         => __( 'Free', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: lowest price. */
				'from'         => __( 'Tickets from %s', 'artistlab-event-tickets-check-in' ),
				'locale'       => str_replace( '_', '-', get_user_locale() ),
				'mediaUrl'     => esc_url_raw( add_query_arg( 'bfes_media', 1, rest_url( 'wp/v2/media' ) ) ),
				'choosePhotos' => __( 'Choose photos', 'artistlab-event-tickets-check-in' ),
				'usePhotos'    => __( 'Add these photos', 'artistlab-event-tickets-check-in' ),
				'chooseVideo'  => __( 'Choose a video', 'artistlab-event-tickets-check-in' ),
				'useVideo'     => __( 'Use this video', 'artistlab-event-tickets-check-in' ),
				'notVideo'     => __( 'Please drop a video file (MP4, MOV or WebM).', 'artistlab-event-tickets-check-in' ),
				/* translators: 1: number done, 2: total. */
				'uploading'    => __( 'Uploading %1$s of %2$s…', 'artistlab-event-tickets-check-in' ),
				'uploadingOne' => __( 'Uploading… big videos take a while.', 'artistlab-event-tickets-check-in' ),
				'removePhoto'  => __( 'Remove this photo', 'artistlab-event-tickets-check-in' ),
				'restNonce'    => wp_create_nonce( 'wp_rest' ),
			) );
		}
	}

	/** ArtistLab Event Tickets screens get their own look (cream paper, ink, gold). */
	public static function body_class( $classes ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return 0 === strpos( $page, 'bfes' ) ? $classes . ' bfes-screen' : $classes;
	}

	public static function edit_link( $link, $post_id ) {
		return BFES_Events::TYPE === get_post_type( $post_id ) ? self::event_url( $post_id ) : $link;
	}

	public static function redirect_new() {
		if ( isset( $_GET['post_type'] ) && BFES_Events::TYPE === $_GET['post_type'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( self::event_url() );
			exit;
		}
	}

	/** WordPress's own events list leads to Event Tickets → Events (its Trash view stays reachable). */
	public static function redirect_list() {
		if ( isset( $_GET['post_type'] ) && BFES_Events::TYPE === $_GET['post_type'] && ( ! isset( $_GET['post_status'] ) || 'trash' !== $_GET['post_status'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$args = array();
			foreach ( array( 'trashed', 'untrashed', 'deleted' ) as $k ) {
				if ( isset( $_GET[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
					$args[ $k ] = (int) $_GET[ $k ]; // phpcs:ignore WordPress.Security.NonceVerification
				}
			}
			wp_safe_redirect( self::url( 'bfes-events', $args ) );
			exit;
		}
	}

	/** Old addresses of Orders and Settings (edit.php?post_type=bfes_event&page=…, before the Event Tickets menu). */
	public static function redirect_old_pages() {
		global $pagenow;
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'edit.php' === $pagenow && 0 === strpos( $page, 'bfes' ) ) {
			$keep = array_diff_key( array_filter( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ), 'is_scalar' ), array( 'post_type' => 1, 'page' => 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification -- a redirect of an old address.
			wp_safe_redirect( self::url( $page, $keep ) );
			exit;
		}
	}

	/** After "Move to trash" on the event screen WordPress would go back to that (trashed) event: go to Events. */
	public static function after_trash( $location ) {
		if ( false !== strpos( (string) $location, 'page=bfes-event&' ) && false !== strpos( (string) $location, 'trashed=' ) ) {
			return self::url( 'bfes-events', array( 'trashed' => 1 ) );
		}
		return $location;
	}

	public static function redirect_edit() {
		$id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $id && BFES_Events::TYPE === get_post_type( $id ) && ( ! isset( $_GET['action'] ) || 'edit' === $_GET['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( self::event_url( $id ) );
			exit;
		}
	}

	/* ------------------------------------------------------------------ numbers */

	/** Tickets sold and stock of an event (stock null = no limit). */
	public static function sales( $event_id ) {
		$sold = 0;
		$cap  = 0;
		$open = false;
		foreach ( BFES_Ticket_Types::for_event( $event_id, true ) as $r ) {
			if ( BFES_Guest_List::STATUS === $r->status ) {
				continue; // Guest list places are not sold.
			}
			$sold += (int) $r->sold;
			if ( null === $r->capacity ) {
				$open = true;
			} else {
				$cap += 'active' === $r->status ? (int) $r->capacity : (int) $r->sold; // A hidden type only counts what it sold.
			}
		}
		return array( 'sold' => $sold, 'capacity' => $open ? null : $cap );
	}

	/** Revenue in cents of completed orders, per event id. */
	private static function revenue_by_event( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$o    = BFES_Install::table( 'orders' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT event_id, SUM(total_cents) AS cents FROM {$o} WHERE status = %s AND event_id IN (" . implode( ',', $ids ) . ') GROUP BY event_id', BFES_Orders::COMPLETED ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r->event_id ] = (int) $r->cents;
		}
		return $out;
	}

	/** "1.234,50 €", also for 0 (money() says "Free" for 0). */
	private static function euro( $cents ) {
		return BFES_Ticket_Types::amount( $cents );
	}

	private static function bar( array $s ) {
		if ( null === $s['capacity'] ) {
			/* translators: %d: tickets sold. */
			return '<span class="bfes-a-sold">' . esc_html( sprintf( __( '%d sold', 'artistlab-event-tickets-check-in' ), $s['sold'] ) ) . '</span>';
		}
		$pct = $s['capacity'] > 0 ? min( 100, round( 100 * $s['sold'] / $s['capacity'] ) ) : 0;
		return '<span class="bfes-a-sold">' . esc_html( $s['sold'] . ' / ' . $s['capacity'] ) . '</span><span class="bfes-a-bar" role="img" aria-label="' . esc_attr( $pct . '%' ) . '"><span style="width:' . (int) $pct . '%"></span></span>';
	}

	private static function header( $title, $button = true ) {
		echo '<div class="bfes-a-head"><h1>' . esc_html( $title ) . '</h1>';
		if ( $button ) {
			echo '<a class="bfes-btn-ink bfes-a-new" href="' . esc_url( self::event_url() ) . '">' . esc_html__( '+ New event', 'artistlab-event-tickets-check-in' ) . '</a>';
		}
		echo '</div><hr class="wp-header-end">';
	}

	/* ------------------------------------------------------------------ dashboard */

	public function dashboard() {
		global $wpdb;
		$o   = BFES_Install::table( 'orders' );
		$tk  = BFES_Install::table( 'tickets' );
		$c   = BFES_Orders::COMPLETED;
		$d30 = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$all = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(total_cents),0) AS cents FROM {$o} WHERE status = %s", $c ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$m30 = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(total_cents),0) AS cents FROM {$o} WHERE status = %s AND created_at >= %s", $c, $d30 ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$tix = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tk} t JOIN {$o} o ON o.id = t.order_id WHERE o.status = %s AND t.status <> 'cancelled'", $c ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$t30 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tk} t JOIN {$o} o ON o.id = t.order_id WHERE o.status = %s AND t.status <> 'cancelled' AND t.created_at >= %s", $c, $d30 ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$next = BFES_Events::query( array( 'when' => 'upcoming', 'limit' => 6 ) );
		$ups  = count( BFES_Events::query( array( 'when' => 'upcoming', 'limit' => 100 ) ) );

		echo '<div class="wrap bfes-admin">';
		self::header( __( 'Dashboard', 'artistlab-event-tickets-check-in' ) );

		/* translators: %s: amount or number in the last 30 days. */
		$last30 = __( '%s in the last 30 days', 'artistlab-event-tickets-check-in' );
		$cards  = array(
			array( __( 'Revenue', 'artistlab-event-tickets-check-in' ), self::euro( (int) $all->cents ), sprintf( $last30, self::euro( (int) $m30->cents ) ) ),
			array( __( 'Tickets sold', 'artistlab-event-tickets-check-in' ), number_format_i18n( $tix ), sprintf( $last30, number_format_i18n( $t30 ) ) ),
			array( __( 'Orders', 'artistlab-event-tickets-check-in' ), number_format_i18n( (int) $all->n ), sprintf( $last30, number_format_i18n( (int) $m30->n ) ) ),
			array( __( 'Upcoming events', 'artistlab-event-tickets-check-in' ), number_format_i18n( $ups ), '<a href="' . esc_url( self::url( 'bfes-events' ) ) . '">' . esc_html__( 'See all events', 'artistlab-event-tickets-check-in' ) . '</a>' ),
		);
		echo '<div class="bfes-a-stats">';
		foreach ( $cards as $i => $card ) {
			echo '<div class="bfes-a-card bfes-a-stat"><p class="bfes-a-label">' . esc_html( $card[0] ) . '</p><p class="bfes-a-num">' . esc_html( $card[1] ) . '</p><p class="bfes-a-sub">' . ( 3 === $i ? $card[2] : esc_html( $card[2] ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		}
		echo '</div>';

		$sample = isset( $_GET['sample'] ) ? sanitize_key( wp_unslash( $_GET['sample'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'removed' === $sample ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Sample content removed.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
		} elseif ( $sample && BFES_Events::TYPE === get_post_type( (int) $sample ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Sample event added.', 'artistlab-event-tickets-check-in' ) . ' <a href="' . esc_url( get_permalink( (int) $sample ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View it', 'artistlab-event-tickets-check-in' ) . ' ↗</a> · <a href="' . esc_url( self::event_url( (int) $sample ) ) . '">' . esc_html__( 'Edit it', 'artistlab-event-tickets-check-in' ) . '</a></p></div>';
		}
		if ( ! $next && ! (int) $all->n ) {
			$this->first_steps();
		}
		$samples = BFES_Helper::count_samples();
		if ( $samples ) {
			echo '<p class="bfes-a-sample">' . esc_html( sprintf( /* translators: %d: number of sample events. */ _n( 'There is %d sample event on this site.', 'There are %d sample events on this site.', $samples, 'artistlab-event-tickets-check-in' ), $samples ) ) . ' <a class="bfes-danger" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bfes_sample_remove' ), 'bfes_sample_remove' ) ) . '">' . esc_html__( 'Remove all sample content', 'artistlab-event-tickets-check-in' ) . '</a></p>';
		}

		echo '<div class="bfes-a-cols"><section class="bfes-a-card"><h2>' . esc_html__( 'Next events', 'artistlab-event-tickets-check-in' ) . '</h2>';
		if ( ! $next ) {
			echo '<p class="bfes-a-empty">' . esc_html__( 'No upcoming events.', 'artistlab-event-tickets-check-in' ) . ' <a href="' . esc_url( self::event_url() ) . '">' . esc_html__( 'Add your first event', 'artistlab-event-tickets-check-in' ) . '</a></p>';
		} else {
			echo '<ul class="bfes-a-list">';
			foreach ( $next as $id ) {
				$ev   = BFES_Events::get( $id );
				$when = BFES_Events::when( $ev );
				echo '<li><div><a class="bfes-a-strong" href="' . esc_url( self::event_url( $id ) ) . '">' . esc_html( $ev['title'] ) . '</a><span>' . esc_html( trim( $when['date'] . ' · ' . $when['time'] . ( $ev['venue'] ? ' · ' . $ev['venue'] : '' ), ' ·' ) ) . '</span></div>'
					. '<div class="bfes-a-fill">' . self::bar( self::sales( $id ) ) . '</div></li>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in bar().
			}
			echo '</ul>';
		}
		echo '</section><section class="bfes-a-card"><h2>' . esc_html__( 'Latest orders', 'artistlab-event-tickets-check-in' ) . '</h2>';
		$orders = $wpdb->get_results( "SELECT * FROM {$o} ORDER BY id DESC LIMIT 8" ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( ! $orders ) {
			echo '<p class="bfes-a-empty">' . esc_html__( 'No orders yet.', 'artistlab-event-tickets-check-in' ) . '</p>';
		} else {
			echo '<ul class="bfes-a-list">';
			foreach ( $orders as $r ) {
				echo '<li><div><a class="bfes-a-strong" href="' . esc_url( self::url( 'bfes-orders', array( 'order' => (int) $r->id ) ) ) . '">' . esc_html( $r->buyer_name ) . '</a><span>' . esc_html( get_the_title( (int) $r->event_id ) . ' · ' . human_time_diff( strtotime( $r->created_at . ' UTC' ) ) ) . '</span></div>'
					. '<div class="bfes-a-amount">' . esc_html( BFES_Ticket_Types::money( (int) $r->total_cents, $r->currency ) ) . ( BFES_Orders::COMPLETED !== $r->status ? '<small>' . esc_html( $r->status ) . '</small>' : '' ) . '</div></li>';
			}
			echo '</ul><p><a href="' . esc_url( self::url( 'bfes-orders' ) ) . '">' . esc_html__( 'All orders', 'artistlab-event-tickets-check-in' ) . ' →</a></p>';
		}
		echo '</section></div>';
		self::pro_card();
		BFES_Admin_Help::render();
		echo '</div>';
	}

	/** Where ArtistLab Event Tickets Pro is, while it isn't installed. */
	private static function pro_url() {
		return 'https://artist-lab.com/event-tickets/#pricing';
	}

	/** Plugins screen: Settings, and "Get Pro" while Pro isn't installed. */
	public static function action_links( $links ) {
		$own = array( '<a href="' . esc_url( self::url( 'bfes-settings' ) ) . '">' . esc_html__( 'Settings', 'artistlab-event-tickets-check-in' ) . '</a>' );
		if ( ! defined( 'BFES_PRO_VERSION' ) ) {
			$own[] = '<a href="' . esc_url( self::pro_url() ) . '" target="_blank" rel="noopener" style="font-weight:600">' . esc_html__( 'Get Pro', 'artistlab-event-tickets-check-in' ) . '</a>';
		}
		return array_merge( $own, $links );
	}

	/** Dashboard: one quiet card about Pro at the bottom, only on this page and only without Pro. */
	private static function pro_card() {
		if ( defined( 'BFES_PRO_VERSION' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$items = array(
			__( 'Reserved seating with a hall builder and a 3D view', 'artistlab-event-tickets-check-in' ),
			__( 'Check-in app for iPhone and Android, also without internet', 'artistlab-event-tickets-check-in' ),
			__( 'Ticket designs and PDF tickets', 'artistlab-event-tickets-check-in' ),
			__( 'PDF invoices with VAT, coupons, PayPal', 'artistlab-event-tickets-check-in' ),
			__( 'Reminders by email and WhatsApp, more page designs', 'artistlab-event-tickets-check-in' ),
		);
		echo '<section class="bfes-a-card bfes-a-pro"><h2>' . esc_html__( 'ArtistLab Event Tickets Pro', 'artistlab-event-tickets-check-in' ) . '</h2><p>' . esc_html__( 'A separate plugin that adds to ArtistLab Event Tickets. Everything here stays free.', 'artistlab-event-tickets-check-in' ) . '</p><ul>';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul><p><a class="bfes-btn-line" href="' . esc_url( self::pro_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'See ArtistLab Event Tickets Pro', 'artistlab-event-tickets-check-in' ) . '</a></p></section>';
	}

	private function first_steps() {
		$tz_ok = '' !== get_option( 'timezone_string' );
		$steps = array(
			array( $tz_ok, __( 'Set your time zone', 'artistlab-event-tickets-check-in' ), admin_url( 'options-general.php#timezone_string' ), $tz_ok ? wp_timezone_string() : __( 'Your site uses a UTC offset. Pick a city (for example Berlin) so summer time is right.', 'artistlab-event-tickets-check-in' ) ),
			array( false, __( 'Add your first event', 'artistlab-event-tickets-check-in' ), self::event_url(), __( 'Title, date, place and tickets on one screen.', 'artistlab-event-tickets-check-in' ) ),
			array( '' !== BFES_Settings::checkout_url() && '' !== BFES_Settings::my_tickets_url(), __( 'Check the pages and emails', 'artistlab-event-tickets-check-in' ), self::url( 'bfes-settings' ), __( 'Checkout and My tickets pages, terms, who emails come from.', 'artistlab-event-tickets-check-in' ) ),
		);
		echo '<section class="bfes-a-card bfes-a-steps"><h2>' . esc_html__( 'Get started', 'artistlab-event-tickets-check-in' ) . '</h2><ol>';
		foreach ( $steps as $s ) {
			echo '<li class="' . ( $s[0] ? 'is-done' : '' ) . '"><a href="' . esc_url( $s[2] ) . '">' . esc_html( $s[1] ) . '</a><span>' . esc_html( $s[3] ) . '</span></li>';
		}
		echo '</ol><p class="bfes-a-try">' . esc_html__( 'Just looking around? Add a finished sample event (photo, programme, paid and free tickets, speaker and organiser) and remove it later in one click.', 'artistlab-event-tickets-check-in' ) . ' <a class="bfes-btn-line" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bfes_sample_event' ), 'bfes_sample_event' ) ) . '">' . esc_html__( 'Add a sample event', 'artistlab-event-tickets-check-in' ) . '</a></p></section>';
	}

	/* ------------------------------------------------------------------ events */

	public function events() {
		$view   = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'upcoming'; // phpcs:ignore WordPress.Security.NonceVerification
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 ); // phpcs:ignore WordPress.Security.NonceVerification
		$series = isset( $_GET['series'] ) ? (int) $_GET['series'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$views  = array(
			'upcoming' => __( 'Upcoming', 'artistlab-event-tickets-check-in' ),
			'past'     => __( 'Past', 'artistlab-event-tickets-check-in' ),
			'draft'    => __( 'Drafts', 'artistlab-event-tickets-check-in' ),
			'all'      => __( 'All', 'artistlab-event-tickets-check-in' ),
		);
		$view = isset( $views[ $view ] ) ? $view : 'upcoming';
		$args = static function ( $v ) use ( $search, $series ) {
			$q = array( 'post_type' => BFES_Events::TYPE, 'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private' ), 'posts_per_page' => self::PER_PAGE, 's' => $search, 'meta_key' => '_bfes_start', 'orderby' => 'meta_value_num', 'order' => 'ASC' ); // phpcs:ignore WordPress.DB.SlowDBQuery
			if ( $series ) { // The dates of one repeating event.
				$q['post__in']       = BFES_Recurring::series_dates( $series, $q['post_status'] );
				$q['posts_per_page'] = 100;
				return $q;
			}
			$q['post_parent'] = 0; // A repeating event is one row (its dates are under "Dates").
			if ( 'draft' === $v ) {
				$q['post_status'] = array( 'draft', 'pending' );
				$q['orderby']     = 'modified';
				$q['order']       = 'DESC';
				unset( $q['meta_key'] );
			} elseif ( 'upcoming' === $v || 'past' === $v ) {
				$q['post_status'] = array( 'publish', 'future', 'private' );
				// A repeating event counts as upcoming while any of its dates is (_bfes_series_end: its last date's end).
				$q['meta_query']  = 'past' === $v // phpcs:ignore WordPress.DB.SlowDBQuery
					? array( 'relation' => 'AND', array( 'key' => '_bfes_end', 'value' => time(), 'compare' => '<', 'type' => 'NUMERIC' ), array( 'relation' => 'OR', array( 'key' => '_bfes_series_end', 'compare' => 'NOT EXISTS' ), array( 'key' => '_bfes_series_end', 'value' => time(), 'compare' => '<', 'type' => 'NUMERIC' ) ) )
					: array( 'relation' => 'OR', array( 'key' => '_bfes_end', 'value' => time(), 'compare' => '>=', 'type' => 'NUMERIC' ), array( 'key' => '_bfes_series_end', 'value' => time(), 'compare' => '>=', 'type' => 'NUMERIC' ) );
				$q['order']       = 'past' === $v ? 'DESC' : 'ASC';
			} else {
				$q['order'] = 'DESC';
			}
			return $q;
		};
		$q = new WP_Query( array_merge( $args( $view ), array( 'paged' => $paged ) ) );

		echo '<div class="wrap bfes-admin">';
		self::header( __( 'Events', 'artistlab-event-tickets-check-in' ) );
		if ( isset( $_GET['duplicated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Copy made as a draft.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
		}
		if ( isset( $_GET['done'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			/* translators: %d: number of events. */
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( _n( '%d event changed.', '%d events changed.', (int) $_GET['done'], 'artistlab-event-tickets-check-in' ), (int) $_GET['done'] ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( ! empty( $_GET['trashed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Moved to the trash.', 'artistlab-event-tickets-check-in' ) . ' <a href="' . esc_url( admin_url( 'edit.php?post_status=trash&post_type=' . BFES_Events::TYPE ) ) . '">' . esc_html__( 'Open the trash', 'artistlab-event-tickets-check-in' ) . '</a></p></div>';
		}
		if ( $series ) {
			echo '<p class="bfes-series-head"><a href="' . esc_url( self::url( 'bfes-events' ) ) . '">← ' . esc_html__( 'All events', 'artistlab-event-tickets-check-in' ) . '</a> · ' . esc_html( sprintf( /* translators: %s: event name. */ __( 'All dates of %s', 'artistlab-event-tickets-check-in' ), get_the_title( $series ) ) ) . '</p>';
		}
		echo '<div class="bfes-a-toolbar"' . ( $series ? ' hidden' : '' ) . '><ul class="bfes-a-tabs">';
		foreach ( $views as $k => $label ) {
			$count = ( new WP_Query( array_merge( $args( $k ), array( 'fields' => 'ids', 'posts_per_page' => 1, 's' => '' ) ) ) )->found_posts;
			echo '<li><a href="' . esc_url( self::url( 'bfes-events', array( 'view' => $k ) ) ) . '"' . ( $k === $view ? ' class="is-current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span>' . (int) $count . '</span></a></li>';
		}
		$trash = (int) ( wp_count_posts( BFES_Events::TYPE )->trash ?? 0 );
		if ( $trash ) {
			echo '<li><a href="' . esc_url( admin_url( 'edit.php?post_status=trash&post_type=' . BFES_Events::TYPE ) ) . '">' . esc_html__( 'Trash', 'artistlab-event-tickets-check-in' ) . ' <span>' . (int) $trash . '</span></a></li>';
		}
		echo '</ul><form method="get" class="bfes-a-search"><input type="hidden" name="page" value="bfes-events"><input type="hidden" name="view" value="' . esc_attr( $view ) . '"><input type="search" name="s" class="bfes-in" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search events', 'artistlab-event-tickets-check-in' ) . '"> <button class="bfes-btn-line">' . esc_html__( 'Search', 'artistlab-event-tickets-check-in' ) . '</button></form></div>';

		$groups = array(); // Repeating events: all their dates count for sales and revenue.
		foreach ( $q->posts as $p ) {
			$groups[ $p->ID ] = ! $series && BFES_Recurring::series_of( $p->ID ) === (int) $p->ID ? BFES_Recurring::series_dates( $p->ID, array( 'publish', 'future', 'draft', 'pending', 'private' ) ) : array( (int) $p->ID );
		}
		$revenue = self::revenue_by_event( $groups ? array_merge( ...array_values( $groups ) ) : array() );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bfes-list"><input type="hidden" name="action" value="bfes_bulk">';
		wp_nonce_field( 'bfes_bulk' );
		echo '<div class="bfes-list__bar"><label class="bfes-list__all"><input type="checkbox" onclick="Array.prototype.forEach.call(this.form.querySelectorAll(\'input[name=&quot;ids[]&quot;]\'),function(c){c.checked=this.checked}.bind(this))"> ' . esc_html__( 'Select all', 'artistlab-event-tickets-check-in' ) . '</label>'
			. '<div class="bfes-a-bulk"><label class="screen-reader-text" for="bfes-bulk">' . esc_html__( 'With the selected events', 'artistlab-event-tickets-check-in' ) . '</label><select id="bfes-bulk" name="bulk"><option value="">' . esc_html__( 'With the selected…', 'artistlab-event-tickets-check-in' ) . '</option><option value="publish">' . esc_html__( 'Publish', 'artistlab-event-tickets-check-in' ) . '</option><option value="draft">' . esc_html__( 'Back to draft', 'artistlab-event-tickets-check-in' ) . '</option><option value="trash">' . esc_html__( 'Move to trash', 'artistlab-event-tickets-check-in' ) . '</option></select> <button class="bfes-btn-line">' . esc_html__( 'Apply', 'artistlab-event-tickets-check-in' ) . '</button></div></div>';
		if ( ! $q->posts ) {
			echo '<p class="bfes-list__empty">' . ( 'upcoming' === $view && '' === $search ? esc_html__( 'No upcoming events yet.', 'artistlab-event-tickets-check-in' ) . ' <a href="' . esc_url( self::event_url() ) . '">' . esc_html__( 'Create the first one', 'artistlab-event-tickets-check-in' ) . '</a>' : esc_html__( 'Nothing found.', 'artistlab-event-tickets-check-in' ) ) . '</p>';
		}
		echo '<ul class="bfes-rows">';
		foreach ( $q->posts as $post ) {
			$ev    = BFES_Events::get( $post->ID );
			$dates = $groups[ $post->ID ];
			$next  = count( $dates ) > 1 ? BFES_Recurring::upcoming( $post->ID ) : array();
			$shown = $next ? BFES_Events::get( $next[0] ) : $ev; // A repeating event shows its next date.
			$when  = BFES_Events::when( $shown );
			$thumb = get_the_post_thumbnail_url( $post, 'medium' );
			$dup   = wp_nonce_url( add_query_arg( array( 'action' => 'bfes_duplicate', 'id' => $post->ID ), admin_url( 'admin-post.php' ) ), 'bfes_duplicate_' . $post->ID );
			$live  = in_array( $post->post_status, array( 'publish', 'future', 'private' ), true );
			$st    = ! $live ? 'draft' : ( $ev['past'] ? 'over' : 'live' );
			$label = array( 'draft' => __( 'Draft', 'artistlab-event-tickets-check-in' ), 'over' => __( 'Over', 'artistlab-event-tickets-check-in' ), 'live' => __( 'On sale', 'artistlab-event-tickets-check-in' ) );
			$where = 'online' === $ev['mode'] ? __( 'Online', 'artistlab-event-tickets-check-in' ) : implode( ', ', array_filter( array( $ev['venue'], $ev['city'] ) ) ) . ( 'hybrid' === $ev['mode'] ? ' + ' . __( 'online', 'artistlab-event-tickets-check-in' ) : '' );
			$title = '' !== $ev['title'] ? $ev['title'] : __( '(no title)', 'artistlab-event-tickets-check-in' );
			$money = self::euro( array_sum( array_map( static function ( $d ) use ( $revenue ) { return $revenue[ $d ] ?? 0; }, $dates ) ) );
			$s     = $shown['start'];
			$rule  = count( $dates ) > 1 && $ev['start'] ? BFES_Recurring::rule( $post->ID ) : null;
			$sales = array( 'sold' => 0, 'capacity' => 0 );
			foreach ( $dates as $d ) {
				$one              = self::sales( $d );
				$sales['sold']   += $one['sold'];
				$sales['capacity'] = null === $sales['capacity'] || null === $one['capacity'] ? null : $sales['capacity'] + $one['capacity'];
			}
			$st    = $live && $next ? 'live' : $st;
			echo '<li class="bfes-row-stub is-' . esc_attr( $st ) . '"><label class="bfes-row-stub__check"><input type="checkbox" name="ids[]" value="' . (int) $post->ID . '"><span class="screen-reader-text">' . esc_html( $title ) . '</span></label>'
				. '<div class="bfes-row-stub__date" aria-hidden="true">' . ( $s ? '<span>' . esc_html( wp_date( 'M', $s->getTimestamp(), $s->getTimezone() ) ) . '</span><strong>' . esc_html( $s->format( 'j' ) ) . '</strong><span>' . esc_html( wp_date( 'D', $s->getTimestamp(), $s->getTimezone() ) ) . '</span>' : '<strong>?</strong>' ) . '</div>'
				. '<div class="bfes-row-stub__poster"' . ( $thumb ? ' style="background-image:url(' . esc_url( $thumb ) . ')"' : '' ) . '></div>'
				. '<div class="bfes-row-stub__info"><a class="bfes-row-stub__title" href="' . esc_url( self::event_url( $post->ID ) ) . '">' . esc_html( $title ) . '</a>'
				. '<p>' . esc_html( implode( ' · ', array_filter( array( '' !== $when['date'] ? ( $next ? __( 'Next:', 'artistlab-event-tickets-check-in' ) . ' ' : '' ) . $when['date'] . ', ' . $when['time'] : __( 'No date yet', 'artistlab-event-tickets-check-in' ), $where ) ) ) ) . '</p>'
				. ( count( $dates ) > 1 ? '<p class="bfes-row-stub__series">↻ ' . esc_html( ( $rule ? BFES_Recurring::describe( $rule, $ev['start'] ) . ' · ' : '' ) . sprintf( /* translators: %d: number of dates. */ _n( '%d date', '%d dates', count( $dates ), 'artistlab-event-tickets-check-in' ), count( $dates ) ) ) . '</p>' : '' )
				. '<p class="bfes-row-stub__links"><a href="' . esc_url( self::event_url( $post->ID ) ) . '">' . esc_html__( 'Edit', 'artistlab-event-tickets-check-in' ) . '</a>'
				. ( 'publish' === $post->post_status ? '<a href="' . esc_url( get_permalink( $post ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View', 'artistlab-event-tickets-check-in' ) . '</a>' : '' )
				. ( count( $dates ) > 1 ? '<a href="' . esc_url( self::url( 'bfes-events', array( 'series' => $post->ID ) ) ) . '">' . esc_html__( 'Dates', 'artistlab-event-tickets-check-in' ) . '</a>' : '' )
				. '<a href="' . esc_url( self::url( 'bfes-orders', array( 'event' => $post->ID ) ) ) . '">' . esc_html__( 'Orders', 'artistlab-event-tickets-check-in' ) . '</a>'
				. '<a href="' . esc_url( BFES_Admin_Attendees::url( array( 'event' => $post->ID ) ) ) . '">' . esc_html__( 'Attendees', 'artistlab-event-tickets-check-in' ) . '</a>'
				. '<a href="' . esc_url( $dup ) . '">' . esc_html__( 'Duplicate', 'artistlab-event-tickets-check-in' ) . '</a>'
				. '<a class="bfes-danger" href="' . esc_url( (string) get_delete_post_link( $post->ID ) ) . '">' . esc_html__( 'Trash', 'artistlab-event-tickets-check-in' ) . '</a></p></div>'
				. '<div class="bfes-row-stub__side"><div class="bfes-row-stub__sold">' . self::bar( $sales ) . '</div>' // phpcs:ignore WordPress.Security.EscapeOutput
				. '<p class="bfes-row-stub__money">' . esc_html( $money ) . '</p>'
				. '<span class="bfes-stamp is-' . esc_attr( $st ) . '">' . esc_html( $label[ $st ] ) . '</span></div></li>';
		}
		echo '</ul></form>';
		if ( $q->max_num_pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $q->max_num_pages ) ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</div>';
	}

	/** Bulk actions of the events list: publish, switch to draft, move to trash. */
	public function bulk() {
		check_admin_referer( 'bfes_bulk' );
		$action = isset( $_POST['bulk'] ) ? sanitize_key( wp_unslash( $_POST['bulk'] ) ) : '';
		$ids    = isset( $_POST['ids'] ) ? wp_parse_id_list( wp_unslash( $_POST['ids'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_parse_id_list() keeps positive integers only.
		$done   = 0;
		foreach ( $ids as $id ) {
			if ( BFES_Events::TYPE !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			if ( 'trash' === $action && current_user_can( 'delete_post', $id ) ) {
				$done += wp_trash_post( $id ) ? 1 : 0;
			} elseif ( 'publish' === $action && current_user_can( 'publish_posts' ) && get_post_meta( $id, '_bfes_start', true ) ) {
				$done += wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) ) ? 1 : 0;
			} elseif ( 'draft' === $action ) {
				$done += wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ) ? 1 : 0;
			}
		}
		wp_safe_redirect( self::url( 'bfes-events', array( 'bulk' => $action, 'done' => $done ) ) );
		exit;
	}

	/** Copies an event (details, poster, categories, ticket types without sales) as a draft. */
	public function duplicate() {
		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'bfes_duplicate_' . $id );
		$src = get_post( $id );
		if ( ! $src || BFES_Events::TYPE !== $src->post_type || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
		/* translators: %s: event title. */
		$new = wp_insert_post( array( 'post_type' => BFES_Events::TYPE, 'post_status' => 'draft', 'post_title' => sprintf( __( '%s (copy)', 'artistlab-event-tickets-check-in' ), $src->post_title ), 'post_content' => $src->post_content, 'post_excerpt' => $src->post_excerpt ) );
		if ( ! $new || is_wp_error( $new ) ) {
			wp_die( esc_html__( 'Sorry, the copy could not be made.', 'artistlab-event-tickets-check-in' ) );
		}
		foreach ( array_merge( array_keys( BFES_Events::META ), array( '_thumbnail_id', '_bfes_mode', '_bfes_online_url', '_bfes_contact', '_bfes_programme', '_bfes_faq', '_bfes_questions', '_bfes_repeat', '_bfes_gallery', '_bfes_venue_photos', '_bfes_video', '_bfes_video_url', '_bfes_terms', '_bfes_terms_versions', '_bfes_speakers', '_bfes_organisers', '_bfes_template', '_bfes_meta_pixel', '_bfes_gtag_ids' ) ) as $k ) {
			$v = get_post_meta( $id, $k, true );
			if ( '' !== $v ) {
				update_post_meta( $new, $k, wp_slash( $v ) ); // As stored (update_post_meta() unslashes).
			}
		}
		wp_set_object_terms( $new, wp_get_object_terms( $id, BFES_Events::TAXONOMY, array( 'fields' => 'ids' ) ), BFES_Events::TAXONOMY );
		$tz   = BFES_Events::timezone( $id );
		$rows = array();
		foreach ( BFES_Ticket_Types::for_event( $id ) as $r ) {
			$rows[] = array( 'name' => $r->name, 'description' => $r->description, 'price' => number_format( $r->price_cents / 100, 2, '.', '' ), 'capacity' => null === $r->capacity ? '' : (int) $r->capacity, 'sale_start' => BFES_Ticket_Types::local( $r->sale_start, $tz ), 'sale_end' => BFES_Ticket_Types::local( $r->sale_end, $tz ), 'min' => $r->min_per_order, 'max' => $r->max_per_order, 'approval' => ! empty( $r->approval ) );
		}
		BFES_Ticket_Types::save_for_event( $new, $rows, $tz );
		wp_safe_redirect( self::url( 'bfes-events', array( 'view' => 'draft', 'duplicated' => 1 ) ) );
		exit;
	}
}
