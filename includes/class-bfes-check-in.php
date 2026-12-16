<?php
/**
 * Check-in at the door.
 *
 *   POST /bfes/v1/check-in        { code, event }   code = what the QR code holds (the ticket address), the 40-character
 *                                                   secret, or the short code printed on the ticket ("ABCD-2345")
 *   POST /bfes/v1/check-in/undo   { ticket }        a mistaken check-in is taken back
 *   GET  /bfes/v1/check-in/stats  ?event=           checked in / valid tickets, and the latest check-ins
 *
 * Only people with the capability `bfes_check_in` (administrators, editors, the "Door staff" role). A ticket is
 * checked in once: two scanners at two doors scanning the same ticket at the same moment get "ok" and "already
 * checked in" (one atomic UPDATE), never two entries.
 *
 * Staff who open a ticket's link with any phone camera also get a "Check in" button on the ticket page.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Check_In {

	const CAP = 'bfes_check_in';

	public function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_bfes_ticket_check_in', array( __CLASS__, 'from_ticket_page' ) );
	}

	public static function allowed() {
		return current_user_can( self::CAP ) || current_user_can( 'manage_options' );
	}

	public static function routes() {
		$perm = array( __CLASS__, 'allowed' );
		register_rest_route( BFES_Rest::NS, '/check-in', array(
			'methods'             => 'POST',
			'permission_callback' => $perm,
			'callback'            => static function ( WP_REST_Request $r ) {
				return self::response( self::scan( (string) $r['code'], (int) $r['event'] ) );
			},
		) );
		register_rest_route( BFES_Rest::NS, '/check-in/undo', array(
			'methods'             => 'POST',
			'permission_callback' => $perm,
			'callback'            => static function ( WP_REST_Request $r ) {
				return self::response( self::undo( (int) $r['ticket'] ) );
			},
		) );
		register_rest_route( BFES_Rest::NS, '/check-in/stats', array(
			'methods'             => 'GET',
			'permission_callback' => $perm,
			'callback'            => static function ( WP_REST_Request $r ) {
				return self::response( self::stats( (int) $r['event'] ) );
			},
		) );
	}

	private static function response( $data ) {
		$res = new WP_REST_Response( $data );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/** The ticket a scanned text points to: ticket address, secret or short code. */
	public static function find( $code ) {
		global $wpdb;
		$code = trim( $code );
		if ( preg_match( '/bfes_ticket=([a-f0-9]{40})/i', $code, $m ) || preg_match( '/^([a-f0-9]{40})$/i', $code, $m ) ) {
			return BFES_Orders::ticket_by_secret( strtolower( $m[1] ) );
		}
		$short = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $code ) );
		if ( 8 !== strlen( $short ) ) {
			return null;
		}
		$t = BFES_Install::table( 'tickets' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE code = %s", substr( $short, 0, 4 ) . '-' . substr( $short, 4 ) ) ) ?: null; // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	/**
	 * @return array { result: ok|already|cancelled|wrong_event|not_found, message, ticket?, stats? }
	 */
	public static function scan( $code, $event_id = 0 ) {
		global $wpdb;
		$ticket = self::find( $code );
		$order  = $ticket ? BFES_Orders::get( (int) $ticket->order_id ) : null;
		if ( ! $ticket || ! $order || ! in_array( $order->status, array( BFES_Orders::COMPLETED, BFES_Orders::REFUNDED, BFES_Orders::CANCELLED ), true ) ) {
			return array( 'result' => 'not_found', 'message' => __( 'Not a ticket of this website.', 'artistlab-event-tickets-check-in' ) );
		}
		if ( $event_id && (int) $ticket->event_id !== $event_id ) {
			return array( 'result' => 'wrong_event', 'message' => sprintf( /* translators: %s: event. */ __( 'This ticket is for another event: %s', 'artistlab-event-tickets-check-in' ), get_the_title( (int) $ticket->event_id ) ), 'ticket' => self::public_ticket( $ticket ) );
		}
		if ( 'valid' !== $ticket->status || BFES_Orders::COMPLETED !== $order->status ) {
			return array( 'result' => 'cancelled', 'message' => __( 'This ticket was cancelled or refunded.', 'artistlab-event-tickets-check-in' ), 'ticket' => self::public_ticket( $ticket ), 'stats' => self::stats( (int) $ticket->event_id, false ) );
		}
		$t  = BFES_Install::table( 'tickets' );
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET checked_in_at = %s, checked_in_by = %d WHERE id = %d AND checked_in_at IS NULL AND status = 'valid'", gmdate( 'Y-m-d H:i:s' ), get_current_user_id(), (int) $ticket->id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$ticket = BFES_Orders::ticket_by_secret( $ticket->secret );
		if ( 1 === (int) $ok ) {
			do_action( 'bfes_ticket_checked_in', (int) $ticket->id );
			return array( 'result' => 'ok', 'message' => __( 'Welcome! Checked in.', 'artistlab-event-tickets-check-in' ), 'ticket' => self::public_ticket( $ticket ), 'stats' => self::stats( (int) $ticket->event_id, false ) );
		}
		return array( 'result' => 'already', 'message' => sprintf( /* translators: %s: time. */ __( 'Already checked in at %s.', 'artistlab-event-tickets-check-in' ), self::time( $ticket ) ), 'ticket' => self::public_ticket( $ticket ), 'stats' => self::stats( (int) $ticket->event_id, false ) );
	}

	public static function undo( $ticket_id ) {
		global $wpdb;
		$t = BFES_Install::table( 'tickets' );
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET checked_in_at = NULL, checked_in_by = 0 WHERE id = %d AND checked_in_at IS NOT NULL", $ticket_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$ticket = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $ticket_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( ! $ticket ) {
			return array( 'result' => 'not_found', 'message' => __( 'Not a ticket of this website.', 'artistlab-event-tickets-check-in' ) );
		}
		return array( 'result' => $n ? 'undone' : 'unchanged', 'message' => __( 'Check-in taken back.', 'artistlab-event-tickets-check-in' ), 'ticket' => self::public_ticket( $ticket ), 'stats' => self::stats( (int) $ticket->event_id, false ) );
	}

	/** Checked in / valid tickets of an event (0 = all), with the latest check-ins. */
	public static function stats( $event_id, $recent = true ) {
		global $wpdb;
		$t     = BFES_Install::table( 'tickets' );
		$where = $event_id ? $wpdb->prepare( 'event_id = %d AND ', $event_id ) : '';
		$row   = $wpdb->get_row( "SELECT COUNT(*) AS total, COUNT(checked_in_at) AS checked FROM {$t} WHERE {$where}status = 'valid'" ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$out   = array( 'event' => $event_id, 'total' => (int) $row->total, 'checked' => (int) $row->checked );
		if ( $recent ) {
			$rows          = $wpdb->get_results( "SELECT * FROM {$t} WHERE {$where}checked_in_at IS NOT NULL ORDER BY checked_in_at DESC, id DESC LIMIT 15" ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			$out['recent'] = array_map( array( __CLASS__, 'public_ticket' ), (array) $rows );
		}
		return $out;
	}

	private static function time( $ticket ) {
		if ( ! $ticket->checked_in_at ) {
			return '';
		}
		$ev = BFES_Events::get( (int) $ticket->event_id );
		return wp_date( 'H:i', strtotime( $ticket->checked_in_at . ' UTC' ), $ev ? new DateTimeZone( $ev['tz'] ) : null );
	}

	public static function public_ticket( $ticket ) {
		$tt = BFES_Ticket_Types::get( (int) $ticket->ticket_type_id );
		$by = (int) ( $ticket->checked_in_by ?? 0 ) ? get_userdata( (int) $ticket->checked_in_by ) : null;
		return array(
			'id'         => (int) $ticket->id,
			'code'       => $ticket->code,
			'name'       => $ticket->holder_name,
			'type'       => $tt ? $tt->name : '',
			'seat'       => (string) ( $ticket->seat ?? '' ),
			'event'      => get_the_title( (int) $ticket->event_id ),
			'event_id'   => (int) $ticket->event_id,
			'order'      => (int) $ticket->order_id,
			'status'     => $ticket->status,
			'checked_at' => self::time( $ticket ),
			'by'         => $by ? $by->display_name : '',
		);
	}

	/** "Check in" button on the ticket page (staff who scanned with their phone's camera). */
	public static function from_ticket_page() {
		$secret = isset( $_POST['ticket'] ) ? sanitize_key( wp_unslash( $_POST['ticket'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only names the nonce, which is checked on the next line.
		check_admin_referer( 'bfes_check_in_' . $secret );
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to check in tickets.', 'artistlab-event-tickets-check-in' ) );
		}
		$r = self::scan( $secret );
		wp_safe_redirect( add_query_arg( array( 'bfes_ticket' => $secret, 'checkin' => $r['result'] ), home_url( '/' ) ) );
		exit;
	}
}
