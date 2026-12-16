<?php
/**
 * Public API (namespace bfes/v1). Answers are never cached: stock and reservations must always be live, while the
 * event pages themselves stay cached.
 *
 *   GET    /events/{id}/tickets   the event's ticket types: price, state, "only X left", limits
 *   POST   /holds                 { "items": { "<ticket type id>": qty, … } } → reserves them for 15 minutes
 *   GET    /holds/{token}         what a reservation holds and how long it has left
 *   DELETE /holds/{token}         gives the tickets back
 *   POST   /orders                { hold, name, email, attendees: [ { ticket_type_id, name, email } ], terms }
 *                                 → the order (free ones are completed at once and their tickets emailed)
 *   GET    /orders/{id}?key=…     an order with its tickets, for the buyer (the key is in their order link)
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Rest {

	const NS = 'bfes/v1';

	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes() {
		register_rest_route( self::NS, '/events/(?P<id>\d+)/tickets', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'tickets' ) ) );
		register_rest_route( self::NS, '/holds', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'create_hold' ) ) );
		register_rest_route( self::NS, '/holds/(?P<token>[a-f0-9]{40})', array(
			array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'show_hold' ) ),
			array( 'methods' => 'DELETE', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'delete_hold' ) ),
		) );
		register_rest_route( self::NS, '/orders', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'create_order' ) ) );
		register_rest_route( self::NS, '/orders/(?P<id>\d+)', array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'show_order' ) ) );
	}

	public static function create_order( WP_REST_Request $request ) {
		$p      = (array) $request->get_json_params();
		$result = BFES_Orders::place( (string) ( $p['hold'] ?? '' ), $p );
		if ( is_wp_error( $result ) ) {
			return self::error( $result );
		}
		$order = $result['order'];
		if ( BFES_Orders::FAILED === $order->status ) {
			return self::reply( array( 'code' => 'bfes_sold_out', 'message' => __( 'Sorry, these tickets sold out while you were checking out.', 'artistlab-event-tickets-check-in' ) ), 409 );
		}
		$payment = BFES_Payments::payment_data( $order );
		if ( is_wp_error( $payment ) ) {
			return self::error( $payment ); // The order stays pending; sending the checkout again retries.
		}
		return self::reply( array( 'order' => BFES_Orders::to_public( $order ), 'key' => $order->access_key, 'url' => BFES_Orders::order_url( $order ), 'created' => $result['created'], 'payment' => $payment ), $result['created'] ? 201 : 200 );
	}

	public static function show_order( WP_REST_Request $request ) {
		$order = BFES_Orders::get_with_key( (int) $request['id'], (string) $request->get_param( 'key' ) );
		if ( ! $order ) {
			return self::reply( array( 'code' => 'not_found', 'message' => __( 'We could not find this order. Please use the link in your email.', 'artistlab-event-tickets-check-in' ) ), 404 );
		}
		$out = BFES_Orders::to_public( $order );
		if ( $request->get_param( 'pay' ) ) { // Back from a payment that did not go through: the form again.
			$payment        = BFES_Payments::payment_data( $order );
			$out['payment'] = is_wp_error( $payment ) ? null : $payment;
		}
		return self::reply( $out );
	}

	private static function error( WP_Error $e ) {
		$data = (array) $e->get_error_data();
		return self::reply( array_merge( array( 'code' => $e->get_error_code(), 'message' => $e->get_error_message() ), array_diff_key( $data, array( 'status' => 1 ) ) ), $data['status'] ?? 400 );
	}

	public static function tickets( WP_REST_Request $request ) {
		$ev = BFES_Events::get( (int) $request['id'] );
		if ( ! $ev || 'publish' !== get_post_status( $ev['id'] ) || post_password_required( $ev['id'] ) ) {
			return self::reply( array( 'code' => 'not_found', 'message' => __( 'No such event.', 'artistlab-event-tickets-check-in' ) ), 404 );
		}
		$ends  = $ev['end'] ? $ev['end']->getTimestamp() : null;
		$types = array_map( static function ( $r ) use ( $ends ) { return BFES_Ticket_Types::to_public( $r, $ends ); }, BFES_Ticket_Types::for_event( $ev['id'] ) );
		return self::reply( (array) apply_filters( 'bfes_event_tickets_response', array( 'event' => self::event_public( $ev ), 'ticket_types' => $types ), $ev ) ); // Pro: the seating plan.
	}

	public static function create_hold( WP_REST_Request $request ) {
		$items = $request->get_param( 'items' );
		if ( ! is_array( $items ) ) {
			return self::reply( array( 'code' => 'bfes_empty', 'message' => __( 'Please choose at least one ticket.', 'artistlab-event-tickets-check-in' ) ), 400 );
		}
		$seats = $request->get_param( 'seats' );
		$extra = is_array( $seats ) ? array( 'seats' => array_slice( array_values( array_filter( array_map( static function ( $s ) { return preg_replace( '/[^A-Za-z0-9_.-]/', '', (string) $s ); }, $seats ) ) ), 0, 60 ) ) : array();
		$hold  = BFES_Inventory::hold( array_slice( $items, 0, 20, true ), BFES_Inventory::client(), $extra );
		if ( is_wp_error( $hold ) ) {
			return self::error( $hold );
		}
		return self::reply( self::hold_public( $hold['token'] ), 201 );
	}

	public static function show_hold( WP_REST_Request $request ) {
		$h = self::hold_public( (string) $request['token'] );
		return $h ? self::reply( $h ) : self::reply( array( 'code' => 'expired', 'message' => __( 'This reservation has run out. Please choose your tickets again.', 'artistlab-event-tickets-check-in' ) ), 404 );
	}

	public static function delete_hold( WP_REST_Request $request ) {
		return self::reply( array( 'released' => BFES_Inventory::release( (string) $request['token'] ) ) );
	}

	/** A reservation with names, prices and total, or null when it ran out. */
	public static function hold_public( $token ) {
		$rows = BFES_Inventory::get_hold( $token );
		if ( ! $rows ) {
			return null;
		}
		$items = array();
		$total = 0;
		$event = 0;
		$cur   = null;
		foreach ( $rows as $r ) {
			$tt = BFES_Ticket_Types::get( (int) $r->ticket_type_id );
			if ( ! $tt ) {
				continue;
			}
			$event   = (int) $tt->event_id;
			$cur     = $cur ?: $tt->currency;
			$sum     = (int) $tt->price_cents * (int) $r->qty;
			$total  += $sum;
			$items[] = array( 'ticket_type_id' => (int) $tt->id, 'approval' => ! empty( $tt->approval ) && 0 === (int) $tt->price_cents, 'name' => $tt->name, 'qty' => (int) $r->qty, 'price' => BFES_Ticket_Types::money( (int) $tt->price_cents, $tt->currency ), 'subtotal' => BFES_Ticket_Types::money( $sum, $tt->currency ), 'subtotal_cents' => $sum );
		}
		$expires = strtotime( $rows[0]->expires_at . ' UTC' );
		$ev      = BFES_Events::get( $event );
		$terms   = $ev ? BFES_Events::terms( $event ) : array( 'html' => '', 'version' => '' );
		return (array) apply_filters( 'bfes_hold_public', array( // Pro: the chosen seats.
			'token'       => $token,
			'event'       => $ev ? self::event_public( $ev ) : null,
			'event_terms' => '' !== $terms['html'] ? wp_kses_post( wpautop( $terms['html'] ) ) : '',
			'questions'   => $ev ? BFES_Questions::to_public( $event ) : array(),
			'organiser'   => $ev ? $ev['organiser'] : '',
			'items'       => $items,
			'total'       => BFES_Ticket_Types::money( $total, $cur ),
			'total_cents' => $total,
			'currency'    => $cur ?: BFES_Settings::currency(),
			'vat'         => BFES_Settings::vat_line( $total, $cur ),
			'expires_at'  => gmdate( 'c', $expires ),
			'seconds_left' => max( 0, $expires - time() ),
		), $token );
	}

	public static function event_public( array $ev ) {
		$when = BFES_Events::when( $ev );
		return array( 'id' => $ev['id'], 'title' => $ev['title'], 'url' => $ev['url'], 'date' => $when['date'], 'time' => $when['time'], 'venue' => $ev['venue'], 'city' => $ev['city'], 'past' => $ev['past'], 'calendar' => BFES_Calendar::links( $ev ) );
	}

	private static function reply( $data, $status = 200 ) {
		do_action( 'litespeed_control_set_nocache', 'live ticket data' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook: don't cache this page.
		$res = new WP_REST_Response( $data, $status );
		$res->header( 'Cache-Control', 'no-store, private' );
		$res->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		return $res;
	}
}
