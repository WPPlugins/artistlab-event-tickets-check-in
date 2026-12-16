<?php
/**
 * Event Tickets → Waiting list: who waits for which sold-out ticket, in line order; remove someone, or look for free
 * places right now (otherwise that happens every few minutes and after every refund).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_Waitlist {

	const PAGE = 'bfes-waitlist';
	const CAP  = 'edit_others_posts';

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 11 );
		add_action( 'admin_post_bfes_waitlist_remove', array( $this, 'remove' ) );
		add_action( 'admin_post_bfes_waitlist_check', array( $this, 'check' ) );
	}

	public function menu() {
		add_submenu_page( BFES_Admin::SLUG, __( 'Waiting list', 'artistlab-event-tickets-check-in' ), __( 'Waiting list', 'artistlab-event-tickets-check-in' ), self::CAP, self::PAGE, array( $this, 'page' ) );
	}

	public static function url( array $a = array() ) {
		return BFES_Admin::url( self::PAGE, $a );
	}

	private static function guard( $nonce ) {
		check_admin_referer( $nonce );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
	}

	public function remove() {
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		self::guard( 'bfes_waitlist_remove_' . $id );
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . BFES_Waitlist::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		if ( $row ) {
			$wpdb->update( BFES_Waitlist::table(), array( 'status' => 'left' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
			if ( 'invited' === $row->status && '' !== $row->hold_token ) {
				BFES_Inventory::release( $row->hold_token );
			}
		}
		wp_safe_redirect( self::url( array( 'event' => $row ? (int) $row->event_id : 0, 'msg' => 'removed' ) ) );
		exit;
	}

	public function check() {
		$event = isset( $_POST['event'] ) ? (int) $_POST['event'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		self::guard( 'bfes_waitlist_check_' . $event );
		$n = BFES_Waitlist::process( $event );
		wp_safe_redirect( self::url( array( 'event' => $event, 'msg' => 'checked', 'n' => $n ) ) );
		exit;
	}

	private static function label( $status ) {
		$l = array(
			'waiting'  => __( 'Waiting', 'artistlab-event-tickets-check-in' ),
			'invited'  => __( 'Invited', 'artistlab-event-tickets-check-in' ),
			'notified' => __( 'Told places are free', 'artistlab-event-tickets-check-in' ),
			'booked'   => __( 'Booked', 'artistlab-event-tickets-check-in' ),
			'expired'  => __( 'Did not book in time', 'artistlab-event-tickets-check-in' ),
			'left'     => __( 'Left the list', 'artistlab-event-tickets-check-in' ),
		);
		return $l[ $status ] ?? $status;
	}

	public function page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
		$event = isset( $_GET['event'] ) ? (int) $_GET['event'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$msg   = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap bfes-admin bfes-wl-admin"><div class="bfes-set-head"><h1>' . ( $event ? '<a class="bfes-auto-back" href="' . esc_url( self::url() ) . '" aria-label="' . esc_attr__( 'All waiting lists', 'artistlab-event-tickets-check-in' ) . '">←</a> ' . esc_html( get_the_title( $event ) ) : esc_html__( 'Waiting list', 'artistlab-event-tickets-check-in' ) ) . '</h1></div><hr class="wp-header-end">';
		if ( 'removed' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Removed from the waiting list.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
		} elseif ( 'checked' === $msg ) {
			$n = isset( $_GET['n'] ) ? (int) $_GET['n'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $n ? sprintf( /* translators: %d: people. */ _n( '%d person was invited.', '%d people were invited.', $n, 'artistlab-event-tickets-check-in' ), $n ) : __( 'No free places right now.', 'artistlab-event-tickets-check-in' ) ) . '</p></div>';
		}
		if ( ! BFES_Waitlist::on() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The waiting list is switched off (Settings → Event page → Tickets).', 'artistlab-event-tickets-check-in' ) . '</p></div>';
		}
		if ( $event ) {
			self::event_list( $event );
		} else {
			self::overview();
		}
		echo '</div>';
	}

	private static function overview() {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SELECT event_id, SUM(status = \'waiting\') AS waiting, SUM(status = \'invited\') AS invited, SUM(status = \'booked\') AS booked, COUNT(*) AS n FROM ' . BFES_Waitlist::table() . ' GROUP BY event_id ORDER BY MAX(id) DESC' ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		echo '<p class="bfes-halls__intro">' . esc_html__( 'When a ticket is sold out, visitors can join its waiting list. When places free up, the first in line is invited by email and the places are kept for them for a while.', 'artistlab-event-tickets-check-in' ) . '</p>';
		if ( ! $rows ) {
			echo '<section class="bfes-set-card bfes-ppl-empty"><p>' . esc_html__( 'Nobody is waiting yet. Waiting lists appear here when someone joins one for a sold-out ticket.', 'artistlab-event-tickets-check-in' ) . '</p></section>';
			return;
		}
		echo '<div class="bfes-wl-cards">';
		foreach ( $rows as $r ) {
			echo '<a class="bfes-set-card bfes-wl-card" href="' . esc_url( self::url( array( 'event' => (int) $r->event_id ) ) ) . '"><strong>' . esc_html( get_the_title( (int) $r->event_id ) ) . '</strong>'
				. '<span class="bfes-wl-card__n"><b>' . (int) $r->waiting . '</b> ' . esc_html__( 'waiting', 'artistlab-event-tickets-check-in' ) . '</span>'
				. '<span class="bfes-wl-card__sub">' . esc_html( sprintf( /* translators: 1: invited, 2: booked. */ __( '%1$d invited · %2$d booked', 'artistlab-event-tickets-check-in' ), (int) $r->invited, (int) $r->booked ) ) . '</span></a>';
		}
		echo '</div>';
	}

	private static function event_list( $event ) {
		$rows  = BFES_Waitlist::for_event( $event );
		$types = array();
		foreach ( BFES_Ticket_Types::for_event( $event, true ) as $tt ) {
			$types[ (int) $tt->id ] = $tt;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bfes-wl-check"><input type="hidden" name="action" value="bfes_waitlist_check"><input type="hidden" name="event" value="' . (int) $event . '">';
		wp_nonce_field( 'bfes_waitlist_check_' . $event );
		echo '<button type="submit" class="bfes-btn-line">' . esc_html__( 'Look for free places now', 'artistlab-event-tickets-check-in' ) . '</button> <span class="bfes-note">' . esc_html__( 'Happens by itself every few minutes and after every refund.', 'artistlab-event-tickets-check-in' ) . '</span></form>';
		if ( ! $rows ) {
			echo '<section class="bfes-set-card bfes-ppl-empty"><p>' . esc_html__( 'Nobody is waiting for this event.', 'artistlab-event-tickets-check-in' ) . '</p></section>';
			return;
		}
		echo '<table class="widefat striped bfes-wl-table"><thead><tr><th>#</th><th>' . esc_html__( 'Name', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Email', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Ticket', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Places', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Status', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Joined', 'artistlab-event-tickets-check-in' ) . '</th><th></th></tr></thead><tbody>';
		$pos = 0;
		foreach ( $rows as $r ) {
			$line  = 'waiting' === $r->status ? ++$pos : '';
			$extra = '';
			if ( 'invited' === $r->status && $r->expires_at ) {
				$extra = '<small>' . esc_html( sprintf( /* translators: %s: date and time. */ __( 'until %s', 'artistlab-event-tickets-check-in' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $r->expires_at . ' UTC' ) ) ) ) . '</small>';
			} elseif ( 'booked' === $r->status && $r->order_id ) {
				$extra = '<small><a href="' . esc_url( BFES_Admin::url( 'bfes-orders', array( 'order' => (int) $r->order_id ) ) ) . '">' . esc_html__( 'Order', 'artistlab-event-tickets-check-in' ) . '</a></small>';
			}
			echo '<tr class="is-' . esc_attr( $r->status ) . '"><td>' . esc_html( (string) $line ) . '</td><td>' . esc_html( $r->name ) . '</td><td><a href="mailto:' . esc_attr( $r->email ) . '">' . esc_html( $r->email ) . '</a></td><td>' . esc_html( isset( $types[ (int) $r->ticket_type_id ] ) ? $types[ (int) $r->ticket_type_id ]->name : '' ) . '</td><td>' . (int) $r->qty . '</td>'
				. '<td><span class="bfes-stamp is-' . esc_attr( in_array( $r->status, array( 'booked', 'invited' ), true ) ? 'live' : ( 'waiting' === $r->status ? 'draft' : 'over' ) ) . '">' . esc_html( self::label( $r->status ) ) . '</span>' . $extra . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
				. '<td>' . esc_html( wp_date( get_option( 'date_format' ), strtotime( $r->created_at . ' UTC' ) ) ) . '</td><td>';
			if ( in_array( $r->status, array( 'waiting', 'invited', 'notified' ), true ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( wp_json_encode( __( 'Remove this person from the waiting list?', 'artistlab-event-tickets-check-in' ) ) ) . ')"><input type="hidden" name="action" value="bfes_waitlist_remove"><input type="hidden" name="id" value="' . (int) $r->id . '">';
				wp_nonce_field( 'bfes_waitlist_remove_' . $r->id );
				echo '<button type="submit" class="bfes-btn-text bfes-danger">' . esc_html__( 'Remove', 'artistlab-event-tickets-check-in' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
