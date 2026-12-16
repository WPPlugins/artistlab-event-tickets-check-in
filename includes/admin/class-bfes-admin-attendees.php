<?php
/**
 * Event Tickets → Attendees: everyone with a ticket, per event or for all events. Search, filter by check-in status,
 * check in or take it back, send the tickets again, and export the list as CSV (Excel, guest lists, badges).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_Attendees {

	const PAGE     = 'bfes-attendees';
	const PER_PAGE = 50;
	const CAP      = 'edit_others_posts';

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 10 );
		add_action( 'admin_post_bfes_att_export', array( $this, 'export' ) );
		add_action( 'admin_post_bfes_att_action', array( $this, 'action' ) );
	}

	public function menu() {
		add_submenu_page( BFES_Admin::SLUG, __( 'Attendees', 'artistlab-event-tickets-check-in' ), __( 'Attendees', 'artistlab-event-tickets-check-in' ), self::CAP, self::PAGE, array( $this, 'page' ) );
	}

	public static function url( array $args = array() ) {
		return BFES_Admin::url( self::PAGE, $args );
	}

	/** Filters from the request: event, status (all|in|out|cancelled), search. */
	private static function filters( $src ) {
		$status = isset( $src['status'] ) ? sanitize_key( wp_unslash( $src['status'] ) ) : 'all';
		return array(
			'event'  => isset( $src['event'] ) ? absint( $src['event'] ) : 0,
			'status' => in_array( $status, array( 'all', 'in', 'out', 'cancelled' ), true ) ? $status : 'all',
			's'      => isset( $src['s'] ) ? trim( sanitize_text_field( wp_unslash( $src['s'] ) ) ) : '',
		);
	}

	/** WHERE clause and arguments for the filters (tickets t, orders o). */
	private static function where( array $f ) {
		global $wpdb;
		$where = array( "o.status IN ('completed','refunded','cancelled')" );
		$args  = array();
		if ( $f['event'] ) {
			$where[] = 't.event_id = %d';
			$args[]  = $f['event'];
		}
		if ( 'in' === $f['status'] ) {
			$where[] = "t.status = 'valid' AND o.status = 'completed' AND t.checked_in_at IS NOT NULL";
		} elseif ( 'out' === $f['status'] ) {
			$where[] = "t.status = 'valid' AND o.status = 'completed' AND t.checked_in_at IS NULL";
		} elseif ( 'cancelled' === $f['status'] ) {
			$where[] = "(t.status <> 'valid' OR o.status <> 'completed')";
		}
		if ( '' !== $f['s'] ) {
			$like    = '%' . $wpdb->esc_like( $f['s'] ) . '%';
			$where[] = '(t.holder_name LIKE %s OR t.holder_email LIKE %s OR t.holder_phone LIKE %s OR t.code LIKE %s OR o.buyer_name LIKE %s OR o.buyer_email LIKE %s)';
			array_push( $args, $like, $like, $like, strtoupper( $like ), $like, $like );
		}
		return array( implode( ' AND ', $where ), $args );
	}

	private static function rows( array $f, $limit, $offset ) {
		global $wpdb;
		$t  = BFES_Install::table( 'tickets' );
		$o  = BFES_Install::table( 'orders' );
		$tt = BFES_Install::table( 'ticket_types' );
		list( $sql, $args ) = self::where( $f );
		$q = "SELECT t.*, o.answers AS order_answers, o.guest_list, o.buyer_name, o.buyer_email, o.buyer_phone, o.status AS order_status, o.access_key, tt.name AS type_name FROM {$t} t JOIN {$o} o ON o.id = t.order_id LEFT JOIN {$tt} tt ON tt.id = t.ticket_type_id WHERE {$sql} ORDER BY t.event_id DESC, t.holder_name ASC, t.id ASC";
		if ( $limit > 0 ) {
			$q   .= ' LIMIT %d OFFSET %d';
			$args = array_merge( $args, array( (int) $limit, (int) $offset ) );
		}
		return (array) ( $args ? $wpdb->get_results( $wpdb->prepare( $q, $args ) ) : $wpdb->get_results( $q ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	private static function count( array $f ) {
		global $wpdb;
		$t = BFES_Install::table( 'tickets' );
		$o = BFES_Install::table( 'orders' );
		list( $sql, $args ) = self::where( $f );
		$q = "SELECT COUNT(*) FROM {$t} t JOIN {$o} o ON o.id = t.order_id WHERE {$sql}";
		return (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $q, $args ) ) : $wpdb->get_var( $q ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
	}

	/** The ticket's phone, or the buyer's for the buyer's own ticket. */
	private static function phone( $r ) {
		if ( '' !== (string) $r->holder_phone ) {
			return (string) $r->holder_phone;
		}
		return ( '' === (string) $r->holder_email || strtolower( $r->holder_email ) === strtolower( $r->buyer_email ) ) ? (string) $r->buyer_phone : '';
	}

	private static function state( $r ) {
		if ( 'valid' !== $r->status || BFES_Orders::COMPLETED !== $r->order_status ) {
			return 'cancelled';
		}
		return $r->checked_in_at ? 'in' : 'out';
	}

	/* ------------------------------------------------------------------ actions */

	public function action() {
		$id = isset( $_POST['ticket'] ) ? absint( $_POST['ticket'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'bfes_att_' . $id );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
		global $wpdb;
		$t      = BFES_Install::table( 'tickets' );
		$ticket = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		$do     = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msg    = '';
		if ( $ticket ) {
			if ( 'in' === $do ) {
				$res = BFES_Check_In::scan( $ticket->code );
				$msg = 'ok' === $res['result'] ? 'in' : 'notin';
			} elseif ( 'undo' === $do ) {
				BFES_Check_In::undo( (int) $ticket->id );
				$msg = 'undone';
			} elseif ( 'resend' === $do ) {
				$n   = BFES_Emails::send_for_order( (int) $ticket->order_id );
				$msg = 'resent';
			}
		}
		$back = isset( $_POST['back'] ) ? esc_url_raw( wp_unslash( $_POST['back'] ) ) : self::url(); // phpcs:ignore WordPress.Security.NonceVerification
		wp_safe_redirect( add_query_arg( 'msg', $msg, $back ) );
		exit;
	}

	public function export() {
		check_admin_referer( 'bfes_att_export' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
		$f    = self::filters( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		$slug = $f['event'] ? sanitize_title( get_the_title( $f['event'] ) ) : 'all-events';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="attendees-' . $slug . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- BOM, so Excel reads umlauts.
		// One column per checkout question when the list is for one event; otherwise one "Answers" column.
		$questions = $f['event'] ? BFES_Questions::for_event( $f['event'] ) : array();
		$head      = array( __( 'Event', 'artistlab-event-tickets-check-in' ), __( 'Event date', 'artistlab-event-tickets-check-in' ), __( 'Name', 'artistlab-event-tickets-check-in' ), __( 'Email', 'artistlab-event-tickets-check-in' ), __( 'Phone', 'artistlab-event-tickets-check-in' ), __( 'Ticket type', 'artistlab-event-tickets-check-in' ), __( 'Seat', 'artistlab-event-tickets-check-in' ), __( 'Code', 'artistlab-event-tickets-check-in' ), __( 'Status', 'artistlab-event-tickets-check-in' ), __( 'Checked in', 'artistlab-event-tickets-check-in' ), __( 'Order', 'artistlab-event-tickets-check-in' ), __( 'Booked by', 'artistlab-event-tickets-check-in' ), __( 'Booked by (email)', 'artistlab-event-tickets-check-in' ), __( 'Booked', 'artistlab-event-tickets-check-in' ), __( 'Guest list', 'artistlab-event-tickets-check-in' ) );
		foreach ( $questions as $q ) {
			$head[] = $q['label'];
		}
		$head[] = $questions ? __( 'Other answers', 'artistlab-event-tickets-check-in' ) : __( 'Answers', 'artistlab-event-tickets-check-in' );
		fputcsv( $out, $head );
		$labels = self::labels();
		$events = array();
		$offset = 0;
		do {
			$rows = self::rows( $f, 1000, $offset );
			foreach ( $rows as $r ) {
				if ( ! isset( $events[ $r->event_id ] ) ) {
					$ev                      = BFES_Events::get( (int) $r->event_id );
					$events[ $r->event_id ] = array( $ev ? $ev['title'] : '', $ev ? BFES_Events::when( $ev )['date'] : '' );
				}
				$order = (object) array( 'id' => $r->order_id );
				$row   = array( $events[ $r->event_id ][0], $events[ $r->event_id ][1], $r->holder_name, $r->holder_email, self::phone( $r ), (string) $r->type_name, (string) ( $r->seat ?? '' ), $r->code, $labels[ self::state( $r ) ], $r->checked_in_at ? wp_date( 'Y-m-d H:i', strtotime( $r->checked_in_at . ' UTC' ) ) : '', BFES_Orders::number( $order ), $r->buyer_name, $r->buyer_email, wp_date( 'Y-m-d H:i', strtotime( $r->created_at . ' UTC' ) ), (string) ( $r->guest_list ?? '' ) );
				$given = array();
				foreach ( array_merge( BFES_Questions::decode( $r->order_answers ?? '' ), BFES_Questions::decode( $r->answers ?? '' ) ) as $a ) {
					$given[ $a['id'] ] = $a;
				}
				foreach ( $questions as $q ) {
					$row[] = isset( $given[ $q['id'] ] ) ? $given[ $q['id'] ]['value'] : '';
					unset( $given[ $q['id'] ] );
				}
				$row[] = BFES_Questions::text( array_values( $given ), ' | ' );
				// A leading = + - @ would make a spreadsheet run a formula: neutralise it (phone numbers stay as they are).
				fputcsv( $out, array_map( static function ( $v ) { return preg_match( '/^[=+\-@]/', (string) $v ) && ! preg_match( '/^\+[\d\s()\/-]+$/', (string) $v ) ? "'" . $v : $v; }, $row ) );
			}
			$offset += 1000;
		} while ( count( $rows ) === 1000 );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	private static function labels() {
		return array(
			'in'        => __( 'Checked in', 'artistlab-event-tickets-check-in' ),
			'out'       => __( 'Not yet', 'artistlab-event-tickets-check-in' ),
			'cancelled' => __( 'Cancelled', 'artistlab-event-tickets-check-in' ),
		);
	}

	/* ------------------------------------------------------------------ page */

	public function page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$f      = self::filters( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 ); // phpcs:ignore WordPress.Security.NonceVerification
		$total  = self::count( $f );
		$rows   = self::rows( $f, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		$labels = self::labels();
		$here   = self::url( array_filter( array( 'event' => $f['event'], 'status' => 'all' !== $f['status'] ? $f['status'] : '', 's' => $f['s'], 'paged' => $paged > 1 ? $paged : '' ) ) );

		echo '<div class="wrap bfes-admin bfes-att"><div class="bfes-set-head"><h1>' . esc_html__( 'Attendees', 'artistlab-event-tickets-check-in' ) . '</h1>'
			. '<a class="bfes-btn-ink" href="' . esc_url( wp_nonce_url( add_query_arg( array_filter( array( 'action' => 'bfes_att_export', 'event' => $f['event'], 'status' => $f['status'], 's' => $f['s'] ) ), admin_url( 'admin-post.php' ) ), 'bfes_att_export' ) ) . '">' . esc_html__( 'Export CSV', 'artistlab-event-tickets-check-in' ) . '</a></div><hr class="wp-header-end">';

		$msg  = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msgs = array(
			'in'     => array( 'success', __( 'Checked in.', 'artistlab-event-tickets-check-in' ) ),
			'notin'  => array( 'warning', __( 'Not checked in: the ticket is cancelled or was already used.', 'artistlab-event-tickets-check-in' ) ),
			'undone' => array( 'success', __( 'Check-in taken back.', 'artistlab-event-tickets-check-in' ) ),
			'resent' => array( 'success', __( 'The tickets of this order were sent again.', 'artistlab-event-tickets-check-in' ) ),
		);
		if ( isset( $msgs[ $msg ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $msgs[ $msg ][0] ) . '"><p>' . esc_html( $msgs[ $msg ][1] ) . '</p></div>';
		}

		// Numbers for the chosen event (or all).
		$all_f = array_merge( $f, array( 'status' => 'all', 's' => '' ) );
		$n_in  = self::count( array_merge( $all_f, array( 'status' => 'in' ) ) );
		$n_out = self::count( array_merge( $all_f, array( 'status' => 'out' ) ) );
		$n_cx  = self::count( array_merge( $all_f, array( 'status' => 'cancelled' ) ) );
		$valid = $n_in + $n_out;
		echo '<div class="bfes-a-stats bfes-att-stats">';
		foreach ( array(
			array( __( 'Valid tickets', 'artistlab-event-tickets-check-in' ), $valid ),
			array( __( 'Checked in', 'artistlab-event-tickets-check-in' ), $n_in ),
			array( __( 'Not yet', 'artistlab-event-tickets-check-in' ), $n_out ),
			array( __( 'Cancelled', 'artistlab-event-tickets-check-in' ), $n_cx ),
		) as $c ) {
			echo '<div class="bfes-a-card bfes-a-stat"><p class="bfes-a-label">' . esc_html( $c[0] ) . '</p><p class="bfes-a-num">' . esc_html( number_format_i18n( $c[1] ) ) . '</p></div>';
		}
		echo '</div>';
		if ( $valid ) {
			echo '<div class="bfes-att-bar" role="img" aria-label="' . esc_attr( sprintf( /* translators: 1: checked in, 2: valid tickets. */ __( '%1$d of %2$d checked in', 'artistlab-event-tickets-check-in' ), $n_in, $valid ) ) . '"><span style="width:' . esc_attr( (string) round( 100 * $n_in / $valid, 1 ) ) . '%"></span></div>';
		}

		// Filters.
		$events = get_posts( array( 'post_type' => BFES_Events::TYPE, 'post_status' => array( 'publish', 'draft', 'private', 'future' ), 'posts_per_page' => 300, 'meta_key' => '_bfes_start', 'orderby' => 'meta_value_num', 'order' => 'DESC' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		echo '<form method="get" class="bfes-att-filter"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">'
			. '<select name="event" aria-label="' . esc_attr__( 'Event', 'artistlab-event-tickets-check-in' ) . '"><option value="0">' . esc_html__( 'All events', 'artistlab-event-tickets-check-in' ) . '</option>';
		foreach ( $events as $e ) {
			$ev   = BFES_Events::get( $e->ID );
			$date = $ev ? BFES_Events::when( $ev )['date'] : '';
			echo '<option value="' . (int) $e->ID . '"' . selected( $f['event'], $e->ID, false ) . '>' . esc_html( get_the_title( $e ) . ( '' !== $date ? ' · ' . $date : '' ) ) . '</option>';
		}
		echo '</select><select name="status" aria-label="' . esc_attr__( 'Status', 'artistlab-event-tickets-check-in' ) . '">';
		foreach ( array( 'all' => __( 'Everyone', 'artistlab-event-tickets-check-in' ), 'out' => __( 'Not checked in yet', 'artistlab-event-tickets-check-in' ), 'in' => __( 'Checked in', 'artistlab-event-tickets-check-in' ), 'cancelled' => __( 'Cancelled', 'artistlab-event-tickets-check-in' ) ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['status'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select><input type="search" class="bfes-in" name="s" value="' . esc_attr( $f['s'] ) . '" placeholder="' . esc_attr__( 'Name, email, phone or ticket code', 'artistlab-event-tickets-check-in' ) . '"><button class="bfes-btn-line">' . esc_html__( 'Filter', 'artistlab-event-tickets-check-in' ) . '</button></form>';

		// List.
		echo '<table class="widefat striped bfes-att-table"><thead><tr><th>' . esc_html__( 'Name', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Ticket', 'artistlab-event-tickets-check-in' ) . '</th>' . ( $f['event'] ? '' : '<th>' . esc_html__( 'Event', 'artistlab-event-tickets-check-in' ) . '</th>' ) . '<th>' . esc_html__( 'Order', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Check-in', 'artistlab-event-tickets-check-in' ) . '</th><td></td></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html( '' !== $f['s'] || 'all' !== $f['status'] ? __( 'Nobody found.', 'artistlab-event-tickets-check-in' ) : __( 'No attendees yet. Everyone with a ticket shows up here.', 'artistlab-event-tickets-check-in' ) ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$state = self::state( $r );
			$form  = static function ( $do, $label, $class ) use ( $r, $here ) {
				return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bfes-att-act"><input type="hidden" name="action" value="bfes_att_action"><input type="hidden" name="ticket" value="' . (int) $r->id . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="back" value="' . esc_url( $here ) . '">' . wp_nonce_field( 'bfes_att_' . (int) $r->id, '_wpnonce', false, false ) . '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
			};
			$order  = (object) array( 'id' => $r->order_id );
			$buyer  = $r->buyer_email !== $r->holder_email && '' !== $r->buyer_name ? '<br><small>' . esc_html( sprintf( /* translators: %s: buyer. */ __( 'booked by %s', 'artistlab-event-tickets-check-in' ), $r->buyer_name ) ) . '</small>' : '';
			$status = 'in' === $state
				? '<span class="bfes-att-state is-in">✓ ' . esc_html( wp_date( 'j M, H:i', strtotime( $r->checked_in_at . ' UTC' ) ) ) . '</span>'
				: '<span class="bfes-att-state is-' . esc_attr( $state ) . '">' . esc_html( $labels[ $state ] ) . '</span>';
			$acts   = 'in' === $state ? $form( 'undo', __( 'Undo', 'artistlab-event-tickets-check-in' ), 'bfes-btn-text' ) : ( 'out' === $state ? $form( 'in', __( 'Check in', 'artistlab-event-tickets-check-in' ), 'bfes-btn-line' ) : '' );
			$acts  .= 'cancelled' !== $state ? $form( 'resend', __( 'Resend', 'artistlab-event-tickets-check-in' ), 'bfes-btn-text' ) : '';
			echo '<tr class="is-' . esc_attr( $state ) . '"><td><strong>' . esc_html( '' !== $r->holder_name ? $r->holder_name : $r->buyer_name ) . '</strong><br><small>' . esc_html( trim( $r->holder_email . ( '' !== self::phone( $r ) ? ' · ' . self::phone( $r ) : '' ), ' ·' ) ) . '</small>' . BFES_Questions::html( BFES_Questions::decode( $r->answers ?? '' ) ) . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- BFES_Questions::html() escapes.
				. '<td>' . esc_html( (string) $r->type_name ) . ( '' !== (string) ( $r->guest_list ?? '' ) ? ' · ' . esc_html( $r->guest_list ) : '' ) . ( '' !== (string) ( $r->seat ?? '' ) ? '<br><strong>' . esc_html( $r->seat ) . '</strong>' : '' ) . '<br><code>' . esc_html( $r->code ) . '</code></td>'
				. ( $f['event'] ? '' : '<td><a href="' . esc_url( self::url( array( 'event' => (int) $r->event_id ) ) ) . '">' . esc_html( get_the_title( (int) $r->event_id ) ) . '</a></td>' )
				. '<td><a href="' . esc_url( BFES_Admin::url( 'bfes-orders', array( 'order' => (int) $r->order_id ) ) ) . '">' . esc_html( BFES_Orders::number( $order ) ) . '</a>' . $buyer . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $buyer is escaped where it is built.
				. '<td>' . $status . '</td><td class="bfes-att-acts">' . $acts . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ) ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</div>';
	}
}
