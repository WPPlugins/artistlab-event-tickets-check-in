<?php
/**
 * Stock that can't be oversold.
 *
 * Every change is ONE atomic UPDATE whose WHERE clause checks the stock, so two buyers can never both get the last
 * ticket, whatever the timing:
 *
 *   hold     held = held + n   only if sold + held + n <= capacity   (a buyer starts checking out)
 *   release  held = held - n   after the hold row is deleted          (gave up, or ran out after 15 minutes)
 *   confirm  held - n, sold + n                                       (paid; M2/M3)
 *
 * A hold's row is deleted before its count is given back, and only the request that deleted it gives it back, so a
 * hold is never released twice (for example by the cron and the buyer at the same moment).
 *
 * Limits against someone reserving everything: one connection may keep at most 3 checkouts and 30 tickets reserved
 * at a time; per ticket type the order limits apply.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Inventory {

	const HOLD_MINUTES      = 15;
	const MAX_HOLDS_CLIENT  = 3;
	const MAX_QTY_CLIENT    = 30;

	public function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'bfes_expire_holds', array( __CLASS__, 'expire' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedules( $s ) {
		$s['bfes_five_minutes'] = array( 'interval' => 300, 'display' => 'Every 5 minutes (ArtistLab Event Tickets)' );
		return $s;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'bfes_expire_holds' ) ) {
			wp_schedule_event( time() + 300, 'bfes_five_minutes', 'bfes_expire_holds' );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( 'bfes_expire_holds' );
	}

	/**
	 * Reserves tickets for a checkout, all or nothing.
	 *
	 * @param array  $items  [ ticket_type_id => qty, … ] (all of one event).
	 * @param string $client One-way code of the buyer's connection ('' = no per-client limit, for admin use).
	 * @param array  $extra  More about the choice, e.g. { seats: [ seat keys ] } for events with a seating plan
	 *                       (ArtistLab Event Tickets Pro checks and reserves them on the filters below).
	 * @return array|WP_Error { token, expires_at (unix), items: [ { ticket_type_id, qty } ] }
	 */
	public static function hold( array $items, $client = '', array $extra = array() ) {
		global $wpdb;
		$t = BFES_Install::table( 'ticket_types' );
		$h = BFES_Install::table( 'holds' );

		$want  = array();
		$event = 0;
		foreach ( $items as $id => $qty ) {
			$id  = (int) $id;
			$qty = (int) $qty;
			if ( $qty <= 0 ) {
				continue;
			}
			$row = BFES_Ticket_Types::get( $id );
			if ( ! $row || 'active' !== $row->status ) {
				return new WP_Error( 'bfes_ticket', __( 'This ticket type is not available.', 'artistlab-event-tickets-check-in' ), array( 'status' => 404, 'ticket_type_id' => $id ) );
			}
			if ( $event && (int) $row->event_id !== $event ) {
				return new WP_Error( 'bfes_mixed', __( 'Tickets for one event at a time, please.', 'artistlab-event-tickets-check-in' ), array( 'status' => 400 ) );
			}
			$event = (int) $row->event_id;
			$ev    = BFES_Events::get( $event );
			if ( ! $ev || 'publish' !== get_post_status( $event ) || ( '' !== $client && post_password_required( $event ) ) ) { // A password-protected event: only for those who entered it.
				return new WP_Error( 'bfes_event', __( 'This event is not available.', 'artistlab-event-tickets-check-in' ), array( 'status' => 404 ) );
			}
			$state = BFES_Ticket_Types::state( $row, $ev['end'] ? $ev['end']->getTimestamp() : null );
			if ( BFES_Ticket_Types::ENDED === $state || BFES_Ticket_Types::NOT_STARTED === $state ) {
				return new WP_Error( 'bfes_not_on_sale', sprintf( /* translators: %s: ticket type */ __( '%s is not on sale right now.', 'artistlab-event-tickets-check-in' ), $row->name ), array( 'status' => 409, 'ticket_type_id' => $id ) );
			}
			if ( $qty < (int) $row->min_per_order || $qty > (int) $row->max_per_order ) {
				return new WP_Error( 'bfes_qty', sprintf( /* translators: 1: ticket type, 2: min, 3: max */ __( '%1$s: choose between %2$d and %3$d tickets.', 'artistlab-event-tickets-check-in' ), $row->name, $row->min_per_order, $row->max_per_order ), array( 'status' => 400, 'ticket_type_id' => $id ) );
			}
			$want[ $id ] = $qty;
		}
		if ( ! $want ) {
			return new WP_Error( 'bfes_empty', __( 'Please choose at least one ticket.', 'artistlab-event-tickets-check-in' ), array( 'status' => 400 ) );
		}
		$check = apply_filters( 'bfes_hold_validate', true, $want, $extra, $event ); // Seats: chosen for each seated ticket?
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		if ( '' !== $client ) {
			$active = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(DISTINCT token) AS holds, COALESCE(SUM(qty), 0) AS qty FROM {$h} WHERE client = %s AND expires_at > %s", $client, gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			if ( (int) $active->holds >= self::MAX_HOLDS_CLIENT || (int) $active->qty + array_sum( $want ) > self::MAX_QTY_CLIENT ) {
				return new WP_Error( 'bfes_too_many', __( 'You have tickets reserved in other checkouts already. Finish or cancel those first, or try again in 15 minutes.', 'artistlab-event-tickets-check-in' ), array( 'status' => 429 ) );
			}
		}

		$done = array();
		foreach ( $want as $id => $qty ) {
			$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET held = held + %d WHERE id = %d AND status = 'active' AND (capacity IS NULL OR sold + held + %d <= capacity)", $qty, $id, $qty ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			if ( 1 !== (int) $ok ) {
				foreach ( $done as $did => $dq ) { // All or nothing: give back what this request took.
					$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET held = held - %d WHERE id = %d AND held >= %d", $dq, $did, $dq ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
				}
				$row = BFES_Ticket_Types::get( $id );
				return new WP_Error( 'bfes_sold_out', sprintf( /* translators: %s: ticket type */ __( 'Sorry, not enough %s tickets are left.', 'artistlab-event-tickets-check-in' ), $row ? $row->name : '' ), array( 'status' => 409, 'ticket_type_id' => $id, 'left' => $row ? BFES_Ticket_Types::available( $row ) : 0 ) );
			}
			$done[ $id ] = $qty;
		}

		$token   = bin2hex( random_bytes( 20 ) );
		$minutes = ! empty( $extra['minutes'] ) ? (int) $extra['minutes'] : (int) apply_filters( 'bfes_hold_minutes', self::HOLD_MINUTES ); // Waiting list invitations keep longer.
		$expires = time() + max( 1, $minutes ) * 60;
		$now     = gmdate( 'Y-m-d H:i:s' );
		$took    = apply_filters( 'bfes_hold_reserve', true, $token, $done, $extra, $event, $expires ); // Seats: one buyer each.
		if ( is_wp_error( $took ) ) {
			foreach ( $done as $did => $dq ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET held = held - %d WHERE id = %d AND held >= %d", $dq, $did, $dq ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			}
			return $took;
		}
		foreach ( $done as $id => $qty ) {
			$wpdb->insert( $h, array( 'token' => $token, 'ticket_type_id' => $id, 'qty' => $qty, 'client' => (string) $client, 'expires_at' => gmdate( 'Y-m-d H:i:s', $expires ), 'created_at' => $now ) ); // phpcs:ignore WordPress.DB
		}
		return array(
			'token'      => $token,
			'expires_at' => $expires,
			'items'      => array_map( static function ( $id, $qty ) { return array( 'ticket_type_id' => (int) $id, 'qty' => (int) $qty ); }, array_keys( $done ), $done ),
		);
	}

	/** The rows of a hold that hasn't run out, or []. */
	public static function get_hold( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{40}$/', $token ) ) {
			return array();
		}
		$h = BFES_Install::table( 'holds' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$h} WHERE token = %s AND expires_at > %s", $token, gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	/** Gives a checkout's reserved tickets back. @return int Tickets released. */
	public static function release( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{40}$/', $token ) ) {
			return 0;
		}
		$h    = BFES_Install::table( 'holds' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$h} WHERE token = %s", $token ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$n    = 0;
		foreach ( $rows as $row ) {
			$n += self::release_row( $row );
		}
		do_action( 'bfes_hold_released', $token );
		return $n;
	}

	/**
	 * Turns a hold into sold tickets (when the order is paid). If the hold ran out meanwhile, the tickets are sold
	 * anyway when there is still stock; otherwise the item comes back as not confirmed, to refund.
	 *
	 * @param array $items [ ticket_type_id => qty ] the order needs (from the order, not from the hold).
	 * @return array { confirmed: [id => qty], missing: [id => qty] }
	 */
	public static function confirm( $token, array $items ) {
		global $wpdb;
		$t    = BFES_Install::table( 'ticket_types' );
		$h    = BFES_Install::table( 'holds' );
		$held = array();
		if ( is_string( $token ) && preg_match( '/^[a-f0-9]{40}$/', $token ) ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$h} WHERE token = %s", $token ) ) as $row ) { // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
				// Whoever deletes the row owns its count: here it moves from held to sold.
				if ( 1 === (int) $wpdb->delete( $h, array( 'id' => (int) $row->id ) ) ) { // phpcs:ignore WordPress.DB
					$held[ (int) $row->ticket_type_id ] = ( $held[ (int) $row->ticket_type_id ] ?? 0 ) + (int) $row->qty;
				}
			}
		}
		$out = array( 'confirmed' => array(), 'missing' => array() );
		foreach ( $items as $id => $qty ) {
			$id   = (int) $id;
			$qty  = (int) $qty;
			$from = min( $qty, $held[ $id ] ?? 0 );
			if ( $from > 0 ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET held = held - %d, sold = sold + %d WHERE id = %d AND held >= %d", $from, $from, $id, $from ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
				$held[ $id ] -= $from;
			}
			$rest = $qty - $from;
			if ( $rest > 0 ) { // The hold ran out: sell from what is left, if anything.
				$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET sold = sold + %d WHERE id = %d AND (capacity IS NULL OR sold + held + %d <= capacity)", $rest, $id, $rest ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
				if ( 1 !== (int) $ok ) {
					$out['missing'][ $id ] = $rest;
				}
			}
			$out['confirmed'][ $id ] = $qty - ( $out['missing'][ $id ] ?? 0 );
		}
		foreach ( $held as $id => $left ) { // Held but not ordered: give back.
			if ( $left > 0 ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET held = held - %d WHERE id = %d AND held >= %d", $left, $id, $left ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			}
		}
		return $out;
	}

	/** Releases holds that ran out (cron, every 5 minutes). @return int Tickets released. */
	public static function expire() {
		global $wpdb;
		$h    = BFES_Install::table( 'holds' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$h} WHERE expires_at <= %s ORDER BY id ASC LIMIT 1000", gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$n    = 0;
		foreach ( $rows as $row ) {
			$n += self::release_row( $row );
		}
		return $n;
	}

	private static function release_row( $row ) {
		global $wpdb;
		$t = BFES_Install::table( 'ticket_types' );
		$h = BFES_Install::table( 'holds' );
		if ( 1 !== (int) $wpdb->delete( $h, array( 'id' => (int) $row->id ) ) ) { // phpcs:ignore WordPress.DB
			return 0; // Someone else released or confirmed it.
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET held = held - %d WHERE id = %d AND held >= %d", (int) $row->qty, (int) $row->ticket_type_id, (int) $row->qty ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		return (int) $row->qty;
	}

	/** One-way code of the connection, so no IP address is stored. */
	public static function client() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = (string) filter_var( $ip, FILTER_VALIDATE_IP );
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 24 );
	}
}
