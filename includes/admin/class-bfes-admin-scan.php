<?php
/**
 * Event Tickets → Check-in: the ticket scanner for the door. Works on a phone or tablet with its camera, in the
 * browser (no app): the phone reads the QR code (the browser's own QR reader where there is one, else the bundled
 * jsQR), the ticket is checked in at once, and the screen turns green, amber or red with a sound and vibration.
 * The short code on the ticket can be typed instead. Counter of checked in / valid tickets, latest check-ins, undo.
 *
 * Door staff ("Door staff" role) see only this screen and land on it after logging in.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_Scan {

	const PAGE = 'bfes-scan';

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 12 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 10, 3 );
		add_action( 'admin_init', array( __CLASS__, 'door_staff_only_scan' ) );
	}

	/** Door staff: only the scanner (and their profile). */
	private static function door_only( $user = null ) {
		$user = $user ?: wp_get_current_user();
		return $user && $user->exists() && user_can( $user, BFES_Check_In::CAP ) && ! user_can( $user, 'edit_posts' );
	}

	public static function login_redirect( $to, $requested, $user ) {
		return ( $user instanceof WP_User && self::door_only( $user ) ) ? BFES_Admin::url( self::PAGE ) : $to;
	}

	public static function door_staff_only_scan() {
		if ( wp_doing_ajax() || ! self::door_only() ) {
			return;
		}
		global $pagenow;
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'index.php' === $pagenow || ( 'admin.php' === $pagenow && self::PAGE !== $page ) ) {
			wp_safe_redirect( BFES_Admin::url( self::PAGE ) );
			exit;
		}
	}

	public function menu() {
		if ( ! self::door_only() ) {
			add_submenu_page( BFES_Admin::SLUG, __( 'Check-in', 'artistlab-event-tickets-check-in' ), __( 'Check-in', 'artistlab-event-tickets-check-in' ), BFES_Check_In::CAP, self::PAGE, array( $this, 'page' ) );
		} else {
			// Door staff have no main plugin menu (it needs edit_posts): their own entry, where that menu would be.
			add_menu_page( __( 'Check-in', 'artistlab-event-tickets-check-in' ), __( 'Check-in', 'artistlab-event-tickets-check-in' ), BFES_Check_In::CAP, self::PAGE, array( $this, 'page' ), 'dashicons-tickets-alt', 26 );
		}
	}

	/** Events for the picker: those running now or still to come first, then the last few that are over. */
	private static function events() {
		// Over for less than 30 days, or still to come (repeating events have many dates).
		$posts = get_posts( array( 'post_type' => BFES_Events::TYPE, 'post_status' => array( 'publish', 'private' ), 'numberposts' => 100, 'meta_key' => '_bfes_start', 'orderby' => 'meta_value_num', 'order' => 'ASC', 'suppress_filters' => false, 'meta_query' => array( array( 'key' => '_bfes_end', 'value' => time() - 30 * DAY_IN_SECONDS, 'compare' => '>=', 'type' => 'NUMERIC' ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- events sorted by start date, at most 100.
		$now   = time();
		$soon  = array();
		$over  = array();
		foreach ( $posts as $p ) {
			$ev = BFES_Events::get( $p->ID );
			if ( ! $ev ) {
				continue;
			}
			$when = BFES_Events::when( $ev );
			$item = array( 'id' => $p->ID, 'label' => $ev['title'] . ( '' !== $when['date'] ? ' · ' . $when['date'] : '' ), 'today' => $ev['start'] && abs( $ev['start']->getTimestamp() - $now ) < DAY_IN_SECONDS );
			if ( $ev['past'] ) {
				array_unshift( $over, $item );
			} else {
				$soon[] = $item;
			}
		}
		return array_merge( $soon, array_slice( $over, 0, 10 ) );
	}

	public function assets() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( self::PAGE !== $page ) {
			return;
		}
		wp_enqueue_style( 'bfes-admin', plugins_url( 'assets/admin.css', BFES_FILE ), array(), BFES_VERSION );
		wp_enqueue_script( 'bfes-scan', plugins_url( 'assets/scan.js', BFES_FILE ), array(), BFES_VERSION, true );
		wp_localize_script( 'bfes-scan', 'BFES_SCAN', array(
			'api'   => esc_url_raw( rest_url( BFES_Rest::NS . '/' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'jsqr'  => plugins_url( 'assets/vendor/jsqr/jsQR.js', BFES_FILE ) . '?ver=1.4.0',
			'i18n'  => array(
				'start'      => __( 'Start the camera', 'artistlab-event-tickets-check-in' ),
				'stop'       => __( 'Stop the camera', 'artistlab-event-tickets-check-in' ),
				'aim'        => __( 'Hold the QR code inside the frame', 'artistlab-event-tickets-check-in' ),
				'noCamera'   => __( 'The camera could not be started. Allow camera access for this site in the browser, or type the code below.', 'artistlab-event-tickets-check-in' ),
				'needHttps'  => __( 'The camera only works on https:// addresses. Type the code below instead.', 'artistlab-event-tickets-check-in' ),
				'checking'   => __( 'Checking…', 'artistlab-event-tickets-check-in' ),
				'error'      => __( 'No connection. Check the internet and scan again.', 'artistlab-event-tickets-check-in' ),
				'undo'       => __( 'Undo', 'artistlab-event-tickets-check-in' ),
				'undone'     => __( 'Check-in taken back.', 'artistlab-event-tickets-check-in' ),
				/* translators: 1: checked in, 2: valid tickets. */
				'of'         => __( '%1$d of %2$d checked in', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: name of the staff member. */
				'by'         => __( 'by %s', 'artistlab-event-tickets-check-in' ),
				'none'       => __( 'No one checked in yet.', 'artistlab-event-tickets-check-in' ),
				'nobody'     => __( 'Nobody found with that name.', 'artistlab-event-tickets-check-in' ),
				'checkIn'    => __( 'Check in', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: time. */
				'inAt'       => __( 'In at %s', 'artistlab-event-tickets-check-in' ),
				'notValid'   => __( 'Not valid', 'artistlab-event-tickets-check-in' ),
				'titles'     => array(
					'ok'          => __( 'Let in', 'artistlab-event-tickets-check-in' ),
					'already'     => __( 'Already used', 'artistlab-event-tickets-check-in' ),
					'cancelled'   => __( 'Not valid', 'artistlab-event-tickets-check-in' ),
					'wrong_event' => __( 'Wrong event', 'artistlab-event-tickets-check-in' ),
					'not_found'   => __( 'Unknown ticket', 'artistlab-event-tickets-check-in' ),
				),
			),
		) );
	}

	public function page() {
		if ( ! BFES_Check_In::allowed() ) {
			return;
		}
		$events = self::events();
		$pick   = 0;
		foreach ( $events as $e ) {
			if ( $e['today'] ) {
				$pick = $e['id'];
				break;
			}
		}
		$pick = $pick ?: ( $events ? $events[0]['id'] : 0 );
		echo '<div class="wrap bfes-admin bfes-scan" id="bfes-scan"><div class="bfes-scan-head"><h1>' . esc_html__( 'Check-in', 'artistlab-event-tickets-check-in' ) . '</h1>';
		echo '<label class="bfes-scan-event"><span>' . esc_html__( 'Event', 'artistlab-event-tickets-check-in' ) . '</span><select class="bfes-in" data-event>';
		foreach ( $events as $e ) {
			echo '<option value="' . (int) $e['id'] . '"' . selected( $pick, $e['id'], false ) . '>' . esc_html( $e['label'] ) . '</option>';
		}
		echo '<option value="0"' . selected( $pick, 0, false ) . '>' . esc_html__( 'All events', 'artistlab-event-tickets-check-in' ) . '</option></select></label>';
		echo '<button type="button" class="bfes-btn-line bfes-scan-full" data-full>' . esc_html__( 'Full screen', 'artistlab-event-tickets-check-in' ) . '</button></div><hr class="wp-header-end">';
		echo '<div class="bfes-scan-grid"><div class="bfes-scan-left">';
		echo '<div class="bfes-scan-count"><p><strong data-checked>0</strong><span>/</span><span data-total>0</span></p><div class="bfes-scan-bar"><i data-bar></i></div><small data-of></small></div>';
		echo '<div class="bfes-scan-cam" data-cam><video playsinline muted data-video></video><div class="bfes-scan-frame" aria-hidden="true"><i></i><i></i><i></i><i></i></div>'
			. '<div class="bfes-scan-idle" data-idle><span class="dashicons dashicons-camera" aria-hidden="true"></span><button type="button" class="bfes-btn-ink" data-start>' . esc_html__( 'Start the camera', 'artistlab-event-tickets-check-in' ) . '</button><p data-camnote></p></div>'
			. '<div class="bfes-scan-tools" data-tools hidden><button type="button" data-torch hidden><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Light', 'artistlab-event-tickets-check-in' ) . '</span></button><button type="button" data-stop>' . esc_html__( 'Stop the camera', 'artistlab-event-tickets-check-in' ) . '</button></div></div>';
		echo '<form class="bfes-scan-type" data-type><label for="bfes-scan-code">' . esc_html__( 'Or type the code on the ticket', 'artistlab-event-tickets-check-in' ) . '</label><div><input id="bfes-scan-code" class="bfes-in" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="ABCD-2345" maxlength="200"><button type="submit" class="bfes-btn-ink">' . esc_html__( 'Check', 'artistlab-event-tickets-check-in' ) . '</button></div></form>';
		echo '<form class="bfes-scan-find" data-find role="search"><label for="bfes-scan-name">' . esc_html__( 'Find a name (guest list, forgotten ticket)', 'artistlab-event-tickets-check-in' ) . '</label><input type="search" id="bfes-scan-name" class="bfes-in" autocomplete="off" placeholder="' . esc_attr__( 'Name, list or code', 'artistlab-event-tickets-check-in' ) . '" maxlength="80"></form><ul class="bfes-scan-names" data-names aria-live="polite"></ul>';
		echo '</div><div class="bfes-scan-right"><div class="bfes-scan-result is-idle" data-result role="status" aria-live="assertive"><p class="bfes-scan-result__title">' . esc_html__( 'Ready', 'artistlab-event-tickets-check-in' ) . '</p><p class="bfes-scan-result__msg">' . esc_html__( 'Scan a ticket: the result shows here.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
		echo '<section class="bfes-scan-recent"><h2>' . esc_html__( 'Latest check-ins', 'artistlab-event-tickets-check-in' ) . '</h2><ol data-recent></ol></section>';
		echo '<p class="bfes-scan-help">' . esc_html__( 'Tip: give helpers at the door their own login with the role "Door staff": they see only this screen. Scanning a ticket with a phone\'s normal camera also works for staff who are logged in: the ticket page then has a "Check in" button.', 'artistlab-event-tickets-check-in' ) . '</p>';
		echo '</div></div></div>';
	}
}
