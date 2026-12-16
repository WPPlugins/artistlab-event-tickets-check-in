<?php
/**
 * Guest list and RSVP.
 *
 *   Requests  A free ticket type can need approval ("Approve each booking"): the booking becomes a request (order
 *             status "requested"). Its places are taken at once, so the event never fills beyond its stock while
 *             requests wait. Approve: the tickets are made and sent as for any booking. Decline: the places go back
 *             on sale (and to the waiting list), and the person gets a short email.
 *   Guest list  The organiser puts names on the list (Event Tickets → Guest list): name, optional email, +1s, which list
 *             (e.g. "DJ Rahul", "Press") and a note. Each entry gets tickets of the event's own "Guest list" ticket
 *             type, which is never on sale and has no stock limit; with an email they are sent the tickets.
 *   Door      Door staff find people by name in the scanner (no QR needed) and check them in.
 *   Can't come  Holders of free tickets can give their place back on the ticket page; it goes back on sale.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Guest_List {

	/** Status of the "Guest list" ticket type: never on sale, not edited with the other ticket types. */
	const STATUS = 'guestlist';

	public function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_bfes_cant_come', array( __CLASS__, 'cant_come_post' ) );
		add_action( 'admin_post_nopriv_bfes_cant_come', array( __CLASS__, 'cant_come_post' ) );
	}

	/* ------------------------------------------------------------------ requests */

	/** Does this order need the organiser's approval (one of its free ticket types asks for it)? */
	public static function needs_approval( array $items ) {
		foreach ( $items as $it ) {
			$tt = BFES_Ticket_Types::get( (int) ( is_array( $it ) ? $it['ticket_type_id'] : $it->ticket_type_id ) );
			if ( $tt && ! empty( $tt->approval ) && 0 === (int) $tt->price_cents ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A free order that needs approval: its places are taken now, the tickets come with the approval.
	 *
	 * @return true|WP_Error
	 */
	public static function request( $order_id ) {
		global $wpdb;
		$order = BFES_Orders::get( $order_id );
		if ( ! $order || BFES_Orders::PENDING !== $order->status ) {
			return true;
		}
		$items = array();
		foreach ( BFES_Orders::items( $order_id ) as $it ) {
			$items[ (int) $it->ticket_type_id ] = ( $items[ (int) $it->ticket_type_id ] ?? 0 ) + (int) $it->qty;
		}
		$res = BFES_Inventory::confirm( (string) $order->hold_token, $items );
		$o   = BFES_Install::table( 'orders' );
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( $res['missing'] ) {
			self::give_back( $res['confirmed'] );
			$wpdb->update( $o, array( 'status' => BFES_Orders::FAILED, 'updated_at' => $now ), array( 'id' => (int) $order_id ) ); // phpcs:ignore WordPress.DB
			return new WP_Error( 'bfes_sold_out', __( 'Sorry, these tickets sold out while you were checking out.', 'artistlab-event-tickets-check-in' ), array( 'status' => 409 ) );
		}
		$wpdb->update( $o, array( 'status' => BFES_Orders::REQUESTED, 'updated_at' => $now ), array( 'id' => (int) $order_id ) ); // phpcs:ignore WordPress.DB
		$order = BFES_Orders::get( $order_id );
		self::mail_requested( $order );
		do_action( 'bfes_order_requested', (int) $order_id );
		return true;
	}

	/** Approves a request: the tickets are made and sent. @return bool */
	public static function approve( $order_id ) {
		global $wpdb;
		$o   = BFES_Install::table( 'orders' );
		$now = gmdate( 'Y-m-d H:i:s' );
		$won = $wpdb->query( $wpdb->prepare( "UPDATE {$o} SET status = %s, paid_at = %s, updated_at = %s WHERE id = %d AND status = %s", BFES_Orders::COMPLETED, $now, $now, (int) $order_id, BFES_Orders::REQUESTED ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( 1 !== (int) $won ) {
			return false;
		}
		$order = BFES_Orders::get( $order_id );
		BFES_Orders::make_tickets_for( $order );
		do_action( 'bfes_tickets_made', $order );
		do_action( 'bfes_order_completed', (int) $order_id ); // The usual ticket emails.
		do_action( 'bfes_order_approved', (int) $order_id );
		return true;
	}

	/** Declines a request: its places go back on sale and the person is told. @return bool */
	public static function decline( $order_id, $reason = '' ) {
		global $wpdb;
		$o   = BFES_Install::table( 'orders' );
		$won = $wpdb->query( $wpdb->prepare( "UPDATE {$o} SET status = %s, updated_at = %s WHERE id = %d AND status = %s", BFES_Orders::DECLINED, gmdate( 'Y-m-d H:i:s' ), (int) $order_id, BFES_Orders::REQUESTED ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( 1 !== (int) $won ) {
			return false;
		}
		$order = BFES_Orders::get( $order_id );
		$back  = array();
		foreach ( BFES_Orders::items( $order_id ) as $it ) {
			$back[ (int) $it->ticket_type_id ] = ( $back[ (int) $it->ticket_type_id ] ?? 0 ) + (int) $it->qty;
		}
		self::give_back( $back );
		$reason = trim( sanitize_textarea_field( (string) $reason ) );
		if ( '' !== $reason ) {
			$wpdb->update( $o, array( 'admin_note' => $reason ), array( 'id' => (int) $order_id ) ); // phpcs:ignore WordPress.DB
		}
		self::mail_declined( $order, $reason );
		do_action( 'bfes_order_declined', (int) $order_id );
		self::waitlist( (int) $order->event_id );
		return true;
	}

	/** Sold places back on sale. @param array $by_type { ticket type id: places } */
	private static function give_back( array $by_type ) {
		global $wpdb;
		$t = BFES_Install::table( 'ticket_types' );
		foreach ( $by_type as $id => $n ) {
			if ( (int) $n > 0 ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET sold = GREATEST(sold - %d, 0) WHERE id = %d", (int) $n, (int) $id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			}
		}
	}

	/** Freed places go to the waiting list, when it is on. */
	private static function waitlist( $event_id ) {
		if ( class_exists( 'BFES_Waitlist' ) && BFES_Waitlist::on() ) {
			BFES_Waitlist::process( $event_id );
		}
	}

	/** Requests waiting for an answer (all events, or one). @return object[] */
	public static function requests( $event_id = 0 ) {
		global $wpdb;
		$o     = BFES_Install::table( 'orders' );
		$where = $event_id ? $wpdb->prepare( ' AND event_id = %d', (int) $event_id ) : '';
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$o} WHERE status = %s{$where} ORDER BY id ASC LIMIT 500", BFES_Orders::REQUESTED ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; $where is prepared above.
	}

	/** Number of requests waiting (for the menu bubble). */
	public static function waiting() {
		global $wpdb;
		$o = BFES_Install::table( 'orders' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$o} WHERE status = %s", BFES_Orders::REQUESTED ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	/* ------------------------------------------------------------------ the organiser's guest list */

	/** The event's "Guest list" ticket type, made when first needed. @return object|null */
	public static function ticket_type( $event_id, $make = true ) {
		foreach ( BFES_Ticket_Types::for_event( (int) $event_id, true ) as $t ) {
			if ( self::STATUS === $t->status ) {
				return $t;
			}
		}
		if ( ! $make ) {
			return null;
		}
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( BFES_Install::table( 'ticket_types' ), array( // phpcs:ignore WordPress.DB
			'event_id'      => (int) $event_id,
			'name'          => __( 'Guest list', 'artistlab-event-tickets-check-in' ),
			'price_cents'   => 0,
			'currency'      => BFES_Settings::currency(),
			'capacity'      => null,
			'min_per_order' => 1,
			'max_per_order' => 100,
			'sort_order'    => 999,
			'status'        => self::STATUS,
			'created_at'    => $now,
			'updated_at'    => $now,
		) );
		return BFES_Ticket_Types::get( (int) $wpdb->insert_id );
	}

	/**
	 * Puts someone on the guest list.
	 *
	 * @param array $in { name, email, guests (+1s, 0–20), list, note, send (email the tickets) }
	 * @return int|WP_Error The order id.
	 */
	public static function add( $event_id, array $in ) {
		global $wpdb;
		$ev = BFES_Events::get( (int) $event_id );
		if ( ! $ev ) {
			return new WP_Error( 'bfes_event', __( 'No such event.', 'artistlab-event-tickets-check-in' ) );
		}
		$name  = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) ( $in['name'] ?? '' ) ) ) );
		$email = strtolower( trim( sanitize_email( (string) ( $in['email'] ?? '' ) ) ) );
		if ( '' === $name ) {
			return new WP_Error( 'bfes_name', __( 'Please enter a name.', 'artistlab-event-tickets-check-in' ) );
		}
		if ( '' !== trim( (string) ( $in['email'] ?? '' ) ) && ! is_email( $email ) ) {
			/* translators: %s: what was typed. */
			return new WP_Error( 'bfes_email', sprintf( __( '"%s" is not a valid email address.', 'artistlab-event-tickets-check-in' ), (string) $in['email'] ) );
		}
		$guests = max( 0, min( 20, (int) ( $in['guests'] ?? 0 ) ) );
		$type   = self::ticket_type( $event_id );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$people = array( array( 'ticket_type_id' => (int) $type->id, 'name' => mb_substr( $name, 0, 120 ), 'email' => $email, 'phone' => '' ) );
		for ( $i = 1; $i <= $guests; $i++ ) {
			/* translators: 1: name, 2: number of the guest. */
			$people[] = array( 'ticket_type_id' => (int) $type->id, 'name' => mb_substr( sprintf( __( '%1$s +%2$d', 'artistlab-event-tickets-check-in' ), $name, $i ), 0, 120 ), 'email' => '', 'phone' => '' );
		}
		$wpdb->insert( BFES_Install::table( 'orders' ), array( // phpcs:ignore WordPress.DB
			'event_id'    => (int) $event_id,
			'status'      => BFES_Orders::COMPLETED,
			'buyer_name'  => mb_substr( $name, 0, 120 ),
			'buyer_email' => $email,
			'user_id'     => 0,
			'total_cents' => 0,
			'currency'    => (string) $type->currency,
			'hold_token'  => null,
			'access_key'  => bin2hex( random_bytes( 20 ) ),
			'attendees'   => wp_json_encode( $people ),
			'guest_list'  => mb_substr( trim( sanitize_text_field( (string) ( $in['list'] ?? '' ) ) ), 0, 120 ),
			'admin_note'  => mb_substr( trim( sanitize_textarea_field( (string) ( $in['note'] ?? '' ) ) ), 0, 1000 ),
			'gateway'     => 'guestlist',
			'locale'      => substr( determine_locale(), 0, 20 ),
			'paid_at'     => $now,
			'created_at'  => $now,
			'updated_at'  => $now,
		) );
		$order_id = (int) $wpdb->insert_id;
		if ( ! $order_id ) {
			return new WP_Error( 'bfes_order', __( 'Sorry, something went wrong. Please try again.', 'artistlab-event-tickets-check-in' ) );
		}
		$wpdb->insert( BFES_Install::table( 'order_items' ), array( 'order_id' => $order_id, 'ticket_type_id' => (int) $type->id, 'name' => $type->name, 'qty' => count( $people ), 'price_cents' => 0 ) ); // phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . BFES_Install::table( 'ticket_types' ) . ' SET sold = sold + %d WHERE id = %d', count( $people ), (int) $type->id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$order = BFES_Orders::get( $order_id );
		BFES_Orders::make_tickets_for( $order );
		if ( ! empty( $in['send'] ) && '' !== $email ) {
			BFES_Emails::send_for_order( $order_id );
		}
		do_action( 'bfes_guest_list_added', $order_id );
		return $order_id;
	}

	/**
	 * Lines like "Anna Berg, anna@example.com, +2" (email and +N optional) as guest list entries.
	 *
	 * @return array { added: int, errors: string[] }
	 */
	public static function add_lines( $event_id, $text, $list, $send ) {
		$added  = 0;
		$errors = array();
		foreach ( array_slice( preg_split( '/\r\n|\r|\n/', (string) $text ), 0, 500 ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = array_map( 'trim', preg_split( '/[,;\t]/', $line ) );
			$in    = array( 'name' => '', 'email' => '', 'guests' => 0, 'list' => $list, 'send' => $send );
			foreach ( $parts as $p ) {
				if ( preg_match( '/^\+\s*(\d+)$/', $p, $m ) ) {
					$in['guests'] = (int) $m[1];
				} elseif ( false !== strpos( $p, '@' ) ) {
					$in['email'] = $p;
				} elseif ( '' === $in['name'] ) {
					$in['name'] = $p;
				}
			}
			$r = self::add( $event_id, $in );
			if ( is_wp_error( $r ) ) {
				$errors[] = $line . ': ' . $r->get_error_message();
			} else {
				++$added;
			}
		}
		return array( 'added' => $added, 'errors' => $errors );
	}

	/** Takes an entry off the guest list (its tickets no longer get in). */
	public static function remove( $order_id ) {
		global $wpdb;
		$order = BFES_Orders::get( $order_id );
		if ( ! $order || 'guestlist' !== $order->gateway || BFES_Orders::COMPLETED !== $order->status ) {
			return false;
		}
		$wpdb->update( BFES_Install::table( 'orders' ), array( 'status' => BFES_Orders::CANCELLED, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $order_id ) ); // phpcs:ignore WordPress.DB
		$wpdb->update( BFES_Install::table( 'tickets' ), array( 'status' => 'cancelled' ), array( 'order_id' => (int) $order_id ) ); // phpcs:ignore WordPress.DB
		$type = self::ticket_type( (int) $order->event_id, false );
		if ( $type ) {
			self::give_back( array( (int) $type->id => count( BFES_Orders::tickets( $order_id ) ) ) );
		}
		return true;
	}

	/** Guest list entries of an event (the organiser's, not the approved requests). @return object[] */
	public static function entries( $event_id ) {
		global $wpdb;
		$o = BFES_Install::table( 'orders' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$o} WHERE event_id = %d AND gateway = %s AND status = %s ORDER BY guest_list ASC, buyer_name ASC LIMIT 2000", (int) $event_id, 'guestlist', BFES_Orders::COMPLETED ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	/** The list names used so far (for suggestions). @return string[] */
	public static function list_names() {
		global $wpdb;
		$o = BFES_Install::table( 'orders' );
		return array_values( array_filter( (array) $wpdb->get_col( "SELECT DISTINCT guest_list FROM {$o} WHERE guest_list <> '' ORDER BY guest_list ASC LIMIT 100" ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; no input.
	}

	/* ------------------------------------------------------------------ the door: find by name */

	public static function routes() {
		register_rest_route( BFES_Rest::NS, '/check-in/search', array(
			'methods'             => 'GET',
			'permission_callback' => array( 'BFES_Check_In', 'allowed' ),
			'callback'            => static function ( WP_REST_Request $r ) {
				$res = new WP_REST_Response( self::search( (string) $r['q'], (int) $r['event'] ) );
				$res->header( 'Cache-Control', 'no-store' );
				return $res;
			},
		) );
	}

	/**
	 * Tickets whose holder or buyer matches a name (or ticket code), for checking in without the QR code.
	 *
	 * @return array[] public_ticket + list, buyer, can (true: can be checked in now)
	 */
	public static function search( $q, $event_id = 0 ) {
		global $wpdb;
		$q = trim( sanitize_text_field( $q ) );
		if ( mb_strlen( $q ) < 2 ) {
			return array();
		}
		$t    = BFES_Install::table( 'tickets' );
		$o    = BFES_Install::table( 'orders' );
		$like = '%' . $wpdb->esc_like( $q ) . '%';
		$ev   = $event_id ? $wpdb->prepare( ' AND t.event_id = %d', $event_id ) : '';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.*, o.guest_list, o.buyer_name, o.status AS order_status FROM {$t} t JOIN {$o} o ON o.id = t.order_id WHERE o.status = %s AND (t.holder_name LIKE %s OR o.buyer_name LIKE %s OR t.code LIKE %s OR o.guest_list LIKE %s){$ev} ORDER BY t.holder_name ASC LIMIT 25", BFES_Orders::COMPLETED, $like, $like, $like, $like ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; $ev is prepared above.
		return array_map( static function ( $r ) {
			return array_merge( BFES_Check_In::public_ticket( $r ), array( 'list' => (string) $r->guest_list, 'buyer' => (string) $r->buyer_name, 'can' => 'valid' === $r->status && ! $r->checked_in_at ) );
		}, (array) $rows );
	}

	/* ------------------------------------------------------------------ "I can't come" */

	/** Can the holder of this ticket give it back (a free ticket, valid, not checked in, before the event)? */
	public static function can_give_back( $ticket ) {
		if ( ! $ticket || 'valid' !== $ticket->status || $ticket->checked_in_at ) {
			return false;
		}
		$order = BFES_Orders::get( (int) $ticket->order_id );
		$ev    = BFES_Events::get( (int) $ticket->event_id );
		return $order && BFES_Orders::COMPLETED === $order->status && 0 === (int) $order->total_cents && $ev && ! $ev['past']
			&& (bool) apply_filters( 'bfes_can_give_back', true, $ticket, $order );
	}

	/**
	 * The ticket page's "I can't come": the ticket's secret says which ticket, and the form's nonce (made for that
	 * ticket) that it came from its page. A stale form (page open for over a day) just shows the ticket page again.
	 */
	public static function cant_come_post() {
		$secret = isset( $_POST['ticket'] ) ? sanitize_key( wp_unslash( $_POST['ticket'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only names the nonce, which is checked on the next lines.
		$nonce  = isset( $_POST['_bfes_cc_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_bfes_cc_nonce'] ) ) : '';
		$fresh  = 40 === strlen( $secret ) && wp_verify_nonce( $nonce, 'bfes_cant_come_' . $secret );
		$ticket = $fresh ? BFES_Orders::ticket_by_secret( $secret ) : null;
		if ( $ticket && self::can_give_back( $ticket ) ) {
			self::give_back_ticket( $ticket );
		}
		wp_safe_redirect( add_query_arg( 'bfes_gave_back', 1, BFES_Orders::ticket_url( $ticket ? $ticket : (object) array( 'secret' => $secret ) ) ) );
		exit;
	}

	/** Cancels one free ticket and puts its place back on sale. */
	public static function give_back_ticket( $ticket ) {
		global $wpdb;
		$t  = BFES_Install::table( 'tickets' );
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'cancelled' WHERE id = %d AND status = 'valid' AND checked_in_at IS NULL", (int) $ticket->id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( 1 !== (int) $ok ) {
			return false;
		}
		self::give_back( array( (int) $ticket->ticket_type_id => 1 ) );
		do_action( 'bfes_ticket_given_back', (int) $ticket->id );
		self::waitlist( (int) $ticket->event_id );
		return true;
	}

	/* ------------------------------------------------------------------ emails */

	private static function mail_requested( $order ) {
		$ev = BFES_Events::get( (int) $order->event_id );
		self::in_locale( $order, static function () use ( $order, $ev ) {
			/* translators: %s: event. */
			$subject = sprintf( __( 'Your request for %s', 'artistlab-event-tickets-check-in' ), $ev ? $ev['title'] : '' );
			$body    = BFES_Emails::p( sprintf( /* translators: %s: name. */ __( 'Hi %s,', 'artistlab-event-tickets-check-in' ), $order->buyer_name ) )
				. BFES_Emails::p( __( 'Thanks, we got your request. The organiser confirms each booking for this event: you will get an email with your tickets as soon as yours is approved.', 'artistlab-event-tickets-check-in' ) )
				. ( $ev ? BFES_Emails::event_block( $ev, true ) : '' );
			BFES_Emails::send( $order->buyer_email, array( 'subject' => $subject, 'html' => BFES_Emails::layout( $subject, $body ), 'text' => $subject . "\n\n" . __( 'Thanks, we got your request. The organiser confirms each booking for this event: you will get an email with your tickets as soon as yours is approved.', 'artistlab-event-tickets-check-in' ) . "\n", 'reply_to' => $ev ? $ev['contact'] : '' ) );
		} );
		$count = count( BFES_Orders::items( $order->id ) ) ? array_sum( array_map( static function ( $i ) { return (int) $i->qty; }, BFES_Orders::items( $order->id ) ) ) : 0;
		/* translators: 1: name, 2: event. */
		$subject = sprintf( __( 'New request from %1$s: %2$s', 'artistlab-event-tickets-check-in' ), $order->buyer_name, $ev ? $ev['title'] : '' );
		$line    = $order->buyer_name . ' · ' . $order->buyer_email . ' · ' . sprintf( /* translators: %d: places. */ _n( '%d place', '%d places', $count, 'artistlab-event-tickets-check-in' ), $count );
		$html    = BFES_Emails::layout( $subject, BFES_Emails::p( $line ) . BFES_Questions::email_block( $order ) . BFES_Emails::button( BFES_Admin_Guest_List::url( array( 'event' => (int) $order->event_id ) ), __( 'Approve or decline', 'artistlab-event-tickets-check-in' ) ) );
		foreach ( BFES_Settings::admin_emails() as $to ) {
			BFES_Emails::send( $to, array( 'subject' => $subject, 'html' => $html, 'text' => $subject . "\n" . $line . "\n" ) );
		}
	}

	private static function mail_declined( $order, $reason ) {
		$ev = BFES_Events::get( (int) $order->event_id );
		self::in_locale( $order, static function () use ( $order, $ev, $reason ) {
			/* translators: %s: event. */
			$subject = sprintf( __( 'About your request for %s', 'artistlab-event-tickets-check-in' ), $ev ? $ev['title'] : '' );
			$text    = __( 'Sorry, the organiser could not confirm your request this time.', 'artistlab-event-tickets-check-in' );
			$body    = BFES_Emails::p( sprintf( /* translators: %s: name. */ __( 'Hi %s,', 'artistlab-event-tickets-check-in' ), $order->buyer_name ) ) . BFES_Emails::p( $text ) . ( '' !== $reason ? BFES_Emails::p( $reason ) : '' );
			BFES_Emails::send( $order->buyer_email, array( 'subject' => $subject, 'html' => BFES_Emails::layout( $subject, $body ), 'text' => $subject . "\n\n" . $text . ( '' !== $reason ? "\n\n" . $reason : '' ) . "\n", 'reply_to' => $ev ? $ev['contact'] : '' ) );
		} );
	}

	private static function in_locale( $order, $fn ) {
		$switched = ! empty( $order->locale ) && function_exists( 'switch_to_locale' ) ? switch_to_locale( $order->locale ) : false;
		$fn();
		if ( $switched ) {
			restore_previous_locale();
		}
	}
}
