<?php
/**
 * Stripe: cards, Apple Pay and Google Pay (and Klarna if switched on) through a PaymentIntent and Stripe's Payment
 * Element on the checkout page. Card details go straight from the buyer's browser to Stripe; they never touch the
 * site.
 *
 *   start()        the order is placed → a PaymentIntent for exactly its total (idempotency key per order)
 *   payment_data() what the checkout needs to show the payment form (publishable key, client secret)
 *   webhook()      Stripe's signed message → the order is paid (BFES_Orders::complete) — the only way an order
 *                  becomes paid; a browser saying "paid" counts for nothing
 *   refund()       the whole order (or what is left of it) back to the buyer
 *   refund_amount() part of it (single tickets)
 *
 * Keys are entered under Event Tickets → Settings (test and live separately) or as constants in wp-config.php:
 * BFES_STRIPE_SECRET_KEY, BFES_STRIPE_PUBLISHABLE_KEY, BFES_STRIPE_WEBHOOK_SECRET.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Stripe {

	const ID          = 'stripe';
	const API_VERSION = '2024-06-20';
	const TOLERANCE   = 300; // Seconds a webhook signature stays valid.

	/* ------------------------------------------------------------------ settings */

	public static function label() {
		return __( 'Card', 'artistlab-event-tickets-check-in' );
	}

	public static function mode() {
		return 'live' === get_option( 'bfes_stripe_mode', 'test' ) ? 'live' : 'test';
	}

	private static function key( $name, $const ) {
		if ( defined( $const ) ) {
			return (string) constant( $const );
		}
		return trim( (string) get_option( 'bfes_stripe_' . $name . '_' . self::mode(), '' ) );
	}

	public static function publishable_key() {
		return self::key( 'pk', 'BFES_STRIPE_PUBLISHABLE_KEY' );
	}

	public static function secret_key() {
		return self::key( 'sk', 'BFES_STRIPE_SECRET_KEY' );
	}

	public static function webhook_secret() {
		return self::key( 'whsec', 'BFES_STRIPE_WEBHOOK_SECRET' );
	}

	public static function ready() {
		return (bool) get_option( 'bfes_stripe_enabled', 1 ) && '' !== self::publishable_key() && '' !== self::secret_key();
	}

	public static function webhook_url() {
		return rest_url( BFES_Rest::NS . '/webhooks/stripe' );
	}

	/** Payment method types offered (Apple Pay and Google Pay come with "card"). */
	public static function methods() {
		$m = array( 'card' );
		if ( get_option( 'bfes_stripe_klarna', 0 ) ) {
			$m[] = 'klarna';
		}
		return apply_filters( 'bfes_stripe_methods', $m );
	}

	/* ------------------------------------------------------------------ API */

	/**
	 * One call to Stripe's API.
	 *
	 * @return array|WP_Error The decoded answer.
	 */
	public static function api( $method, $path, array $params = array(), $idempotency = '' ) {
		$headers = array(
			'Authorization'  => 'Bearer ' . self::secret_key(),
			'Stripe-Version' => self::API_VERSION,
		);
		if ( '' !== $idempotency ) {
			$headers['Idempotency-Key'] = $idempotency;
		}
		$url  = rtrim( (string) apply_filters( 'bfes_stripe_api_base', 'https://api.stripe.com/v1' ), '/' ) . $path;
		$args = array( 'method' => $method, 'timeout' => 30, 'headers' => $headers );
		if ( 'GET' === $method ) {
			$url = $params ? $url . '?' . http_build_query( $params ) : $url;
		} else {
			$args['body'] = $params;
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'bfes_stripe_http', __( 'The payment provider could not be reached. Please try again.', 'artistlab-event-tickets-check-in' ), array( 'status' => 502, 'detail' => $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 || ! is_array( $body ) ) {
			$msg = is_array( $body ) && isset( $body['error']['message'] ) ? (string) $body['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'bfes_stripe_api', $msg, array( 'status' => 502, 'stripe_code' => $body['error']['code'] ?? '' ) );
		}
		return $body;
	}

	/* ------------------------------------------------------------------ payments */

	/** A PaymentIntent for the order (made once per order, whatever happens). */
	public static function start( $order ) {
		$ev = BFES_Events::get( (int) $order->event_id );
		/* translators: 1: order number, 2: event. */
		$desc = sprintf( __( 'Order %1$s · %2$s', 'artistlab-event-tickets-check-in' ), BFES_Orders::number( $order ), $ev ? $ev['title'] : '' );
		$pi   = self::api( 'POST', '/payment_intents', array(
			'amount'               => (int) $order->total_cents,
			'currency'             => strtolower( $order->currency ),
			'payment_method_types' => self::methods(),
			'description'          => mb_substr( $desc, 0, 300 ),
			'receipt_email'        => $order->buyer_email,
			'metadata'             => array( 'bfes_order' => (int) $order->id, 'site' => home_url() ),
		), 'bfes-order-' . (int) $order->id . '-' . substr( $order->access_key, 0, 8 ) );
		if ( is_wp_error( $pi ) ) {
			return $pi;
		}
		BFES_Payments::set_ref( $order->id, (string) $pi['id'] );
		return $pi;
	}

	/** What the checkout needs to show the payment form. */
	public static function payment_data( $order ) {
		$pi = '' !== (string) $order->gateway_ref ? self::api( 'GET', '/payment_intents/' . rawurlencode( $order->gateway_ref ) ) : self::start( $order );
		if ( is_wp_error( $pi ) ) {
			return $pi;
		}
		return array(
			'gateway'         => self::ID,
			'publishable_key' => self::publishable_key(),
			'client_secret'   => (string) $pi['client_secret'],
			'status'          => (string) $pi['status'],
			'return_url'      => BFES_Orders::order_url( $order ),
		);
	}

	/** Gives the whole order back. @return true|WP_Error */
	public static function refund( $order ) {
		if ( '' === (string) $order->gateway_ref ) {
			return new WP_Error( 'bfes_refund', __( 'This order has no Stripe payment.', 'artistlab-event-tickets-check-in' ) );
		}
		$r = self::api( 'POST', '/refunds', array( 'payment_intent' => $order->gateway_ref, 'metadata' => array( 'bfes_order' => (int) $order->id ) ), 'bfes-refund-' . (int) $order->id );
		return is_wp_error( $r ) ? $r : true;
	}

	/** Gives part of an order back (the $n-th refund of the order, for a safe retry). @return true|WP_Error */
	public static function refund_amount( $order, $cents, $n = 1 ) {
		if ( '' === (string) $order->gateway_ref ) {
			return new WP_Error( 'bfes_refund', __( 'This order has no Stripe payment.', 'artistlab-event-tickets-check-in' ) );
		}
		$r = self::api( 'POST', '/refunds', array( 'payment_intent' => $order->gateway_ref, 'amount' => (int) $cents, 'metadata' => array( 'bfes_order' => (int) $order->id, 'bfes_refund' => (int) $n ) ), 'bfes-refund-' . (int) $order->id . '-' . (int) $n );
		return is_wp_error( $r ) ? $r : true;
	}

	/** An order that was not paid in time: its PaymentIntent can't be paid any more. */
	public static function cancel( $order ) {
		if ( '' !== (string) $order->gateway_ref ) {
			self::api( 'POST', '/payment_intents/' . rawurlencode( $order->gateway_ref ) . '/cancel' );
		}
	}

	/* ------------------------------------------------------------------ webhook */

	/**
	 * Checks Stripe's signature: header "t=…,v1=…", HMAC-SHA256 of "t.payload" with the webhook secret, at most 5
	 * minutes old.
	 */
	public static function verify( $payload, $header, $secret, $now = null ) {
		if ( '' === $secret || '' === (string) $header ) {
			return false;
		}
		$t  = 0;
		$v1 = array();
		foreach ( explode( ',', (string) $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] ) {
				$t = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$v1[] = $kv[1];
			}
		}
		$now = null === $now ? time() : $now;
		if ( ! $t || ! $v1 || abs( $now - $t ) > self::TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $payload, $secret );
		foreach ( $v1 as $sig ) {
			if ( hash_equals( $expected, $sig ) ) {
				return true;
			}
		}
		return false;
	}

	public static function webhook( WP_REST_Request $request ) {
		$payload = (string) $request->get_body();
		if ( ! self::verify( $payload, (string) $request->get_header( 'stripe-signature' ), self::webhook_secret() ) ) {
			return new WP_REST_Response( array( 'error' => 'bad signature' ), 400 );
		}
		$event = json_decode( $payload, true );
		$obj   = $event['data']['object'] ?? array();
		$type  = (string) ( $event['type'] ?? '' );

		if ( 'payment_intent.succeeded' === $type ) {
			$order = BFES_Orders::get( (int) ( $obj['metadata']['bfes_order'] ?? 0 ) );
			$fits  = $order && self::ID === $order->gateway
				&& ( '' === (string) $order->gateway_ref || $order->gateway_ref === ( $obj['id'] ?? '' ) )
				&& (int) ( $obj['amount_received'] ?? 0 ) === (int) $order->total_cents
				&& strtolower( (string) ( $obj['currency'] ?? '' ) ) === strtolower( $order->currency );
			if ( ! $fits ) {
				return new WP_REST_Response( array( 'received' => true, 'ignored' => 'no matching order' ), 200 );
			}
			if ( in_array( $order->status, array( BFES_Orders::PENDING, BFES_Orders::EXPIRED ), true ) ) {
				BFES_Orders::complete( (int) $order->id, (string) $obj['id'] ); // Sold out meanwhile → failed → refunded.
			} elseif ( BFES_Orders::CANCELLED === $order->status ) {
				self::refund( $order ); // Paid for an order that was cancelled: money back.
			}
		} elseif ( 'charge.refunded' === $type && ! empty( $obj['refunded'] ) && ! empty( $obj['payment_intent'] ) ) {
			// Refunded in Stripe's dashboard (or by us): the tickets are cancelled here too.
			$order = BFES_Payments::by_ref( (string) $obj['payment_intent'] );
			if ( $order && in_array( $order->status, array( BFES_Orders::COMPLETED, BFES_Orders::FAILED ), true ) ) {
				BFES_Orders::mark_refunded( (int) $order->id, $order->status );
			}
		}
		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	/** For the settings page: does the secret key work? @return true|WP_Error */
	public static function test_connection() {
		if ( '' === self::secret_key() ) {
			return new WP_Error( 'bfes_stripe', __( 'No secret key saved for this mode.', 'artistlab-event-tickets-check-in' ) );
		}
		$r = self::api( 'GET', '/balance' );
		return is_wp_error( $r ) ? $r : true;
	}
}
