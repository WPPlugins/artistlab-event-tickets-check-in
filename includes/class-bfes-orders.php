<?php
/**
 * Orders and tickets.
 *
 *   place()     a checkout: the buyer's details and the tickets they reserved (a hold) become an order. One order per
 *               hold (unique column), so a double click or a resent request returns the same order.
 *   complete()  the order is paid (or free): its reservation becomes sold stock, one ticket per person is made, and
 *               the emails go out (bfes_order_completed). Only the request that moves the order from pending to
 *               completed does this, so it happens once however often it is called (later: the payment webhook).
 *
 * Free orders are completed straight away. Paid ones wait for a payment provider (stage 3): `bfes_start_payment`
 * lets one take the order; without one the checkout says online payment isn't available yet.
 *
 * Statuses: pending (waiting for payment), completed, expired (not paid in time; a payment that still arrives later
 * completes it while there is stock, otherwise it is refunded), failed (stock was gone when it should have been
 * confirmed: refunded), cancelled, refunded. Tickets: valid, cancelled.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Orders {

	const PENDING   = 'pending';
	const COMPLETED = 'completed';
	const FAILED    = 'failed';
	const CANCELLED = 'cancelled';
	const REFUNDED  = 'refunded';
	const EXPIRED   = 'expired';   // Not paid in time: the reservation went back on sale.
	const REQUESTED = 'requested'; // Free tickets that need the organiser's approval: places taken, no tickets yet.
	const DECLINED  = 'declined';  // A request the organiser declined: the places went back on sale.

	/** Minutes an unpaid order waits before it expires (a bit longer than the reservation). */
	const PAY_MINUTES = 30;

	/** Letters and digits people can't confuse (no 0/O, 1/I/L), for ticket codes like "K7QM-3XRA". */
	const CODE_CHARS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

	/**
	 * Turns a reservation into an order.
	 *
	 * @param string $token Hold token.
	 * @param array  $input { name, email, attendees: [ { ticket_type_id, name, email } ], terms: bool }
	 * @return array|WP_Error { order: object, created: bool }
	 */
	public static function place( $token, array $input ) {
		$existing = self::by_hold( $token );
		if ( $existing ) {
			// Same checkout sent again (double click, network retry): the same order, never a second one.
			return array( 'order' => $existing, 'created' => false );
		}
		$rows = BFES_Inventory::get_hold( $token );
		if ( ! $rows ) {
			return new WP_Error( 'bfes_expired', __( 'Your reservation ran out. Please choose your tickets again.', 'artistlab-event-tickets-check-in' ), array( 'status' => 410 ) );
		}

		$name  = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) ( $input['name'] ?? '' ) ) ) );
		$email = strtolower( trim( sanitize_email( (string) ( $input['email'] ?? '' ) ) ) );
		if ( '' === $name || mb_strlen( $name ) > 120 ) {
			return new WP_Error( 'bfes_name', __( 'Please enter your name.', 'artistlab-event-tickets-check-in' ), array( 'status' => 400, 'field' => 'name' ) );
		}
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'bfes_email', __( 'Please enter a valid email address.', 'artistlab-event-tickets-check-in' ), array( 'status' => 400, 'field' => 'email' ) );
		}
		$phone_in = trim( (string) ( $input['phone'] ?? '' ) );
		$phone    = BFES_Phone::normalize( $phone_in );
		if ( '' !== $phone_in && '' === $phone ) {
			return new WP_Error( 'bfes_phone', __( 'Please enter a valid phone number, for example +49 151 23456789.', 'artistlab-event-tickets-check-in' ), array( 'status' => 400, 'field' => 'phone' ) );
		}
		$billing = self::billing( $input['billing'] ?? null );
		if ( is_wp_error( $billing ) ) {
			return $billing;
		}
		if ( '' !== BFES_Settings::terms_url() && empty( $input['terms'] ) ) {
			return new WP_Error( 'bfes_terms', __( 'Please accept the terms to continue.', 'artistlab-event-tickets-check-in' ), array( 'status' => 400, 'field' => 'terms' ) );
		}

		// What is bought, at today's prices, and who each ticket is for.
		$items = array();
		$total = 0;
		$event = 0;
		$cur   = '';
		foreach ( $rows as $r ) {
			$tt = BFES_Ticket_Types::get( (int) $r->ticket_type_id );
			if ( ! $tt ) {
				continue;
			}
			$event   = (int) $tt->event_id;
			$cur     = $cur ?: (string) $tt->currency;
			$items[] = array( 'ticket_type_id' => (int) $tt->id, 'name' => $tt->name, 'qty' => (int) $r->qty, 'price_cents' => (int) $tt->price_cents );
			$total  += (int) $tt->price_cents * (int) $r->qty;
		}
		if ( ! $items ) {
			return new WP_Error( 'bfes_expired', __( 'Your reservation ran out. Please choose your tickets again.', 'artistlab-event-tickets-check-in' ), array( 'status' => 410 ) );
		}
		$terms = BFES_Events::terms( $event );
		if ( '' !== $terms['version'] && empty( $input['event_terms'] ) ) {
			return new WP_Error( 'bfes_event_terms', __( 'Please accept the organiser\'s terms and conditions to continue.', 'artistlab-event-tickets-check-in' ), array( 'status' => 400, 'field' => 'event_terms' ) );
		}
		$questions = BFES_Questions::for_event( $event );
		$answers   = BFES_Questions::answers( BFES_Questions::scope( $questions, 'order' ), $input['answers'] ?? array() );
		if ( is_wp_error( $answers ) ) {
			return $answers;
		}
		$attendees = self::attendees( $items, (array) ( $input['attendees'] ?? array() ), $name, BFES_Questions::scope( $questions, 'guest' ) );
		if ( is_wp_error( $attendees ) ) {
			return $attendees;
		}

		$coupon   = null;
		$discount = 0;
		$code     = trim( (string) ( $input['coupon'] ?? '' ) );
		if ( '' !== $code && class_exists( 'BFES_Coupons' ) ) { // Coupons come with ArtistLab Event Tickets Pro.
			$tickets = array_sum( array_map( static function ( $i ) { return (int) $i['qty']; }, $items ) );
			$coupon  = BFES_Coupons::check( $code, $event, $total, $cur ?: BFES_Settings::currency(), $tickets, $email );
			if ( is_wp_error( $coupon ) ) {
				return $coupon;
			}
			$discount = BFES_Coupons::discount( $coupon, $total );
			$total   -= $discount;
		}

		$gateway = '';
		if ( $total > 0 ) {
			$chosen  = (string) ( $input['gateway'] ?? '' ); // The buyer's choice at checkout, when it is ready.
			$gateway = (string) apply_filters( 'bfes_payment_gateway', BFES_Payments::is_ready( $chosen ) ? $chosen : '', $total, $event );
			if ( '' === $gateway ) {
				return new WP_Error( 'bfes_no_payment', __( 'Online payment is not available yet, so only free tickets can be booked here for now.', 'artistlab-event-tickets-check-in' ), array( 'status' => 402 ) );
			}
		}

		global $wpdb;
		if ( $coupon && ! BFES_Coupons::take( $coupon ) ) {
			return new WP_Error( 'bfes_coupon', __( 'This coupon has just been used up.', 'artistlab-event-tickets-check-in' ), array( 'status' => 409, 'field' => 'coupon' ) );
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->suppress_errors( true );
		$ok = $wpdb->insert( BFES_Install::table( 'orders' ), array( // phpcs:ignore WordPress.DB
			'event_id'    => $event,
			'status'      => self::PENDING,
			'buyer_name'  => $name,
			'buyer_email' => $email,
			'buyer_phone' => $phone,
			'coupon_code' => $coupon ? (string) $coupon->code : '',
			'discount_cents' => $discount,
			'wa_optin'    => '' !== $phone && ! empty( $input['whatsapp'] ) ? 1 : 0,
			'billing_company' => $billing['company'],
			'billing_address' => $billing['address'],
			'billing_vat'     => $billing['vat'],
			'user_id'     => get_current_user_id(),
			'total_cents' => $total,
			'currency'    => $cur ?: BFES_Settings::currency(),
			'hold_token'  => $token,
			'access_key'  => bin2hex( random_bytes( 20 ) ),
			'attendees'   => wp_json_encode( $attendees ),
			'answers'     => $answers ? wp_json_encode( $answers ) : '',
			'gateway'     => $gateway,
			'locale'      => substr( determine_locale(), 0, 20 ),
			'terms_at'    => empty( $input['terms'] ) && '' === $terms['version'] ? null : $now,
			'event_terms' => $terms['version'],
			'created_at'  => $now,
			'updated_at'  => $now,
		) );
		$wpdb->suppress_errors( false );
		if ( ! $ok ) {
			if ( $coupon ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . BFES_Coupons::table() . ' SET used = used - 1 WHERE id = %d AND used > 0', (int) $coupon->id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			}
			$existing = self::by_hold( $token ); // Another request for this checkout was a moment faster.
			return $existing ? array( 'order' => $existing, 'created' => false ) : new WP_Error( 'bfes_order', __( 'Sorry, something went wrong. Please try again.', 'artistlab-event-tickets-check-in' ), array( 'status' => 500 ) );
		}
		$order_id = (int) $wpdb->insert_id;
		foreach ( $items as $it ) {
			$wpdb->insert( BFES_Install::table( 'order_items' ), array_merge( array( 'order_id' => $order_id ), $it ) ); // phpcs:ignore WordPress.DB
		}

		if ( 0 === $total ) {
			$done = BFES_Guest_List::needs_approval( $items ) ? BFES_Guest_List::request( $order_id ) : self::complete( $order_id );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		} else {
			do_action( 'bfes_start_payment', $order_id, $gateway );
		}
		return array( 'order' => self::get( $order_id ), 'created' => true );
	}

	/**
	 * One holder per ticket, in the order of the items. Empty names become the buyer's name; emails are optional
	 * (a ticket with an email is also sent to that person).
	 *
	 * Questions asked for every ticket are answered here too.
	 *
	 * @return array[]|WP_Error [ { ticket_type_id, name, email, phone, answers } ]
	 */
	private static function attendees( array $items, array $given, $buyer, array $questions = array() ) {
		$by_type = array();
		foreach ( array_slice( $given, 0, 200 ) as $a ) {
			if ( is_array( $a ) ) {
				$by_type[ (int) ( $a['ticket_type_id'] ?? 0 ) ][] = $a;
			}
		}
		$out = array();
		foreach ( $items as $it ) {
			for ( $i = 0; $i < $it['qty']; $i++ ) {
				$a     = $by_type[ $it['ticket_type_id'] ][ $i ] ?? array();
				$name  = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) ( $a['name'] ?? '' ) ) ) );
				$email = strtolower( trim( (string) ( $a['email'] ?? '' ) ) );
				if ( '' !== $email && ! is_email( $email ) ) {
					return new WP_Error( 'bfes_guest_email', sprintf( /* translators: %s: what was typed */ __( '"%s" is not a valid email address.', 'artistlab-event-tickets-check-in' ), $email ), array( 'status' => 400, 'field' => 'attendees' ) );
				}
				$ph_in = trim( (string) ( $a['phone'] ?? '' ) );
				$ph    = BFES_Phone::normalize( $ph_in );
				if ( '' !== $ph_in && '' === $ph ) {
					return new WP_Error( 'bfes_guest_phone', sprintf( /* translators: %s: what was typed */ __( '"%s" is not a valid phone number.', 'artistlab-event-tickets-check-in' ), $ph_in ), array( 'status' => 400, 'field' => 'attendees' ) );
				}
				$answers = $questions ? BFES_Questions::answers( $questions, $a['answers'] ?? array(), count( $out ) + 1 ) : array();
				if ( is_wp_error( $answers ) ) {
					return $answers;
				}
				$out[] = array( 'ticket_type_id' => $it['ticket_type_id'], 'name' => '' !== $name ? mb_substr( $name, 0, 120 ) : $buyer, 'email' => '' !== $email ? sanitize_email( $email ) : '', 'phone' => $ph, 'answers' => $answers );
			}
		}
		return $out;
	}

	/**
	 * Marks an order paid: sells its reserved stock, makes its tickets, sends the emails. Safe to call more than
	 * once (only the first call does anything).
	 *
	 * @param string $gateway_ref The payment provider's reference (stage 3).
	 * @return true|WP_Error
	 */
	public static function complete( $order_id, $gateway_ref = '' ) {
		global $wpdb;
		$o   = BFES_Install::table( 'orders' );
		$now = gmdate( 'Y-m-d H:i:s' );
		// Pending, or expired (paid after the time ran out): whoever moves it to completed does the rest, once.
		$won = '' === (string) $gateway_ref
			? $wpdb->query( $wpdb->prepare( "UPDATE {$o} SET status = %s, paid_at = %s, updated_at = %s WHERE id = %d AND status IN (%s, %s)", self::COMPLETED, $now, $now, $order_id, self::PENDING, self::EXPIRED ) ) // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			: $wpdb->query( $wpdb->prepare( "UPDATE {$o} SET status = %s, paid_at = %s, updated_at = %s, gateway_ref = %s WHERE id = %d AND status IN (%s, %s)", self::COMPLETED, $now, $now, (string) $gateway_ref, $order_id, self::PENDING, self::EXPIRED ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( 1 !== (int) $won ) {
			return true; // Already done by someone else (or not pending).
		}
		$order = self::get( $order_id );
		$items = array();
		foreach ( self::items( $order_id ) as $it ) {
			$items[ (int) $it->ticket_type_id ] = ( $items[ (int) $it->ticket_type_id ] ?? 0 ) + (int) $it->qty;
		}
		$res = BFES_Inventory::confirm( (string) $order->hold_token, $items );
		if ( $res['missing'] ) {
			// The reservation ran out and someone else got the last tickets. Free: undo and say so. Paid (stage 3):
			// the payment provider's code refunds on this action.
			$t = BFES_Install::table( 'ticket_types' );
			foreach ( $res['confirmed'] as $id => $n ) {
				if ( $n > 0 ) {
					$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET sold = sold - %d WHERE id = %d AND sold >= %d", $n, $id, $n ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
				}
			}
			$wpdb->update( $o, array( 'status' => self::FAILED, 'updated_at' => $now ), array( 'id' => $order_id ) ); // phpcs:ignore WordPress.DB
			do_action( 'bfes_order_failed', $order_id, $res['missing'] );
			return new WP_Error( 'bfes_sold_out', __( 'Sorry, these tickets sold out while you were checking out.', 'artistlab-event-tickets-check-in' ), array( 'status' => 409 ) );
		}
		self::make_tickets( $order );
		do_action( 'bfes_tickets_made', $order ); // Pro: seats onto the tickets.
		do_action( 'bfes_order_completed', $order_id );
		return true;
	}

	/**
	 * Unpaid orders whose time ran out become "expired" (the reservation itself is released by the hold cron).
	 *
	 * @return int[] Ids of the orders that expired now.
	 */
	public static function expire_unpaid() {
		global $wpdb;
		$o    = BFES_Install::table( 'orders' );
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$o} WHERE status = %s AND total_cents > 0 AND created_at < %s LIMIT 200", self::PENDING, gmdate( 'Y-m-d H:i:s', time() - self::PAY_MINUTES * 60 ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$done = array();
		foreach ( (array) $ids as $id ) {
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$o} SET status = %s, updated_at = %s WHERE id = %d AND status = %s", self::EXPIRED, gmdate( 'Y-m-d H:i:s' ), $id, self::PENDING ) ) ) { // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
				$done[] = (int) $id;
				do_action( 'bfes_order_expired', (int) $id );
			}
		}
		return $done;
	}

	/**
	 * Marks a paid order refunded (after the payment provider refunded the money): its tickets are cancelled and
	 * the stock goes back on sale. Once only.
	 *
	 * @param string $from The status it must have now (completed, or failed when the stock was gone).
	 */
	public static function mark_refunded( $order_id, $from = self::COMPLETED ) {
		global $wpdb;
		$o   = BFES_Install::table( 'orders' );
		$won = $wpdb->query( $wpdb->prepare( "UPDATE {$o} SET status = %s, updated_at = %s WHERE id = %d AND status = %s", self::REFUNDED, gmdate( 'Y-m-d H:i:s' ), $order_id, $from ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( 1 !== (int) $won ) {
			return false;
		}
		$order = self::get( $order_id );
		if ( self::COMPLETED === $from ) {
			// The places of the tickets still valid go back on sale (tickets refunded one by one before already did).
			$t     = BFES_Install::table( 'ticket_types' );
			$tk    = BFES_Install::table( 'tickets' );
			$valid = array_filter( self::tickets( $order_id ), static function ( $k ) { return 'valid' === $k->status; } );
			$back  = array();
			foreach ( $valid as $k ) {
				$back[ (int) $k->ticket_type_id ] = ( $back[ (int) $k->ticket_type_id ] ?? 0 ) + 1;
			}
			foreach ( $back as $type => $n ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET sold = GREATEST(sold - %d, 0) WHERE id = %d", $n, $type ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			}
			$wpdb->query( $wpdb->prepare( "UPDATE {$tk} SET status = 'cancelled' WHERE order_id = %d", $order_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			// What was still to refund, in the order's refund log.
			$rest = max( 0, (int) $order->total_cents - (int) ( $order->refunded_cents ?? 0 ) );
			self::log_refund( $order, $rest, array_map( static function ( $k ) { return (int) $k->id; }, $valid ), '', true );
		}
		do_action( 'bfes_order_refunded', (int) $order_id );
		return true;
	}

	/**
	 * Adds a refund to an order's log and its refunded total.
	 *
	 * @param bool $full The rest of the order (the order is refunded now).
	 */
	public static function log_refund( $order, $cents, array $ticket_ids, $note = '', $full = false ) {
		global $wpdb;
		$log   = self::refunds( $order );
		$log[] = array( 'n' => count( $log ) + 1, 'at' => gmdate( 'Y-m-d H:i:s' ), 'cents' => (int) $cents, 'tickets' => array_values( array_map( 'intval', $ticket_ids ) ), 'note' => (string) $note, 'by' => get_current_user_id(), 'full' => (bool) $full );
		$wpdb->update( BFES_Install::table( 'orders' ), array( 'refunds' => wp_json_encode( $log ), 'refunded_cents' => min( (int) $order->total_cents, (int) ( $order->refunded_cents ?? 0 ) + (int) $cents ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $order->id ) ); // phpcs:ignore WordPress.DB
		return end( $log );
	}

	/** An order's refunds, oldest first. @return array[] { n, at, cents, tickets, note, by, full } */
	public static function refunds( $order ) {
		$log = json_decode( (string) ( $order->refunds ?? '' ), true );
		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : array();
	}

	/** One ticket per person of an order (approved requests, guest list entries). */
	public static function make_tickets_for( $order ) {
		self::make_tickets( $order );
	}

	private static function make_tickets( $order ) {
		global $wpdb;
		$t   = BFES_Install::table( 'tickets' );
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->suppress_errors( true );
		foreach ( (array) json_decode( (string) $order->attendees, true ) as $a ) {
			for ( $try = 0; $try < 5; $try++ ) { // A new code if one is taken (unlikely: 31^8 codes).
				$ok = $wpdb->insert( $t, array( // phpcs:ignore WordPress.DB
					'order_id'       => (int) $order->id,
					'event_id'       => (int) $order->event_id,
					'ticket_type_id' => (int) $a['ticket_type_id'],
					'holder_name'    => (string) $a['name'],
					'holder_email'   => (string) $a['email'],
					'holder_phone'   => (string) ( $a['phone'] ?? '' ),
					'answers'        => ! empty( $a['answers'] ) ? wp_json_encode( $a['answers'] ) : '',
					'code'           => self::new_code(),
					'secret'         => bin2hex( random_bytes( 20 ) ),
					'status'         => 'valid',
					'created_at'     => $now,
				) );
				if ( $ok ) {
					break;
				}
			}
		}
		$wpdb->suppress_errors( false );
	}

	public static function new_code() {
		$s = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$s .= self::CODE_CHARS[ random_int( 0, strlen( self::CODE_CHARS ) - 1 ) ];
		}
		return substr( $s, 0, 4 ) . '-' . substr( $s, 4 );
	}

	/* ------------------------------------------------------------------ reading */

	public static function get( $id ) {
		global $wpdb;
		$o = BFES_Install::table( 'orders' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$o} WHERE id = %d", $id ) ) ?: null; // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	public static function by_hold( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{40}$/', $token ) ) {
			return null;
		}
		$o = BFES_Install::table( 'orders' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$o} WHERE hold_token = %s", $token ) ) ?: null; // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	/** The order when $key is its secret key, else null. */
	public static function get_with_key( $id, $key ) {
		$order = self::get( (int) $id );
		return ( $order && is_string( $key ) && '' !== $key && hash_equals( $order->access_key, $key ) ) ? $order : null;
	}

	public static function items( $order_id ) {
		global $wpdb;
		$oi = BFES_Install::table( 'order_items' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$oi} WHERE order_id = %d ORDER BY id ASC", $order_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	public static function tickets( $order_id ) {
		global $wpdb;
		$t = BFES_Install::table( 'tickets' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE order_id = %d ORDER BY id ASC", $order_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	public static function ticket_by_secret( $secret ) {
		global $wpdb;
		if ( ! is_string( $secret ) || ! preg_match( '/^[a-f0-9]{40}$/', $secret ) ) {
			return null;
		}
		$t = BFES_Install::table( 'tickets' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE secret = %s", $secret ) ) ?: null; // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	/**
	 * Valid tickets of completed orders that belong to an email: tickets in that person's name, and tickets on
	 * orders they bought.
	 *
	 * @return object[] Ticket rows.
	 */
	public static function tickets_for_email( $email ) {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return array();
		}
		$t = BFES_Install::table( 'tickets' );
		$o = BFES_Install::table( 'orders' );
		return (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			"SELECT t.* FROM {$t} t JOIN {$o} o ON o.id = t.order_id WHERE o.status = %s AND t.status <> 'cancelled' AND (t.holder_email = %s OR o.buyer_email = %s) ORDER BY t.id ASC LIMIT 500", // phpcs:ignore WordPress.DB
			self::COMPLETED,
			$email,
			$email
		) );
	}

	/** Link to a ticket's own page (QR code), no login needed: the secret is the key. */
	public static function ticket_url( $ticket ) {
		return add_query_arg( 'bfes_ticket', $ticket->secret, home_url( '/' ) );
	}

	/** The buyer's order page (on the checkout page). */
	public static function order_url( $order ) {
		$base = BFES_Settings::checkout_url();
		return add_query_arg( array( 'order' => (int) $order->id, 'key' => $order->access_key ), $base ? $base : home_url( '/' ) );
	}

	/**
	 * Company details for the invoice (optional): { company, street, city, country, vat }.
	 *
	 * @return array|WP_Error { company, address (lines), vat }
	 */
	public static function billing( $in ) {
		$none = array( 'company' => '', 'address' => '', 'vat' => '' );
		if ( ! is_array( $in ) || ! class_exists( 'BFES_Invoices' ) || ! BFES_Invoices::ask_company() ) {
			return $none;
		}
		$f       = static function ( $k, $len ) use ( $in ) { return mb_substr( trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) ( $in[ $k ] ?? '' ) ) ) ), 0, $len ); };
		$company = $f( 'company', 190 );
		if ( '' === $company ) {
			return $none;
		}
		$street  = $f( 'street', 190 );
		$city    = $f( 'city', 120 );
		$country = $f( 'country', 80 );
		if ( '' === $street ) {
			return new WP_Error( 'bfes_billing', __( 'Please enter the street and number for the invoice.', 'artistlab-event-tickets-check-in' ), array( 'status' => 400, 'field' => 'b_street' ) );
		}
		if ( '' === $city ) {
			return new WP_Error( 'bfes_billing', __( 'Please enter the postcode and city for the invoice.', 'artistlab-event-tickets-check-in' ), array( 'status' => 400, 'field' => 'b_city' ) );
		}
		$vat = strtoupper( preg_replace( '/[\s.\-]/', '', (string) ( $in['vat'] ?? '' ) ) );
		if ( '' !== $vat && ! preg_match( '/^[A-Z]{2}[A-Z0-9+*]{2,13}$/', $vat ) ) {
			return new WP_Error( 'bfes_billing', __( 'Please check the VAT ID: two letters for the country, then the number (for example DE123456789).', 'artistlab-event-tickets-check-in' ), array( 'status' => 400, 'field' => 'b_vat' ) );
		}
		return array( 'company' => $company, 'address' => implode( "\n", array_filter( array( $street, $city, $country ), 'strlen' ) ), 'vat' => $vat );
	}

	/** "Order 1042" style number. */
	public static function number( $order ) {
		return (string) apply_filters( 'bfes_order_number', (string) ( 1000 + (int) $order->id ), $order );
	}

	/** What the buyer's browser is shown (with the right key only). */
	public static function to_public( $order ) {
		$ev      = BFES_Events::get( (int) $order->event_id );
		$types   = array();
		$tickets = array();
		foreach ( self::tickets( $order->id ) as $tk ) {
			if ( ! isset( $types[ $tk->ticket_type_id ] ) ) {
				$tt                            = BFES_Ticket_Types::get( (int) $tk->ticket_type_id );
				$types[ $tk->ticket_type_id ] = $tt ? $tt->name : '';
			}
			$tickets[] = array( 'name' => $tk->holder_name, 'email' => $tk->holder_email, 'type' => $types[ $tk->ticket_type_id ], 'seat' => (string) ( $tk->seat ?? '' ), 'code' => $tk->code, 'status' => $tk->status, 'url' => self::ticket_url( $tk ) );
		}
		return array(
			'id'          => (int) $order->id,
			'number'      => self::number( $order ),
			'status'      => $order->status,
			'name'        => $order->buyer_name,
			'email'       => $order->buyer_email,
			'total'       => BFES_Ticket_Types::money( (int) $order->total_cents, $order->currency ),
			'total_cents' => (int) $order->total_cents,
			'currency'    => (string) $order->currency,
			'event_id'    => (int) $order->event_id,
			'coupon'      => (string) ( $order->coupon_code ?? '' ),
			'discount'    => (int) ( $order->discount_cents ?? 0 ) > 0 ? '-' . BFES_Ticket_Types::amount( (int) $order->discount_cents, $order->currency ) : '',
			'vat'         => BFES_Settings::vat_line( (int) $order->total_cents, $order->currency ),
			'items'       => array_map( static function ( $it ) use ( $order ) {
				return array( 'name' => $it->name, 'qty' => (int) $it->qty, 'price' => BFES_Ticket_Types::money( (int) $it->price_cents, $order->currency ), 'subtotal' => BFES_Ticket_Types::money( (int) $it->price_cents * (int) $it->qty, $order->currency ) );
			}, self::items( $order->id ) ),
			'tickets'     => $tickets,
			'event'       => $ev ? BFES_Rest::event_public( $ev ) : null,
			'my_tickets'  => BFES_Settings::my_tickets_url(),
			'invoices'    => class_exists( 'BFES_Invoices' ) ? BFES_Invoices::links( (int) $order->id ) : array(),
		);
	}
}
