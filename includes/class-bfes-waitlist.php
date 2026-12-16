<?php
/**
 * Waiting list for sold-out tickets.
 *
 *   join      a sold-out ticket on the tickets page: name, email, how many → status "waiting" and a confirmation
 *             email with a link to leave the list
 *   invite    when places are free again (refund, cancelled ticket, a reservation that ran out, more stock), the first
 *             in line for that ticket gets the places reserved for a few hours (Settings: 24) and an email with a
 *             link straight to the checkout → "invited"; if they do not book in time → "expired" and the next one
 *             is invited. Tickets with seats (ArtistLab Event Tickets Pro) are not reserved: those people are told places are
 *             free again → "notified".
 *   booked    an order from the invitation's reservation
 *   left      they left the list (link in every email)
 *
 * Runs on the 5-minute schedule of ArtistLab Event Tickets and right after a refund.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Waitlist {

	const STATES = array( 'waiting', 'invited', 'notified', 'booked', 'expired', 'left' );

	public function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'bfes_expire_holds', array( __CLASS__, 'tick' ), 20 );
		add_action( 'bfes_order_refunded', array( __CLASS__, 'after_refund' ), 30 );
		add_action( 'bfes_order_completed', array( __CLASS__, 'booked' ) );
		add_action( 'bfes_hold_released', array( __CLASS__, 'released' ) );
		add_action( 'template_redirect', array( __CLASS__, 'leave_link' ), 1 );
		add_filter( 'bfes_event_tickets_response', array( __CLASS__, 'tickets_response' ), 20, 2 );
	}

	public static function table() {
		return BFES_Install::table( 'waitlist' );
	}

	public static function on() {
		return (bool) get_option( 'bfes_waitlist', 1 );
	}

	public static function tickets_response( array $out, $ev ) {
		$out['waitlist'] = self::on() && empty( $ev['past'] );
		return $out;
	}

	/* ------------------------------------------------------------------ join */

	public static function routes() {
		register_rest_route( BFES_Rest::NS, '/events/(?P<id>\d+)/waitlist', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'join' ) ) );
	}

	private static function reply( $data, $status = 200 ) {
		$res = new WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}

	public static function join( WP_REST_Request $r ) {
		$err = static function ( $code, $msg, $status = 400 ) { return self::reply( array( 'code' => $code, 'message' => $msg ), $status ); };
		$ev  = BFES_Events::get( (int) $r['id'] );
		// A password-protected event: only for those who entered its password (as for booking).
		if ( ! $ev || 'publish' !== get_post_status( $ev['id'] ) || post_password_required( $ev['id'] ) || $ev['past'] || ! self::on() ) {
			return $err( 'bfes_waitlist_off', __( 'There is no waiting list for this event.', 'artistlab-event-tickets-check-in' ), 404 );
		}
		$tt = BFES_Ticket_Types::get( (int) $r['ticket_type'] );
		if ( ! $tt || (int) $tt->event_id !== $ev['id'] ) {
			return $err( 'bfes_waitlist_type', __( 'Please choose a ticket.', 'artistlab-event-tickets-check-in' ) );
		}
		if ( BFES_Ticket_Types::SOLD_OUT !== BFES_Ticket_Types::state( $tt, $ev['end'] ? $ev['end']->getTimestamp() : null ) ) {
			return $err( 'bfes_waitlist_available', __( 'This ticket is not sold out: you can book it right away.', 'artistlab-event-tickets-check-in' ), 409 );
		}
		$email = sanitize_email( (string) $r['email'] );
		$name  = mb_substr( sanitize_text_field( (string) $r['name'] ), 0, 190 );
		if ( ! is_email( $email ) ) {
			return $err( 'bfes_waitlist_email', __( 'Please enter a valid email address.', 'artistlab-event-tickets-check-in' ) );
		}
		if ( '' === $name ) {
			return $err( 'bfes_waitlist_name', __( 'Please enter your name.', 'artistlab-event-tickets-check-in' ) );
		}
		$qty = max( (int) $tt->min_per_order, min( (int) $tt->max_per_order, max( 1, (int) $r['qty'] ) ) );
		// No more than 5 sign-ups per connection and hour.
		$key = 'bfes_wl_' . BFES_Inventory::client();
		$n   = (int) get_transient( $key );
		if ( $n >= 5 ) {
			return $err( 'bfes_too_many', __( 'Too many sign-ups from here. Please try again later.', 'artistlab-event-tickets-check-in' ), 429 );
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		global $wpdb;
		$t   = self::table();
		$was = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE ticket_type_id = %d AND email = %s AND status IN ('waiting','invited','notified')", (int) $tt->id, $email ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( ! $was ) {
			$wpdb->insert( $t, array( 'event_id' => $ev['id'], 'ticket_type_id' => (int) $tt->id, 'name' => $name, 'email' => $email, 'qty' => $qty, 'status' => 'waiting', 'token' => bin2hex( random_bytes( 16 ) ), 'locale' => determine_locale(), 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB
			$was = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $wpdb->insert_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			self::mail_joined( $was );
			do_action( 'bfes_waitlist_joined', $was ); // ArtistLab Event Tickets Pro: webhooks.
		}
		$pos = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE ticket_type_id = %d AND status = 'waiting' AND id <= %d", (int) $tt->id, (int) $was->id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		return self::reply( array( 'ok' => true, 'position' => max( 1, $pos ), 'message' => __( 'You\'re on the waiting list. We\'ll email you as soon as a place is free.', 'artistlab-event-tickets-check-in' ) ), 201 );
	}

	/* ------------------------------------------------------------------ invite */

	public static function tick() {
		global $wpdb;
		$t   = self::table();
		$now = gmdate( 'Y-m-d H:i:s' );
		// Invitations that ran out: give the places back (if the reservation is still there) and move on.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'invited' AND expires_at <= %s", $now ) ) as $row ) { // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			if ( 1 === (int) $wpdb->update( $t, array( 'status' => 'expired' ), array( 'id' => (int) $row->id, 'status' => 'invited' ) ) && '' !== $row->hold_token ) { // phpcs:ignore WordPress.DB
				BFES_Inventory::release( $row->hold_token );
			}
		}
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT event_id FROM {$t} WHERE status = 'waiting'" ) as $event_id ) { // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			self::process( (int) $event_id );
		}
	}

	public static function after_refund( $order_id ) {
		$o = BFES_Orders::get( (int) $order_id );
		if ( $o ) {
			self::process( (int) $o->event_id );
		}
	}

	/** Invites the first in line for each ticket that has places again. @return int invitations sent */
	public static function process( $event_id ) {
		if ( ! self::on() ) {
			return 0;
		}
		$ev = BFES_Events::get( $event_id );
		if ( ! $ev || $ev['past'] || 'publish' !== get_post_status( $event_id ) ) {
			return 0;
		}
		global $wpdb;
		$t     = self::table();
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE event_id = %d AND status = 'waiting' ORDER BY id ASC LIMIT 50", $event_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$hours = (int) get_option( 'bfes_waitlist_hours', 24 );
		$sent  = 0;
		foreach ( $rows as $row ) {
			$tt = BFES_Ticket_Types::get( (int) $row->ticket_type_id );
			if ( ! $tt || in_array( BFES_Ticket_Types::state( $tt, $ev['end'] ? $ev['end']->getTimestamp() : null ), array( BFES_Ticket_Types::ENDED, BFES_Ticket_Types::NOT_STARTED ), true ) ) {
				continue;
			}
			$left = BFES_Ticket_Types::available( $tt );
			if ( null !== $left && $left < (int) $row->qty ) {
				continue; // Not enough for them yet; someone after them who wants fewer may fit.
			}
			$hold = BFES_Inventory::hold( array( (int) $tt->id => (int) $row->qty ), '', array( 'minutes' => $hours * 60, 'waitlist' => (int) $row->id ) );
			if ( is_wp_error( $hold ) ) {
				if ( 0 === strpos( $hold->get_error_code(), 'bfes_seat' ) ) { // Seats are chosen by the buyer: tell them, no reservation.
					if ( 1 === (int) $wpdb->update( $t, array( 'status' => 'notified', 'invited_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $row->id, 'status' => 'waiting' ) ) ) { // phpcs:ignore WordPress.DB
						self::mail_invited( $row, null, $ev );
						$sent++;
					}
				}
				continue;
			}
			$ok = $wpdb->update( $t, array( 'status' => 'invited', 'hold_token' => $hold['token'], 'invited_at' => gmdate( 'Y-m-d H:i:s' ), 'expires_at' => gmdate( 'Y-m-d H:i:s', (int) $hold['expires_at'] ) ), array( 'id' => (int) $row->id, 'status' => 'waiting' ) ); // phpcs:ignore WordPress.DB
			if ( 1 !== (int) $ok ) {
				BFES_Inventory::release( $hold['token'] ); // Someone else handled this one meanwhile.
				continue;
			}
			$row->hold_token = $hold['token'];
			$row->expires_at = gmdate( 'Y-m-d H:i:s', (int) $hold['expires_at'] );
			self::mail_invited( $row, $hold, $ev );
			$sent++;
		}
		return $sent;
	}

	public static function booked( $order_id ) {
		$o = BFES_Orders::get( (int) $order_id );
		if ( ! $o || '' === (string) $o->hold_token ) {
			return;
		}
		global $wpdb;
		$wpdb->update( self::table(), array( 'status' => 'booked', 'order_id' => (int) $o->id ), array( 'hold_token' => (string) $o->hold_token, 'status' => 'invited' ) ); // phpcs:ignore WordPress.DB
		// Bought on their own while waiting (same email, same event): off the list.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'booked', order_id = %d WHERE event_id = %d AND email = %s AND status IN ('waiting','notified')", (int) $o->id, (int) $o->event_id, (string) $o->buyer_email ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	/** The invitee let the reservation go (cancelled in the checkout): next one. */
	public static function released( $token ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE hold_token = %s AND status = 'invited'", (string) $token ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( $row && 1 === (int) $wpdb->update( self::table(), array( 'status' => 'expired' ), array( 'id' => (int) $row->id, 'status' => 'invited' ) ) ) { // phpcs:ignore WordPress.DB
			self::process( (int) $row->event_id );
		}
	}

	/* ------------------------------------------------------------------ leave */

	public static function leave_url( $row ) {
		return add_query_arg( 'bfes_waitlist_leave', $row->token, home_url( '/' ) );
	}

	/**
	 * The "leave the waiting list" link in the emails (?bfes_waitlist_leave=TOKEN). Opening it only shows a button;
	 * the button (a form with a nonce) takes the person off the list, so email scanners that open links don't.
	 * The 32-character token from the email says whose place it is.
	 */
	public static function leave_link() {
		$confirmed = false;
		$token     = '';
		if ( isset( $_POST['_bfes_wl_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_bfes_wl_nonce'] ) ), 'bfes_waitlist_leave' ) ) {
				$confirmed = true;
				$token     = isset( $_POST['bfes_waitlist_leave'] ) ? sanitize_key( wp_unslash( $_POST['bfes_waitlist_leave'] ) ) : '';
			}
		}
		if ( ! $confirmed ) {
			if ( empty( $_GET['bfes_waitlist_leave'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: shows the button below.
				return;
			}
			$token = sanitize_key( wp_unslash( $_GET['bfes_waitlist_leave'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: shows the button below.
		}
		$token = preg_replace( '/[^a-f0-9]/', '', $token );
		global $wpdb;
		$row = 32 === strlen( $token ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE token = %s', $token ) ) : null; // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix + a fixed name; the value goes through prepare().
		$ev  = $row ? BFES_Events::get( (int) $row->event_id ) : null;
		$for = $ev ? sprintf( /* translators: %s: event. */ __( 'You will get no more emails about places for %s.', 'artistlab-event-tickets-check-in' ), $ev['title'] ) : __( 'You will get no more emails about places for this event.', 'artistlab-event-tickets-check-in' );
		$link = $ev ? $ev['url'] : home_url( '/' );
		$text = $ev ? $ev['title'] : get_bloginfo( 'name' );
		nocache_headers();
		if ( ! $confirmed ) {
			wp_die(
				'<h1>' . esc_html__( 'Leave the waiting list?', 'artistlab-event-tickets-check-in' ) . '</h1><p>' . esc_html( $for ) . '</p>'
				. '<form method="post" action="' . esc_url( home_url( '/' ) ) . '">'
				. '<input type="hidden" name="_bfes_wl_nonce" value="' . esc_attr( wp_create_nonce( 'bfes_waitlist_leave' ) ) . '">'
				. '<input type="hidden" name="bfes_waitlist_leave" value="' . esc_attr( $token ) . '">'
				. '<p><button type="submit" class="button">' . esc_html__( 'Leave the waiting list', 'artistlab-event-tickets-check-in' ) . '</button></p></form>',
				esc_html__( 'Waiting list', 'artistlab-event-tickets-check-in' ),
				array( 'response' => 200, 'link_url' => esc_url( $link ), 'link_text' => esc_html( $text ) ) // wp_die() prints link_text as it is.
			);
		}
		if ( $row && in_array( $row->status, array( 'waiting', 'invited', 'notified' ), true ) ) {
			$wpdb->update( self::table(), array( 'status' => 'left' ), array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB
			if ( 'invited' === $row->status && '' !== $row->hold_token ) {
				BFES_Inventory::release( $row->hold_token );
				self::process( (int) $row->event_id );
			}
		}
		wp_die(
			'<h1>' . esc_html__( 'You left the waiting list', 'artistlab-event-tickets-check-in' ) . '</h1><p>' . esc_html( $for ) . '</p>',
			esc_html__( 'Waiting list', 'artistlab-event-tickets-check-in' ),
			array( 'response' => 200, 'link_url' => esc_url( $link ), 'link_text' => esc_html( $text ) ) // wp_die() prints link_text as it is.
		);
	}

	/* ------------------------------------------------------------------ emails */

	private static function in_locale( $row, $fn ) {
		$switched = $row->locale && function_exists( 'switch_to_locale' ) && switch_to_locale( $row->locale );
		$fn();
		if ( $switched ) {
			restore_previous_locale();
		}
	}

	private static function mail_joined( $row ) {
		self::in_locale( $row, static function () use ( $row ) {
			$ev = BFES_Events::get( (int) $row->event_id );
			$tt = BFES_Ticket_Types::get( (int) $row->ticket_type_id );
			/* translators: %s: event. */
			$subject = sprintf( __( 'You\'re on the waiting list for %s', 'artistlab-event-tickets-check-in' ), $ev['title'] );
			/* translators: %s: first name. */
			$hello = sprintf( __( 'Hi %s,', 'artistlab-event-tickets-check-in' ), strtok( $row->name, ' ' ) );
			/* translators: 1: number, 2: ticket name. */
			$what = sprintf( __( 'You are waiting for %1$d × %2$s. As soon as places are free, we email you and keep them for you for a while.', 'artistlab-event-tickets-check-in' ), (int) $row->qty, $tt ? $tt->name : '' );
			$body = BFES_Emails::p( $hello ) . BFES_Emails::p( $what ) . BFES_Emails::event_block( $ev, true )
				. BFES_Emails::p( '<a href="' . esc_url( self::leave_url( $row ) ) . '" style="color:#6e6e73">' . esc_html__( 'Leave the waiting list', 'artistlab-event-tickets-check-in' ) . '</a>', true );
			$text = $hello . "\n\n" . $what . "\n\n" . BFES_Emails::event_text( $ev, true ) . "\n" . __( 'Leave the waiting list', 'artistlab-event-tickets-check-in' ) . ': ' . self::leave_url( $row ) . "\n";
			BFES_Emails::send( $row->email, array( 'subject' => $subject, 'html' => BFES_Emails::layout( $subject, $body ), 'text' => $text, 'reply_to' => $ev['contact'] ) );
		} );
	}

	private static function mail_invited( $row, $hold, $ev ) {
		self::in_locale( $row, static function () use ( $row, $hold, $ev ) {
			$tt = BFES_Ticket_Types::get( (int) $row->ticket_type_id );
			/* translators: %s: event. */
			$subject = sprintf( __( 'A place for you: %s', 'artistlab-event-tickets-check-in' ), $ev['title'] );
			/* translators: %s: first name. */
			$hello = sprintf( __( 'Hi %s,', 'artistlab-event-tickets-check-in' ), strtok( $row->name, ' ' ) );
			if ( $hold ) {
				$until = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $hold['expires_at'] );
				/* translators: 1: number, 2: ticket, 3: date and time. */
				$what = sprintf( __( 'Good news: %1$d × %2$s are free again and reserved for you until %3$s. Book them before then; after that they go to the next person on the list.', 'artistlab-event-tickets-check-in' ), (int) $row->qty, $tt ? $tt->name : '', $until );
				$url  = add_query_arg( 'hold', $hold['token'], BFES_Settings::checkout_url() );
				$cta  = __( 'Book now', 'artistlab-event-tickets-check-in' );
			} else {
				/* translators: %s: ticket. */
				$what = sprintf( __( 'Good news: places for %s are free again. Choose yours soon: they are not reserved and go to whoever books first.', 'artistlab-event-tickets-check-in' ), $tt ? $tt->name : '' );
				$url  = $ev['tickets_url'];
				$cta  = __( 'Choose your seats', 'artistlab-event-tickets-check-in' );
			}
			$body = BFES_Emails::p( $hello ) . BFES_Emails::p( $what ) . BFES_Emails::button( $url, $cta ) . BFES_Emails::event_block( $ev, true )
				. BFES_Emails::p( '<a href="' . esc_url( self::leave_url( $row ) ) . '" style="color:#6e6e73">' . esc_html__( 'I don\'t need them any more', 'artistlab-event-tickets-check-in' ) . '</a>', true );
			$text = $hello . "\n\n" . $what . "\n\n" . $cta . ': ' . $url . "\n\n" . BFES_Emails::event_text( $ev, true ) . "\n" . __( 'Leave the waiting list', 'artistlab-event-tickets-check-in' ) . ': ' . self::leave_url( $row ) . "\n";
			BFES_Emails::send( $row->email, array( 'subject' => $subject, 'html' => BFES_Emails::layout( $subject, $body ), 'text' => $text, 'reply_to' => $ev['contact'] ) );
		} );
	}

	/* ------------------------------------------------------------------ admin and privacy helpers */

	/** @return object[] entries of an event, in line order. */
	public static function for_event( $event_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE event_id = %d ORDER BY id ASC', (int) $event_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	/** @return int[] event id => people waiting */
	public static function counts() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT event_id, COUNT(*) AS n FROM ' . self::table() . " WHERE status = 'waiting' GROUP BY event_id" ) as $r ) { // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			$out[ (int) $r->event_id ] = (int) $r->n;
		}
		return $out;
	}

	public static function by_email( $email ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE email = %s', (string) $email ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	public static function erase_email( $email ) {
		global $wpdb;
		return (int) $wpdb->delete( self::table(), array( 'email' => (string) $email ) ); // phpcs:ignore WordPress.DB
	}
}
