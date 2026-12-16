<?php
/**
 * Payments: connects payment providers (Stripe here, PayPal in ArtistLab Event Tickets Pro) to orders. The buyer chooses at
 * checkout when more than one is ready.
 *
 *   bfes_payment_gateway   a paid order gets the first ready provider ('' = none: only free tickets can be booked)
 *   bfes_start_payment     the provider prepares the payment for the new order
 *   payment_data()         what the checkout needs to show the payment form (also when the same checkout is sent
 *                          again: the same payment, never a second one)
 *   webhooks               POST /bfes/v1/webhooks/{provider}: the provider's signed message marks the order paid
 *   bfes_order_failed      paid, but the tickets sold out meanwhile → refunded automatically
 *   bfes_order_expired     not paid within 30 minutes → the payment can't be completed any more
 *   refund()               Event Tickets → Orders → "Refund": money back, tickets cancelled, stock back on sale
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Payments {

	public function register() {
		add_filter( 'bfes_payment_gateway', array( __CLASS__, 'pick' ), 10, 2 );
		add_action( 'bfes_start_payment', array( __CLASS__, 'start' ), 10, 2 );
		add_action( 'bfes_order_failed', array( __CLASS__, 'refund_failed' ) );
		add_action( 'bfes_order_expired', array( __CLASS__, 'expired' ) );
		add_action( 'bfes_expire_holds', array( 'BFES_Orders', 'expire_unpaid' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_bfes_refund', array( __CLASS__, 'admin_refund' ) );
		add_action( 'admin_post_bfes_refund_part', array( __CLASS__, 'admin_refund_part' ) );
		add_action( 'admin_post_bfes_stripe_test', array( __CLASS__, 'admin_test' ) );
	}

	/** Provider classes by id. */
	public static function gateways() {
		return apply_filters( 'bfes_gateways', array( BFES_Stripe::ID => 'BFES_Stripe' ) );
	}

	public static function gateway( $id ) {
		$all = self::gateways();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/** @return array[] Ready providers for the checkout: [ { id, label } ]. */
	public static function ready_list() {
		$out = array();
		foreach ( self::gateways() as $id => $class ) {
			if ( $class::ready() ) {
				$out[] = array( 'id' => $id, 'label' => method_exists( $class, 'label' ) ? $class::label() : $id );
			}
		}
		return $out;
	}

	public static function is_ready( $id ) {
		$class = self::gateway( (string) $id );
		return $class && $class::ready();
	}

	public static function pick( $current, $total ) {
		if ( '' !== (string) $current ) {
			return $current;
		}
		foreach ( self::gateways() as $id => $class ) {
			if ( $class::ready() ) {
				return $id;
			}
		}
		return '';
	}

	/** Is any paid checkout possible? (The checkout page says so up front.) */
	public static function any_ready() {
		return '' !== self::pick( '', 1 );
	}

	public static function start( $order_id, $gateway ) {
		$class = self::gateway( $gateway );
		$order = BFES_Orders::get( $order_id );
		if ( $class && $order ) {
			$class::start( $order );
		}
	}

	/** @return array|WP_Error|null Data for the payment form; null when the order needs no payment. */
	public static function payment_data( $order ) {
		if ( BFES_Orders::PENDING !== $order->status || (int) $order->total_cents <= 0 ) {
			return null;
		}
		$class = self::gateway( $order->gateway );
		return $class ? $class::payment_data( $order ) : new WP_Error( 'bfes_no_payment', __( 'Online payment is not available.', 'artistlab-event-tickets-check-in' ), array( 'status' => 402 ) );
	}

	public static function set_ref( $order_id, $ref ) {
		global $wpdb;
		$wpdb->update( BFES_Install::table( 'orders' ), array( 'gateway_ref' => $ref, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $order_id ) ); // phpcs:ignore WordPress.DB
	}

	public static function by_ref( $ref ) {
		global $wpdb;
		$o = BFES_Install::table( 'orders' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$o} WHERE gateway_ref = %s LIMIT 1", $ref ) ) ?: null; // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	public static function routes() {
		register_rest_route( BFES_Rest::NS, '/webhooks/(?P<gw>[a-z]+)', array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true', // Checked by the provider's signature.
			'callback'            => static function ( WP_REST_Request $r ) {
				$class = self::gateway( (string) $r['gw'] );
				if ( ! $class || ! method_exists( $class, 'webhook' ) ) {
					return new WP_REST_Response( array( 'error' => 'unknown provider' ), 404 );
				}
				return $class::webhook( $r );
			},
		) );
	}

	/** Paid, but the tickets were gone: the money goes back at once. */
	public static function refund_failed( $order_id ) {
		$order = BFES_Orders::get( $order_id );
		$class = $order ? self::gateway( $order->gateway ) : null;
		if ( $class && (int) $order->total_cents > 0 && true === $class::refund( $order ) ) {
			BFES_Orders::mark_refunded( (int) $order_id, BFES_Orders::FAILED );
		}
	}

	public static function expired( $order_id ) {
		$order = BFES_Orders::get( $order_id );
		$class = $order ? self::gateway( $order->gateway ) : null;
		if ( $class && method_exists( $class, 'cancel' ) ) {
			$class::cancel( $order );
		}
	}

	/** Refunds a whole paid order. @return true|WP_Error */
	public static function refund( $order ) {
		if ( BFES_Orders::COMPLETED !== $order->status ) {
			return new WP_Error( 'bfes_refund', __( 'Only completed orders can be refunded.', 'artistlab-event-tickets-check-in' ) );
		}
		if ( (int) $order->total_cents <= 0 ) {
			BFES_Orders::mark_refunded( (int) $order->id ); // Free: just cancel the tickets.
			return true;
		}
		$class = self::gateway( $order->gateway );
		if ( ! $class ) {
			return new WP_Error( 'bfes_refund', __( 'The payment provider of this order is not available.', 'artistlab-event-tickets-check-in' ) );
		}
		$r = $class::refund( $order );
		if ( true === $r ) {
			BFES_Orders::mark_refunded( (int) $order->id );
		}
		return $r;
	}

	/** What one ticket of an order cost, after its share of a coupon. */
	public static function ticket_price( $order, $ticket ) {
		$sum = 0;
		foreach ( BFES_Orders::items( $order->id ) as $it ) {
			$sum += (int) $it->price_cents * (int) $it->qty;
		}
		$tt = BFES_Ticket_Types::get( (int) $ticket->ticket_type_id );
		$p  = $tt ? (int) $tt->price_cents : 0;
		foreach ( BFES_Orders::items( $order->id ) as $it ) { // The price paid at the time (the type's price may have changed since).
			if ( (int) $it->ticket_type_id === (int) $ticket->ticket_type_id ) {
				$p = (int) $it->price_cents;
			}
		}
		return $sum > 0 ? (int) round( $p * (int) $order->total_cents / $sum ) : 0;
	}

	/** Can part of this order be refunded through its payment provider? */
	public static function can_refund_part( $order ) {
		if ( (int) $order->total_cents <= 0 ) {
			return true; // Free: only tickets are cancelled.
		}
		$class = self::gateway( $order->gateway );
		return $class && method_exists( $class, 'refund_amount' );
	}

	/**
	 * Refunds part of an order: some of its tickets are cancelled (their places go back on sale) and $cents go back
	 * to the buyer. Choosing every ticket still valid and all that is left is the same as refunding the rest.
	 *
	 * @param int[] $ticket_ids Tickets of this order to cancel (may be empty: an amount alone).
	 * @return array|true|WP_Error The refund (see BFES_Orders::refunds()), or true when it refunded the rest.
	 */
	public static function refund_part( $order, array $ticket_ids, $cents, $note = '' ) {
		global $wpdb;
		if ( BFES_Orders::COMPLETED !== $order->status ) {
			return new WP_Error( 'bfes_refund', __( 'Only completed orders can be refunded.', 'artistlab-event-tickets-check-in' ) );
		}
		$valid  = array();
		foreach ( BFES_Orders::tickets( $order->id ) as $k ) {
			if ( 'valid' === $k->status ) {
				$valid[ (int) $k->id ] = $k;
			}
		}
		$chosen = array_values( array_intersect_key( $valid, array_flip( array_map( 'intval', $ticket_ids ) ) ) );
		$left   = max( 0, (int) $order->total_cents - (int) ( $order->refunded_cents ?? 0 ) );
		$cents  = max( 0, min( $left, (int) $cents ) );
		if ( ! $chosen && ! $cents ) {
			return new WP_Error( 'bfes_refund', __( 'Choose the tickets to refund, or an amount.', 'artistlab-event-tickets-check-in' ) );
		}
		if ( count( $chosen ) === count( $valid ) && $cents === $left ) {
			return self::refund( $order ); // Everything that is left.
		}
		if ( $cents > 0 ) {
			$class = self::gateway( $order->gateway );
			if ( ! $class || ! method_exists( $class, 'refund_amount' ) ) {
				return new WP_Error( 'bfes_refund', __( 'The payment provider of this order can only refund the whole order. Update ArtistLab Event Tickets Pro for partial refunds with PayPal.', 'artistlab-event-tickets-check-in' ) );
			}
			$r = $class::refund_amount( $order, $cents, count( BFES_Orders::refunds( $order ) ) + 1 );
			if ( true !== $r ) {
				return is_wp_error( $r ) ? $r : new WP_Error( 'bfes_refund', __( 'The refund did not go through.', 'artistlab-event-tickets-check-in' ) );
			}
		}
		$tk   = BFES_Install::table( 'tickets' );
		$back = array();
		foreach ( $chosen as $k ) {
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$tk} SET status = 'cancelled' WHERE id = %d AND status = 'valid'", (int) $k->id ) ) ) { // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
				$back[ (int) $k->ticket_type_id ] = ( $back[ (int) $k->ticket_type_id ] ?? 0 ) + 1;
			}
		}
		$t = BFES_Install::table( 'ticket_types' );
		foreach ( $back as $type => $n ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET sold = GREATEST(sold - %d, 0) WHERE id = %d", $n, $type ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		}
		$refund = BFES_Orders::log_refund( $order, $cents, array_map( static function ( $k ) { return (int) $k->id; }, $chosen ), trim( sanitize_textarea_field( (string) $note ) ) );
		if ( count( $chosen ) === count( $valid ) ) { // No ticket left: the order counts as refunded (without a second refund).
			$wpdb->update( BFES_Install::table( 'orders' ), array( 'status' => BFES_Orders::REFUNDED ), array( 'id' => (int) $order->id ) ); // phpcs:ignore WordPress.DB
		}
		do_action( 'bfes_order_partly_refunded', (int) $order->id, $refund );
		BFES_Emails::send_part_refund( (int) $order->id, $refund );
		if ( class_exists( 'BFES_Waitlist' ) && BFES_Waitlist::on() && $back ) {
			BFES_Waitlist::process( (int) $order->event_id );
		}
		return $refund;
	}

	public static function admin_refund_part() {
		$id = isset( $_POST['order'] ) ? (int) $_POST['order'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'bfes_refund_part_' . $id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, only administrators can refund.', 'artistlab-event-tickets-check-in' ) );
		}
		$order   = BFES_Orders::get( $id );
		$tickets = isset( $_POST['tickets'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['tickets'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- integers.
		$cents   = isset( $_POST['amount'] ) && $order ? BFES_Ticket_Types::cents( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : 0;
		$note    = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$r       = $order ? self::refund_part( $order, $tickets, $cents, $note ) : new WP_Error( 'x', 'no order' );
		if ( is_wp_error( $r ) ) {
			set_transient( 'bfes_refund_error_' . get_current_user_id(), $r->get_error_message(), 300 );
		}
		wp_safe_redirect( BFES_Admin::url( 'bfes-orders', array( 'order' => $id, 'msg' => is_wp_error( $r ) ? 'refund_failed' : ( true === $r ? 'refunded' : 'part_refunded' ) ) ) );
		exit;
	}

	public static function admin_refund() {
		$id = isset( $_POST['order'] ) ? (int) $_POST['order'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'bfes_refund_' . $id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, only administrators can refund.', 'artistlab-event-tickets-check-in' ) );
		}
		$order = BFES_Orders::get( $id );
		$r     = $order ? self::refund( $order ) : new WP_Error( 'x', 'no order' );
		$msg   = true === $r ? 'refunded' : 'refund_failed';
		if ( is_wp_error( $r ) ) {
			set_transient( 'bfes_refund_error_' . get_current_user_id(), $r->get_error_message(), 300 );
		}
		wp_safe_redirect( BFES_Admin::url( 'bfes-orders', array( 'order' => $id, 'msg' => $msg ) ) );
		exit;
	}

	public static function admin_test() {
		check_admin_referer( 'bfes_stripe_test' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
		$r = BFES_Stripe::test_connection();
		set_transient( 'bfes_stripe_test_' . get_current_user_id(), true === $r ? 'ok' : $r->get_error_message(), 300 );
		wp_safe_redirect( BFES_Admin::url( 'bfes-settings' ) . '#bfes-payments' );
		exit;
	}
}
