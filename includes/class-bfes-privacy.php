<?php
/**
 * GDPR: guests' data in WordPress's own tools (Tools → Export Personal Data / Erase Personal Data) and a suggested
 * text for the privacy policy (Settings → Privacy).
 *
 * Erasing: orders and tickets of that email address are anonymised. Orders with an invoice are kept as they are,
 * because invoices must be kept for 10 years (§ 147 AO, § 14b UStG); the tool says so. Sent-message logs are deleted.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Privacy {

	const PER_PAGE = 50;

	public function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	public static function exporters( $list ) {
		$list['bfes-orders']  = array( 'exporter_friendly_name' => __( 'ArtistLab Event Tickets: orders and tickets', 'artistlab-event-tickets-check-in' ), 'callback' => array( __CLASS__, 'export' ) );
		return $list;
	}

	public static function erasers( $list ) {
		$list['bfes-orders'] = array( 'eraser_friendly_name' => __( 'ArtistLab Event Tickets: orders and tickets', 'artistlab-event-tickets-check-in' ), 'callback' => array( __CLASS__, 'erase' ) );
		return $list;
	}

	private static function orders_of( $email, $page ) {
		global $wpdb;
		$o = BFES_Install::table( 'orders' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$o} WHERE buyer_email = %s ORDER BY id ASC LIMIT %d OFFSET %d", $email, self::PER_PAGE, ( max( 1, (int) $page ) - 1 ) * self::PER_PAGE ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	private static function tickets_of( $email ) {
		global $wpdb;
		$tk = BFES_Install::table( 'tickets' );
		$o  = BFES_Install::table( 'orders' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT t.* FROM {$tk} t JOIN {$o} o ON o.id = t.order_id WHERE t.holder_email = %s AND o.buyer_email <> %s ORDER BY t.id ASC LIMIT 500", $email, $email ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	public static function export( $email, $page = 1 ) {
		$email = strtolower( trim( (string) $email ) );
		$items = array();
		foreach ( self::orders_of( $email, $page ) as $order ) {
			$data = array(
				array( 'name' => __( 'Order', 'artistlab-event-tickets-check-in' ), 'value' => BFES_Orders::number( $order ) ),
				array( 'name' => __( 'Event', 'artistlab-event-tickets-check-in' ), 'value' => get_the_title( (int) $order->event_id ) ),
				array( 'name' => __( 'Status', 'artistlab-event-tickets-check-in' ), 'value' => $order->status ),
				array( 'name' => __( 'Placed', 'artistlab-event-tickets-check-in' ), 'value' => $order->created_at . ' UTC' ),
				array( 'name' => __( 'Name', 'artistlab-event-tickets-check-in' ), 'value' => $order->buyer_name ),
				array( 'name' => __( 'Email', 'artistlab-event-tickets-check-in' ), 'value' => $order->buyer_email ),
				array( 'name' => __( 'Phone', 'artistlab-event-tickets-check-in' ), 'value' => (string) $order->buyer_phone ),
				array( 'name' => __( 'WhatsApp messages', 'artistlab-event-tickets-check-in' ), 'value' => (int) $order->wa_optin ? __( 'yes', 'artistlab-event-tickets-check-in' ) : __( 'no', 'artistlab-event-tickets-check-in' ) ),
				array( 'name' => __( 'Total', 'artistlab-event-tickets-check-in' ), 'value' => BFES_Ticket_Types::amount( (int) $order->total_cents, $order->currency ) ),
				array( 'name' => __( 'Coupon', 'artistlab-event-tickets-check-in' ), 'value' => (string) $order->coupon_code ),
				array( 'name' => __( 'Company', 'artistlab-event-tickets-check-in' ), 'value' => (string) $order->billing_company ),
				array( 'name' => __( 'Billing address', 'artistlab-event-tickets-check-in' ), 'value' => (string) $order->billing_address ),
				array( 'name' => __( 'VAT ID', 'artistlab-event-tickets-check-in' ), 'value' => (string) $order->billing_vat ),
				array( 'name' => __( 'Terms accepted', 'artistlab-event-tickets-check-in' ), 'value' => (string) $order->terms_at ),
			);
			foreach ( BFES_Questions::decode( $order->answers ?? '' ) as $a ) {
				$data[] = array( 'name' => $a['label'], 'value' => $a['value'] );
			}
			foreach ( BFES_Orders::tickets( $order->id ) as $t ) {
				/* translators: %s: ticket code. */
				$data[] = array( 'name' => sprintf( __( 'Ticket %s', 'artistlab-event-tickets-check-in' ), $t->code ), 'value' => trim( $t->holder_name . ' ' . $t->holder_email . ' ' . $t->holder_phone ) . ( $t->checked_in_at ? ' · ' . __( 'checked in', 'artistlab-event-tickets-check-in' ) . ' ' . $t->checked_in_at . ' UTC' : '' ) . ( '' !== (string) ( $t->answers ?? '' ) ? ' · ' . BFES_Questions::text( BFES_Questions::decode( $t->answers ) ) : '' ) );
			}
			foreach ( self::invoices( (int) $order->id ) as $inv ) {
				$data[] = array( 'name' => ( 'credit' === $inv->kind || 0 === strpos( (string) $inv->kind, 'part' ) ) ? __( 'Cancellation invoice', 'artistlab-event-tickets-check-in' ) : __( 'Invoice', 'artistlab-event-tickets-check-in' ), 'value' => $inv->number );
			}
			$items[] = array( 'group_id' => 'bfes-orders', 'group_label' => __( 'Event tickets: orders', 'artistlab-event-tickets-check-in' ), 'item_id' => 'bfes-order-' . (int) $order->id, 'data' => $data );
		}
		$done = count( self::orders_of( $email, $page ) ) < self::PER_PAGE;
		if ( $done ) { // Tickets other people bought for this person.
			foreach ( self::tickets_of( $email ) as $t ) {
				$items[] = array(
					'group_id'    => 'bfes-tickets',
					'group_label' => __( 'Event tickets: tickets for you', 'artistlab-event-tickets-check-in' ),
					'item_id'     => 'bfes-ticket-' . (int) $t->id,
					'data'        => array(
						array( 'name' => __( 'Ticket', 'artistlab-event-tickets-check-in' ), 'value' => $t->code ),
						array( 'name' => __( 'Event', 'artistlab-event-tickets-check-in' ), 'value' => get_the_title( (int) $t->event_id ) ),
						array( 'name' => __( 'Name', 'artistlab-event-tickets-check-in' ), 'value' => $t->holder_name ),
						array( 'name' => __( 'Email', 'artistlab-event-tickets-check-in' ), 'value' => $t->holder_email ),
						array( 'name' => __( 'Phone', 'artistlab-event-tickets-check-in' ), 'value' => (string) $t->holder_phone ),
						array( 'name' => __( 'Checked in', 'artistlab-event-tickets-check-in' ), 'value' => (string) $t->checked_in_at ),
						array( 'name' => __( 'Answers', 'artistlab-event-tickets-check-in' ), 'value' => BFES_Questions::text( BFES_Questions::decode( $t->answers ?? '' ) ) ),
					),
				);
			}
		}
		if ( 1 === (int) $page && class_exists( 'BFES_Waitlist' ) ) {
			foreach ( BFES_Waitlist::by_email( $email ) as $w ) {
				$items[] = array( 'group_id' => 'bfes-waitlist', 'group_label' => __( 'Event tickets: waiting lists', 'artistlab-event-tickets-check-in' ), 'item_id' => 'bfes-waitlist-' . (int) $w->id, 'data' => array(
					array( 'name' => __( 'Event', 'artistlab-event-tickets-check-in' ), 'value' => get_the_title( (int) $w->event_id ) ),
					array( 'name' => __( 'Name', 'artistlab-event-tickets-check-in' ), 'value' => $w->name ),
					array( 'name' => __( 'Email', 'artistlab-event-tickets-check-in' ), 'value' => $w->email ),
					array( 'name' => __( 'Places', 'artistlab-event-tickets-check-in' ), 'value' => (int) $w->qty ),
					array( 'name' => __( 'Status', 'artistlab-event-tickets-check-in' ), 'value' => $w->status ),
					array( 'name' => __( 'Joined', 'artistlab-event-tickets-check-in' ), 'value' => $w->created_at . ' UTC' ),
				) );
			}
		}
		return array( 'data' => $items, 'done' => $done );
	}

	public static function erase( $email, $page = 1 ) {
		global $wpdb;
		$email    = strtolower( trim( (string) $email ) );
		$o        = BFES_Install::table( 'orders' );
		$tk       = BFES_Install::table( 'tickets' );
		$removed  = false;
		$retained = false;
		$messages = array();
		// Always page 1: erased orders no longer match the address.
		$orders = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$o} WHERE buyer_email = %s ORDER BY id ASC LIMIT %d", $email, self::PER_PAGE ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$kept   = 0;
		foreach ( $orders as $order ) {
			if ( self::invoices( (int) $order->id ) ) {
				$retained   = true;
				++$kept;
				/* translators: %s: order number. */
				$messages[] = sprintf( __( 'Order %s was kept: it has an invoice, and invoices must be kept for 10 years (tax law).', 'artistlab-event-tickets-check-in' ), BFES_Orders::number( $order ) );
				// The checkout answers are not part of the invoice: those go.
				$wpdb->update( $o, array( 'answers' => '' ), array( 'id' => (int) $order->id ) ); // phpcs:ignore WordPress.DB
				$wpdb->update( $tk, array( 'answers' => '' ), array( 'order_id' => (int) $order->id ) ); // phpcs:ignore WordPress.DB
				continue;
			}
			$anon = 'deleted-' . (int) $order->id . '@invalid.invalid';
			$wpdb->update( $o, array( 'buyer_name' => __( 'Deleted', 'artistlab-event-tickets-check-in' ), 'buyer_email' => $anon, 'buyer_phone' => '', 'wa_optin' => 0, 'billing_company' => '', 'billing_address' => '', 'billing_vat' => '', 'attendees' => '', 'answers' => '', 'admin_note' => '', 'user_id' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $order->id ) ); // phpcs:ignore WordPress.DB
			$wpdb->update( $tk, array( 'holder_name' => __( 'Deleted', 'artistlab-event-tickets-check-in' ), 'holder_email' => '', 'holder_phone' => '', 'answers' => '' ), array( 'order_id' => (int) $order->id ) ); // phpcs:ignore WordPress.DB
			$removed = true;
		}
		// Tickets other people bought for this person: their name and address on the ticket.
		$inv = BFES_Install::table( 'invoices' );
		$n   = $wpdb->query( $wpdb->prepare( "UPDATE {$tk} SET holder_name = %s, holder_email = '', holder_phone = '', answers = '' WHERE holder_email = %s AND order_id NOT IN (SELECT order_id FROM {$inv})", __( 'Guest', 'artistlab-event-tickets-check-in' ), $email ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$removed = $removed || $n > 0;
		$m = BFES_Install::table( 'messages' );
		$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$m} WHERE recipient = %s", $email ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$removed = $removed || $n > 0;
		if ( class_exists( 'BFES_Waitlist' ) ) {
			$removed = BFES_Waitlist::erase_email( $email ) > 0 || $removed;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => count( $orders ) < self::PER_PAGE || count( $orders ) === $kept,
		);
	}

	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$t = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text for your privacy policy. Check it and change it to how you work.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<h2>' . esc_html__( 'Event tickets', 'artistlab-event-tickets-check-in' ) . '</h2>'
			. '<p>' . esc_html__( 'When you book tickets we store your name, email address and, if you give them, your phone number, company and billing address and the names and email addresses of your guests and your answers to the event\'s checkout questions. We use them to send your tickets and messages about the event, to let you in at the door and for invoices. Card payments are handled by Stripe; we do not see or store your card details.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<p>' . esc_html__( 'Orders without an invoice are kept until you ask us to delete them; invoices are kept for 10 years as required by tax law. You can ask for a copy of your data or for its deletion at any time.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<p>' . esc_html__( 'On the My tickets page, after you open the login link from your email (or sign in with Google), a cookie keeps your list open in this browser for 14 days or until you log out. It holds your email address, signed so it cannot be changed, and is used for nothing else. No account is created for you.', 'artistlab-event-tickets-check-in' ) . '</p>';
		wp_add_privacy_policy_content( 'ArtistLab Event Tickets', wp_kses_post( $t ) );
	}

	/** Invoices of an order (made by ArtistLab Event Tickets Pro; kept and respected here even when Pro is switched off). */
	private static function invoices( $order_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . BFES_Install::table( 'invoices' ) . ' WHERE order_id = %d ORDER BY id ASC', $order_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}
}
