<?php
/**
 * Event Tickets → Orders: the latest orders (filter by event, search by name, email or ticket code), and one order
 * with its tickets, their links, and "Send the emails again". Attendee lists, exports and check-in come in stage 4.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_Orders {

	const PER_PAGE = 50;

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_bfes_resend', array( $this, 'resend' ) );
	}

	public function menu() {
		add_submenu_page( BFES_Admin::SLUG, __( 'Orders', 'artistlab-event-tickets-check-in' ), __( 'Orders', 'artistlab-event-tickets-check-in' ), 'edit_others_posts', 'bfes-orders', array( $this, 'page' ) );
	}

	private static function url( array $args = array() ) {
		return BFES_Admin::url( 'bfes-orders', $args );
	}

	private static function status_label( $s ) {
		$l = array(
			BFES_Orders::PENDING   => __( 'Waiting for payment', 'artistlab-event-tickets-check-in' ),
			BFES_Orders::COMPLETED => __( 'Completed', 'artistlab-event-tickets-check-in' ),
			BFES_Orders::FAILED    => __( 'Failed (sold out)', 'artistlab-event-tickets-check-in' ),
			BFES_Orders::CANCELLED => __( 'Cancelled', 'artistlab-event-tickets-check-in' ),
			BFES_Orders::REFUNDED  => __( 'Refunded', 'artistlab-event-tickets-check-in' ),
			BFES_Orders::EXPIRED   => __( 'Not paid in time', 'artistlab-event-tickets-check-in' ),
			BFES_Orders::REQUESTED => __( 'Waiting for approval', 'artistlab-event-tickets-check-in' ),
			BFES_Orders::DECLINED  => __( 'Declined', 'artistlab-event-tickets-check-in' ),
		);
		return $l[ $s ] ?? $s;
	}

	public function page() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		$id = isset( $_GET['order'] ) ? (int) $_GET['order'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap">';
		if ( $id && ( $order = BFES_Orders::get( $id ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
			$this->single( $order );
		} else {
			$this->listing();
		}
		echo '</div>';
	}

	private function listing() {
		global $wpdb;
		$o      = BFES_Install::table( 'orders' );
		$tk     = BFES_Install::table( 'tickets' );
		$event  = isset( $_GET['event'] ) ? (int) $_GET['event'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 ); // phpcs:ignore WordPress.Security.NonceVerification
		$where  = array( '1=1' );
		$args   = array();
		if ( $event ) {
			$where[] = 'o.event_id = %d';
			$args[]  = $event;
		}
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = "(o.buyer_name LIKE %s OR o.buyer_email LIKE %s OR o.id IN (SELECT order_id FROM {$tk} WHERE code LIKE %s OR holder_email LIKE %s OR holder_name LIKE %s))";
			array_push( $args, $like, $like, strtoupper( $like ), $like, $like );
		}
		$sql   = implode( ' AND ', $where );
		$total = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) FROM {$o} o WHERE {$sql}", $args ) : "SELECT COUNT(*) FROM {$o} o WHERE {$sql}" ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT o.*, (SELECT COUNT(*) FROM {$tk} t WHERE t.order_id = o.id) AS tickets FROM {$o} o WHERE {$sql} ORDER BY o.id DESC LIMIT %d OFFSET %d", array_merge( $args, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().

		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Orders', 'artistlab-event-tickets-check-in' ) . '</h1><hr class="wp-header-end">';
		$events = get_posts( array( 'post_type' => BFES_Events::TYPE, 'post_status' => array( 'publish', 'draft', 'private' ), 'posts_per_page' => 200, 'orderby' => 'date', 'order' => 'DESC' ) );
		echo '<form method="get" class="search-form" style="margin:12px 0"><input type="hidden" name="page" value="bfes-orders">'
			. '<select name="event" aria-label="' . esc_attr__( 'Event', 'artistlab-event-tickets-check-in' ) . '"><option value="0">' . esc_html__( 'All events', 'artistlab-event-tickets-check-in' ) . '</option>';
		foreach ( $events as $e ) {
			$start = (int) get_post_meta( $e->ID, '_bfes_start', true );
			$date  = $start ? wp_date( 'j M Y', $start, BFES_Events::timezone( $e->ID ) ) : '';
			echo '<option value="' . (int) $e->ID . '"' . selected( $event, $e->ID, false ) . '>' . esc_html( get_the_title( $e ) . ( '' !== $date ? ' · ' . $date : '' ) ) . '</option>';
		}
		echo '</select> <input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Name, email or ticket code', 'artistlab-event-tickets-check-in' ) . '"> <button class="button">' . esc_html__( 'Filter', 'artistlab-event-tickets-check-in' ) . '</button></form>';

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Event', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Buyer', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Tickets', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Total', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Status', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Date', 'artistlab-event-tickets-check-in' ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No orders yet.', 'artistlab-event-tickets-check-in' ) . '</td></tr>';
		}
		foreach ( (array) $rows as $r ) {
			echo '<tr><td><a href="' . esc_url( self::url( array( 'order' => (int) $r->id ) ) ) . '"><strong>' . esc_html( BFES_Orders::number( $r ) ) . '</strong></a></td>'
				. '<td>' . esc_html( get_the_title( (int) $r->event_id ) ) . '</td>'
				. '<td>' . esc_html( $r->buyer_name ) . '<br><small>' . esc_html( $r->buyer_email ) . '</small></td>'
				. '<td>' . (int) $r->tickets . '</td>'
				. '<td>' . esc_html( BFES_Ticket_Types::money( (int) $r->total_cents, $r->currency ) ) . '</td>'
				. '<td>' . esc_html( self::status_label( $r->status ) ) . '</td>'
				. '<td>' . esc_html( wp_date( 'j M Y, H:i', strtotime( $r->created_at . ' UTC' ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ) ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	private function single( $order ) {
		/* translators: %s: order number. */
		echo '<h1>' . esc_html( sprintf( __( 'Order %s', 'artistlab-event-tickets-check-in' ), BFES_Orders::number( $order ) ) ) . '</h1>';
		echo '<p><a href="' . esc_url( self::url() ) . '">← ' . esc_html__( 'All orders', 'artistlab-event-tickets-check-in' ) . '</a></p>';
		$msg = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'part_refunded' === $msg ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Refunded. The chosen tickets are cancelled, their places are back on sale and the buyer was told by email.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
		} elseif ( 'refunded' === $msg ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Refunded. The tickets are cancelled, the stock is back on sale and the buyer was told by email.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
		} elseif ( 'refund_failed' === $msg ) {
			$err = (string) get_transient( 'bfes_refund_error_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( sprintf( /* translators: %s: error. */ __( 'The refund did not work: %s', 'artistlab-event-tickets-check-in' ), $err ) ) . '</p></div>';
		}
		if ( isset( $_GET['resent'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			/* translators: %d: number of emails. */
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( _n( '%d message sent.', '%d messages sent.', (int) $_GET['resent'], 'artistlab-event-tickets-check-in' ), (int) $_GET['resent'] ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
		$rows = array(
			__( 'Event', 'artistlab-event-tickets-check-in' )  => '<a href="' . esc_url( get_edit_post_link( (int) $order->event_id ) ) . '">' . esc_html( get_the_title( (int) $order->event_id ) ) . '</a>',
			__( 'Status', 'artistlab-event-tickets-check-in' ) => esc_html( self::status_label( $order->status ) ),
			__( 'Buyer', 'artistlab-event-tickets-check-in' )  => esc_html( $order->buyer_name ) . ' · <a href="mailto:' . esc_attr( $order->buyer_email ) . '">' . esc_html( $order->buyer_email ) . '</a>'
				. ( '' !== (string) ( $order->buyer_phone ?? '' ) ? ' · <a href="tel:' . esc_attr( $order->buyer_phone ) . '">' . esc_html( $order->buyer_phone ) . '</a>' . ( (int) $order->wa_optin ? ' <small>(' . esc_html__( 'WhatsApp: yes', 'artistlab-event-tickets-check-in' ) . ')</small>' : '' ) : '' ),
			__( 'Total', 'artistlab-event-tickets-check-in' )  => esc_html( BFES_Ticket_Types::money( (int) $order->total_cents, $order->currency ) ) . ( '' !== BFES_Settings::vat_line( (int) $order->total_cents, $order->currency ) ? '<br><small>' . esc_html( BFES_Settings::vat_line( (int) $order->total_cents, $order->currency ) ) . '</small>' : '' ),
			__( 'Coupon', 'artistlab-event-tickets-check-in' ) => '' !== (string) ( $order->coupon_code ?? '' ) ? ( class_exists( 'BFES_Coupons' ) ? '<a href="' . esc_url( BFES_Admin::url( 'bfes-coupons', array( 's' => $order->coupon_code ) ) ) . '">' : '<a>' ) . '<code>' . esc_html( $order->coupon_code ) . '</code></a> · ' . esc_html( '-' . BFES_Ticket_Types::amount( (int) $order->discount_cents, $order->currency ) ) : '–',
			__( 'Payment', 'artistlab-event-tickets-check-in' ) => (int) $order->total_cents <= 0 ? esc_html__( 'Free', 'artistlab-event-tickets-check-in' ) : ( 'stripe' === $order->gateway && '' !== (string) $order->gateway_ref ? esc_html__( 'Stripe', 'artistlab-event-tickets-check-in' ) . ' · <a href="' . esc_url( 'https://dashboard.stripe.com/' . ( 'test' === BFES_Stripe::mode() ? 'test/' : '' ) . 'payments/' . rawurlencode( $order->gateway_ref ) ) . '" target="_blank" rel="noopener"><code>' . esc_html( $order->gateway_ref ) . '</code> ↗</a>' : self::other_payment( $order ) ),
			__( 'Billing address', 'artistlab-event-tickets-check-in' ) => '' !== (string) ( $order->billing_company ?? '' ) ? nl2br( esc_html( $order->billing_company . "\n" . $order->billing_address ) ) . ( '' !== (string) $order->billing_vat ? '<br>' . esc_html( sprintf( /* translators: %s: VAT ID. */ __( 'VAT ID: %s', 'artistlab-event-tickets-check-in' ), $order->billing_vat ) ) : '' ) : '–',
			__( 'Placed', 'artistlab-event-tickets-check-in' ) => esc_html( wp_date( 'j M Y, H:i:s', strtotime( $order->created_at . ' UTC' ) ) ),
			__( 'Terms accepted', 'artistlab-event-tickets-check-in' ) => $order->terms_at ? esc_html( wp_date( 'j M Y, H:i:s', strtotime( $order->terms_at . ' UTC' ) ) ) : '–',
			__( 'Organiser\'s terms', 'artistlab-event-tickets-check-in' ) => '' !== (string) ( $order->event_terms ?? '' ) ? esc_html( sprintf( /* translators: %s: version code. */ __( 'Accepted, version %s', 'artistlab-event-tickets-check-in' ), $order->event_terms ) ) . ' <details><summary>' . esc_html__( 'Show the text the buyer accepted', 'artistlab-event-tickets-check-in' ) . '</summary><div class="bfes-a-card" style="max-width:720px;margin-top:8px">' . wp_kses_post( wpautop( BFES_Events::terms_version( (int) $order->event_id, $order->event_terms ) ) ) . '</div></details>' : '–',
		);
		if ( 'guestlist' === (string) $order->gateway ) {
			$rows[ __( 'Guest list', 'artistlab-event-tickets-check-in' ) ] = esc_html( '' !== (string) $order->guest_list ? $order->guest_list : __( 'No list', 'artistlab-event-tickets-check-in' ) ) . ( '' !== (string) $order->admin_note ? '<br><small>' . esc_html( $order->admin_note ) . '</small>' : '' );
		} elseif ( '' !== (string) ( $order->admin_note ?? '' ) ) {
			$rows[ __( 'Note', 'artistlab-event-tickets-check-in' ) ] = esc_html( $order->admin_note );
		}
		if ( BFES_Orders::REQUESTED === $order->status ) {
			$rows[ __( 'Request', 'artistlab-event-tickets-check-in' ) ] = '<a class="button button-primary" href="' . esc_url( BFES_Admin_Guest_List::url( array( 'event' => (int) $order->event_id ) ) ) . '">' . esc_html__( 'Approve or decline', 'artistlab-event-tickets-check-in' ) . '</a>';
		}
		if ( (int) ( $order->refunded_cents ?? 0 ) > 0 ) {
			$rows[ __( 'Refunded', 'artistlab-event-tickets-check-in' ) ] = esc_html( BFES_Ticket_Types::money( (int) $order->refunded_cents, $order->currency ) );
		}
		$answers = BFES_Questions::decode( $order->answers ?? '' );
		if ( $answers ) {
			$rows[ __( 'Answers', 'artistlab-event-tickets-check-in' ) ] = BFES_Questions::html( $answers );
		}
		$rows = apply_filters( 'bfes_admin_order_rows', $rows, $order ); // ArtistLab Event Tickets Pro adds the invoice.
		echo '<table class="form-table" role="presentation">';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th>' . esc_html( $k ) . '</th><td>' . $v . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		}
		echo '</table><h2>' . esc_html__( 'Items', 'artistlab-event-tickets-check-in' ) . '</h2><table class="widefat striped" style="max-width:700px"><tbody>';
		foreach ( BFES_Orders::items( $order->id ) as $it ) {
			echo '<tr><td>' . (int) $it->qty . ' × ' . esc_html( $it->name ) . '</td><td>' . esc_html( BFES_Ticket_Types::money( (int) $it->price_cents, $order->currency ) ) . '</td><td>' . esc_html( BFES_Ticket_Types::money( (int) $it->price_cents * (int) $it->qty, $order->currency ) ) . '</td></tr>';
		}
		echo '</tbody></table><h2>' . esc_html__( 'Tickets', 'artistlab-event-tickets-check-in' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Code', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Name', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Email', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Type', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Status', 'artistlab-event-tickets-check-in' ) . '</th><th></th></tr></thead><tbody>';
		$tickets = BFES_Orders::tickets( $order->id );
		if ( ! $tickets ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No tickets (the order is not completed).', 'artistlab-event-tickets-check-in' ) . '</td></tr>';
		}
		foreach ( $tickets as $tk ) {
			$tt = BFES_Ticket_Types::get( (int) $tk->ticket_type_id );
			echo '<tr><td><code>' . esc_html( $tk->code ) . '</code></td><td>' . esc_html( $tk->holder_name ) . BFES_Questions::html( BFES_Questions::decode( $tk->answers ?? '' ) ) . '</td><td>' . esc_html( $tk->holder_email ) . '</td><td>' . esc_html( $tt ? $tt->name : '' ) . ( '' !== (string) ( $tk->seat ?? '' ) ? '<small class="bfes-tk-seat">' . apply_filters( 'bfes_admin_ticket_seat', esc_html( $tk->seat ), $tk, $order ) . '</small>' : '' ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput -- escaped; Pro adds a link.
				. '<td>' . esc_html( $tk->checked_in_at ? __( 'Checked in', 'artistlab-event-tickets-check-in' ) : ( 'cancelled' === $tk->status ? __( 'Cancelled', 'artistlab-event-tickets-check-in' ) : __( 'Valid', 'artistlab-event-tickets-check-in' ) ) ) . '</td>'
				. '<td><a href="' . esc_url( BFES_Orders::ticket_url( $tk ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open ticket', 'artistlab-event-tickets-check-in' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
		echo self::refunds_html( $order ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		do_action( 'bfes_admin_order_after_tickets', $order ); // ArtistLab Event Tickets Pro: the messages sent for this order.
		if ( BFES_Orders::COMPLETED === $order->status ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:16px"><input type="hidden" name="action" value="bfes_resend"><input type="hidden" name="order" value="' . (int) $order->id . '">';
			wp_nonce_field( 'bfes_resend_' . $order->id );
			submit_button( __( 'Send the tickets again', 'artistlab-event-tickets-check-in' ), 'secondary', 'submit', false );
			echo '</form>';
			if ( current_user_can( 'manage_options' ) ) {
				$left = max( 0, (int) $order->total_cents - (int) ( $order->refunded_cents ?? 0 ) );
				$part = (int) ( $order->refunded_cents ?? 0 ) > 0;
				/* translators: %s: amount. */
				$ask = (int) $order->total_cents > 0 ? sprintf( __( 'Refund %s to the buyer and cancel all tickets of this order?', 'artistlab-event-tickets-check-in' ), BFES_Ticket_Types::money( $left, $order->currency ) ) : __( 'Cancel all tickets of this order?', 'artistlab-event-tickets-check-in' );
				echo self::part_form( $order, $left ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:12px" onsubmit="return confirm(' . esc_attr( wp_json_encode( $ask ) ) . ')"><input type="hidden" name="action" value="bfes_refund"><input type="hidden" name="order" value="' . (int) $order->id . '">';
				wp_nonce_field( 'bfes_refund_' . $order->id );
				/* translators: %s: amount. */
				submit_button( (int) $order->total_cents > 0 ? ( $part ? sprintf( __( 'Refund the rest (%s)', 'artistlab-event-tickets-check-in' ), BFES_Ticket_Types::money( $left, $order->currency ) ) : __( 'Refund the whole order', 'artistlab-event-tickets-check-in' ) ) : __( 'Cancel the order', 'artistlab-event-tickets-check-in' ), 'delete', 'submit', false );
				echo '</form>';
			}
		}
	}

	/** "Refund single tickets or an amount": tick tickets (their price is suggested), or type an amount. */
	private static function part_form( $order, $left ) {
		$valid = array_filter( BFES_Orders::tickets( $order->id ), static function ( $k ) { return 'valid' === $k->status; } );
		if ( ! $valid || ( count( $valid ) < 2 && (int) $order->total_cents <= 0 ) ) {
			return '';
		}
		$paid = (int) $order->total_cents > 0;
		if ( $paid && ! BFES_Payments::can_refund_part( $order ) ) {
			return '<p class="description">' . esc_html__( 'This payment provider can only refund the whole order. Update ArtistLab Event Tickets Pro for partial refunds with PayPal.', 'artistlab-event-tickets-check-in' ) . '</p>';
		}
		$rows = '';
		foreach ( $valid as $k ) {
			$tt    = BFES_Ticket_Types::get( (int) $k->ticket_type_id );
			$price = $paid ? BFES_Payments::ticket_price( $order, $k ) : 0;
			$rows .= '<tr><td><label><input type="checkbox" name="tickets[]" value="' . (int) $k->id . '" data-price="' . (int) $price . '"> ' . esc_html( $k->holder_name ) . '</label></td><td>' . esc_html( $tt ? $tt->name : '' ) . '</td><td><code>' . esc_html( $k->code ) . '</code></td>' . ( $paid ? '<td>' . esc_html( BFES_Ticket_Types::money( $price, $order->currency ) ) . '</td>' : '' ) . ( $k->checked_in_at ? '<td><small>' . esc_html__( 'checked in', 'artistlab-event-tickets-check-in' ) . '</small></td>' : '<td></td>' ) . '</tr>';
		}
		$h = '<details class="bfes-part" style="margin-top:16px;max-width:760px"><summary class="button">' . esc_html( $paid ? __( 'Refund single tickets or an amount', 'artistlab-event-tickets-check-in' ) : __( 'Cancel single tickets', 'artistlab-event-tickets-check-in' ) ) . '</summary>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bfes-a-card" style="margin-top:8px;padding:14px 16px" data-part-form><input type="hidden" name="action" value="bfes_refund_part"><input type="hidden" name="order" value="' . (int) $order->id . '">'
			. wp_nonce_field( 'bfes_refund_part_' . $order->id, '_wpnonce', true, false )
			. '<p>' . esc_html( $paid ? __( 'Tick the tickets to cancel: their places go back on sale and their price is filled in below. You can also refund an amount without cancelling tickets (e.g. a fee).', 'artistlab-event-tickets-check-in' ) : __( 'Tick the tickets to cancel: their places go back on sale.', 'artistlab-event-tickets-check-in' ) ) . '</p>'
			. '<table class="widefat striped"><tbody>' . $rows . '</tbody></table>';
		if ( $paid ) {
			$h .= '<p><label>' . esc_html( sprintf( /* translators: %s: amount. */ __( 'Amount to refund (at most %s)', 'artistlab-event-tickets-check-in' ), BFES_Ticket_Types::money( $left, $order->currency ) ) ) . '<br><input name="amount" class="regular-text" inputmode="decimal" value="0,00" data-part-amount data-max="' . (int) $left . '" style="max-width:140px"></label></p>';
		}
		$h .= '<p><label>' . esc_html__( 'A line for the buyer\'s email (optional)', 'artistlab-event-tickets-check-in' ) . '<br><textarea name="note" rows="2" class="large-text"></textarea></label></p>'
			. '<p><button class="button button-primary">' . esc_html( $paid ? __( 'Refund and cancel the ticked tickets', 'artistlab-event-tickets-check-in' ) : __( 'Cancel the ticked tickets', 'artistlab-event-tickets-check-in' ) ) . '</button></p></form></details>';
		bfes_inline_script( 'part-refund', '(function(){var f=document.querySelector("[data-part-form]"),a=f&&f.querySelector("[data-part-amount]");if(!a){return;}f.addEventListener("change",function(e){if(!e.target.matches("input[type=checkbox]")){return;}var c=0;f.querySelectorAll("input[type=checkbox]:checked").forEach(function(x){c+=parseInt(x.getAttribute("data-price"),10)||0;});c=Math.min(c,parseInt(a.getAttribute("data-max"),10)||0);a.value=(c/100).toFixed(2).replace(".",",");});})();' );
		return $h;
	}

	/** The refunds of an order so far. */
	private static function refunds_html( $order ) {
		$log = BFES_Orders::refunds( $order );
		if ( ! $log ) {
			return '';
		}
		$codes = array();
		foreach ( BFES_Orders::tickets( $order->id ) as $k ) {
			$codes[ (int) $k->id ] = $k->holder_name . ' (' . $k->code . ')';
		}
		$h = '<h2>' . esc_html__( 'Refunds', 'artistlab-event-tickets-check-in' ) . '</h2><table class="widefat striped" style="max-width:900px"><tbody>';
		foreach ( $log as $r ) {
			$u  = (int) ( $r['by'] ?? 0 ) ? get_userdata( (int) $r['by'] ) : null;
			$h .= '<tr><td>' . esc_html( wp_date( 'j M Y, H:i', strtotime( $r['at'] . ' UTC' ) ) ) . '</td><td><strong>' . esc_html( (int) $order->total_cents > 0 ? BFES_Ticket_Types::money( (int) $r['cents'], $order->currency ) : __( 'Cancelled', 'artistlab-event-tickets-check-in' ) ) . '</strong>' . ( ! empty( $r['full'] ) ? ' <small>' . esc_html__( '(the rest of the order)', 'artistlab-event-tickets-check-in' ) . '</small>' : '' ) . '</td>'
				. '<td>' . esc_html( implode( ', ', array_map( static function ( $id ) use ( $codes ) { return $codes[ $id ] ?? '#' . $id; }, (array) $r['tickets'] ) ) ) . '</td><td>' . esc_html( (string) ( $r['note'] ?? '' ) ) . '</td><td>' . esc_html( $u ? $u->display_name : '' ) . '</td></tr>';
		}
		return $h . '</tbody></table>';
	}

	public function resend() {
		$id = isset( $_POST['order'] ) ? (int) $_POST['order'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'bfes_resend_' . $id );
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
		$n = BFES_Emails::send_for_order( $id );
		wp_safe_redirect( self::url( array( 'order' => $id, 'resent' => $n ) ) );
		exit;
	}

	/** Payment by another provider (ArtistLab Event Tickets Pro: PayPal): its own label and link when it has one. */
	private static function other_payment( $order ) {
		$class = BFES_Payments::gateway( (string) $order->gateway );
		if ( $class && method_exists( $class, 'admin_payment' ) ) {
			return $class::admin_payment( $order ); // Escaped there.
		}
		return esc_html( trim( $order->gateway . ' ' . $order->gateway_ref ) );
	}
}
