<?php
/**
 * Event Tickets → Guest list: requests waiting for approval (approve, decline, approve all), and per event the guest
 * list the organiser keeps: add names (one, or many at once), +1s, which list, a note, email the tickets; remove;
 * who is already in.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_Guest_List {

	const PAGE = 'bfes-guest-list';
	const CAP  = 'edit_others_posts';

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 11 );
		foreach ( array( 'add', 'bulk', 'remove', 'approve', 'decline', 'approve_all', 'resend' ) as $a ) {
			add_action( 'admin_post_bfes_gl_' . $a, array( $this, $a ) );
		}
	}

	public function menu() {
		$n     = BFES_Guest_List::waiting();
		$label = __( 'Guest list', 'artistlab-event-tickets-check-in' ) . ( $n ? ' <span class="awaiting-mod"><span class="pending-count">' . (int) $n . '</span></span>' : '' );
		add_submenu_page( BFES_Admin::SLUG, __( 'Guest list', 'artistlab-event-tickets-check-in' ), $label, self::CAP, self::PAGE, array( $this, 'page' ) );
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

	private static function back( $event, array $args ) {
		wp_safe_redirect( self::url( array_merge( $event ? array( 'event' => (int) $event ) : array(), $args ) ) );
		exit;
	}

	private static function post( $key ) {
		return isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
	}

	/* ------------------------------------------------------------------ actions */

	public function add() {
		$event = (int) self::post( 'event' );
		self::guard( 'bfes_gl_add_' . $event );
		$r = BFES_Guest_List::add( $event, array( 'name' => self::post( 'name' ), 'email' => self::post( 'email' ), 'guests' => (int) self::post( 'guests' ), 'list' => self::post( 'list' ), 'note' => self::post( 'note' ), 'send' => (bool) self::post( 'send' ) ) );
		if ( is_wp_error( $r ) ) {
			set_transient( 'bfes_gl_error_' . get_current_user_id(), $r->get_error_message(), 60 );
			self::back( $event, array( 'msg' => 'error' ) );
		}
		self::back( $event, array( 'msg' => 'added', 'n' => 1 ) );
	}

	public function bulk() {
		$event = (int) self::post( 'event' );
		self::guard( 'bfes_gl_bulk_' . $event );
		$r = BFES_Guest_List::add_lines( $event, (string) self::post( 'lines' ), (string) self::post( 'list' ), (bool) self::post( 'send' ) );
		if ( $r['errors'] ) {
			set_transient( 'bfes_gl_error_' . get_current_user_id(), implode( "\n", array_slice( $r['errors'], 0, 20 ) ), 60 );
		}
		self::back( $event, array( 'msg' => $r['errors'] ? 'partly' : 'added', 'n' => $r['added'] ) );
	}

	public function remove() {
		$id = (int) self::post( 'order' );
		self::guard( 'bfes_gl_remove_' . $id );
		$o = BFES_Orders::get( $id );
		BFES_Guest_List::remove( $id );
		self::back( $o ? (int) $o->event_id : 0, array( 'msg' => 'removed' ) );
	}

	public function resend() {
		$id = (int) self::post( 'order' );
		self::guard( 'bfes_gl_resend_' . $id );
		$o = BFES_Orders::get( $id );
		$n = $o && '' !== (string) $o->buyer_email ? BFES_Emails::send_for_order( $id ) : 0;
		self::back( $o ? (int) $o->event_id : 0, array( 'msg' => 'sent', 'n' => (int) $n ) );
	}

	public function approve() {
		$id = (int) self::post( 'order' );
		self::guard( 'bfes_gl_answer_' . $id );
		BFES_Guest_List::approve( $id );
		self::back( (int) self::post( 'back_event' ), array( 'msg' => 'approved', 'n' => 1 ) );
	}

	public function decline() {
		$id = (int) self::post( 'order' );
		self::guard( 'bfes_gl_answer_' . $id );
		BFES_Guest_List::decline( $id, (string) self::post( 'reason' ) );
		self::back( (int) self::post( 'back_event' ), array( 'msg' => 'declined' ) );
	}

	public function approve_all() {
		$event = (int) self::post( 'event' );
		self::guard( 'bfes_gl_approve_all_' . $event );
		$n = 0;
		foreach ( BFES_Guest_List::requests( $event ) as $o ) {
			$n += BFES_Guest_List::approve( (int) $o->id ) ? 1 : 0;
		}
		self::back( $event, array( 'msg' => 'approved', 'n' => $n ) );
	}

	/* ------------------------------------------------------------------ the page */

	private static function form( $action, $nonce, array $hidden, $button, $class = 'bfes-btn-line', $extra = '' ) {
		$h = '';
		foreach ( $hidden as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bfes-gl-act"><input type="hidden" name="action" value="bfes_gl_' . esc_attr( $action ) . '">' . $h . wp_nonce_field( $nonce, '_wpnonce', true, false ) . $extra . '<button class="' . esc_attr( $class ) . '">' . esc_html( $button ) . '</button></form>';
	}

	public function page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
		$event = isset( $_GET['event'] ) ? (int) $_GET['event'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$msg   = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$n     = isset( $_GET['n'] ) ? (int) $_GET['n'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap bfes-admin bfes-gl"><div class="bfes-set-head"><h1>' . ( $event ? '<a class="bfes-auto-back" href="' . esc_url( self::url() ) . '" aria-label="' . esc_attr__( 'All guest lists', 'artistlab-event-tickets-check-in' ) . '">←</a> ' . esc_html( get_the_title( $event ) ) : esc_html__( 'Guest list', 'artistlab-event-tickets-check-in' ) ) . '</h1></div><hr class="wp-header-end">';
		$notes = array(
			/* translators: %d: number of names. */
			'added'    => sprintf( _n( '%d name added to the guest list.', '%d names added to the guest list.', $n, 'artistlab-event-tickets-check-in' ), $n ),
			/* translators: %d: number of names. */
			'partly'   => sprintf( _n( '%d name added; some lines could not be read:', '%d names added; some lines could not be read:', $n, 'artistlab-event-tickets-check-in' ), $n ),
			'removed'  => __( 'Taken off the guest list. Their tickets no longer get in.', 'artistlab-event-tickets-check-in' ),
			/* translators: %d: number of requests. */
			'approved' => sprintf( _n( '%d request approved: the tickets are on their way.', '%d requests approved: the tickets are on their way.', $n, 'artistlab-event-tickets-check-in' ), $n ),
			'declined' => __( 'Request declined. The places are back on sale and the person was told by email.', 'artistlab-event-tickets-check-in' ),
			/* translators: %d: number of emails. */
			'sent'     => sprintf( _n( '%d email sent.', '%d emails sent.', $n, 'artistlab-event-tickets-check-in' ), $n ),
			'error'    => '',
		);
		if ( isset( $notes[ $msg ] ) ) {
			$err = in_array( $msg, array( 'error', 'partly' ), true ) ? (string) get_transient( 'bfes_gl_error_' . get_current_user_id() ) : '';
			echo '<div class="notice notice-' . ( 'error' === $msg ? 'error' : ( 'partly' === $msg ? 'warning' : 'success' ) ) . ' is-dismissible"><p>' . esc_html( $notes[ $msg ] ) . ( '' !== $err ? '<br>' . nl2br( esc_html( $err ) ) : '' ) . '</p></div>';
		}
		echo self::requests_html( $event ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		if ( ! $event ) {
			echo self::events_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
			echo '</div>';
			return;
		}
		echo self::add_html( $event ) . self::list_html( $event ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
	}

	/** Requests waiting for an answer (of one event, or all). */
	private static function requests_html( $event ) {
		$rows = BFES_Guest_List::requests( $event );
		if ( ! $rows ) {
			return $event ? '' : '<p class="bfes-gl-none">' . esc_html__( 'No requests waiting. Requests come in when a free ticket type is set to "Approve each booking" (in the event\'s Tickets).', 'artistlab-event-tickets-check-in' ) . '</p>';
		}
		$h = '<section class="bfes-a-card bfes-gl-req"><div class="bfes-gl-head"><h2>' . esc_html( sprintf( /* translators: %d: number of requests. */ _n( '%d request waiting', '%d requests waiting', count( $rows ), 'artistlab-event-tickets-check-in' ), count( $rows ) ) ) . '</h2>'
			. ( $event && count( $rows ) > 1 ? self::form( 'approve_all', 'bfes_gl_approve_all_' . $event, array( 'event' => $event ), __( 'Approve all', 'artistlab-event-tickets-check-in' ), 'bfes-btn-ink' ) : '' ) . '</div><table class="widefat striped"><tbody>';
		foreach ( $rows as $o ) {
			$places = array_sum( array_map( static function ( $i ) { return (int) $i->qty; }, BFES_Orders::items( $o->id ) ) );
			$guests = array_filter( array_map( static function ( $a ) { return is_array( $a ) ? trim( (string) ( $a['name'] ?? '' ) ) : ''; }, (array) json_decode( (string) $o->attendees, true ) ) );
			$h     .= '<tr><td><strong>' . esc_html( $o->buyer_name ) . '</strong><br><small>' . esc_html( $o->buyer_email ) . '</small>'
				. ( count( array_unique( $guests ) ) > 1 ? '<br><small>' . esc_html( implode( ', ', array_unique( $guests ) ) ) . '</small>' : '' )
				. BFES_Questions::html( BFES_Questions::decode( $o->answers ?? '' ) ) . '</td>'
				. ( $event ? '' : '<td><a href="' . esc_url( self::url( array( 'event' => (int) $o->event_id ) ) ) . '">' . esc_html( get_the_title( (int) $o->event_id ) ) . '</a></td>' )
				. '<td>' . esc_html( sprintf( /* translators: %d: places. */ _n( '%d place', '%d places', $places, 'artistlab-event-tickets-check-in' ), $places ) ) . '<br><small>' . esc_html( wp_date( 'j M, H:i', strtotime( $o->created_at . ' UTC' ) ) ) . '</small></td>'
				. '<td class="bfes-gl-answer">' . self::form( 'approve', 'bfes_gl_answer_' . $o->id, array( 'order' => $o->id, 'back_event' => $event ), __( 'Approve', 'artistlab-event-tickets-check-in' ), 'bfes-btn-ink' )
				. '<details><summary>' . esc_html__( 'Decline', 'artistlab-event-tickets-check-in' ) . '</summary>' . self::form( 'decline', 'bfes_gl_answer_' . $o->id, array( 'order' => $o->id, 'back_event' => $event ), __( 'Decline and tell them', 'artistlab-event-tickets-check-in' ), 'bfes-btn-line bfes-danger', '<textarea name="reason" rows="2" class="bfes-in" placeholder="' . esc_attr__( 'A line for the email (optional)', 'artistlab-event-tickets-check-in' ) . '"></textarea>' ) . '</details></td></tr>';
		}
		return $h . '</tbody></table></section>';
	}

	/** Coming events, to open one's guest list. */
	private static function events_html() {
		$ids = BFES_Events::query( array( 'limit' => 60, 'dates' => 'all' ) );
		if ( ! $ids ) {
			return '<p>' . esc_html__( 'No upcoming events.', 'artistlab-event-tickets-check-in' ) . '</p>';
		}
		$h = '<h2>' . esc_html__( 'Coming events', 'artistlab-event-tickets-check-in' ) . '</h2><ul class="bfes-gl-events">';
		foreach ( $ids as $id ) {
			$ev     = BFES_Events::get( $id );
			$when   = BFES_Events::when( $ev );
			$people = 0;
			foreach ( BFES_Guest_List::entries( $id ) as $o ) {
				$people += count( BFES_Orders::tickets( (int) $o->id ) );
			}
			$h .= '<li><a href="' . esc_url( self::url( array( 'event' => $id ) ) ) . '"><strong>' . esc_html( $ev['title'] ) . '</strong><span>' . esc_html( $when['date'] ) . '</span><em>' . esc_html( sprintf( /* translators: %d: people. */ _n( '%d on the guest list', '%d on the guest list', $people, 'artistlab-event-tickets-check-in' ), $people ) ) . '</em></a></li>';
		}
		return $h . '</ul>';
	}

	private static function add_html( $event ) {
		$lists = '';
		foreach ( BFES_Guest_List::list_names() as $l ) {
			$lists .= '<option value="' . esc_attr( $l ) . '">';
		}
		$plus = '';
		for ( $i = 0; $i <= 10; $i++ ) {
			$plus .= '<option value="' . $i . '">' . ( $i ? '+' . $i : esc_html__( 'just them', 'artistlab-event-tickets-check-in' ) ) . '</option>';
		}
		$list_in = static function ( $id ) { return '<input id="' . esc_attr( $id ) . '" name="list" class="bfes-in" list="bfes-gl-lists" maxlength="120" placeholder="' . esc_attr__( 'e.g. DJ Rahul, Press, Friends', 'artistlab-event-tickets-check-in' ) . '">'; };
		return '<section class="bfes-a-card bfes-gl-add"><h2>' . esc_html__( 'Add to the guest list', 'artistlab-event-tickets-check-in' ) . '</h2><datalist id="bfes-gl-lists">' . $lists . '</datalist>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bfes_gl_add"><input type="hidden" name="event" value="' . (int) $event . '">' . wp_nonce_field( 'bfes_gl_add_' . $event, '_wpnonce', true, false )
			. '<div class="bfes-gl-grid"><p class="bfes-f"><label for="bfes-gl-name">' . esc_html__( 'Name', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-gl-name" name="name" class="bfes-in" required maxlength="120"></p>'
			. '<p class="bfes-f"><label for="bfes-gl-email">' . esc_html__( 'Email (optional)', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-gl-email" type="email" name="email" class="bfes-in" maxlength="190"></p>'
			. '<p class="bfes-f"><label for="bfes-gl-plus">' . esc_html__( 'Bringing', 'artistlab-event-tickets-check-in' ) . '</label><select id="bfes-gl-plus" name="guests" class="bfes-in">' . $plus . '</select></p>'
			. '<p class="bfes-f"><label for="bfes-gl-list">' . esc_html__( 'List', 'artistlab-event-tickets-check-in' ) . '</label>' . $list_in( 'bfes-gl-list' ) . '</p>'
			. '<p class="bfes-f bfes-f--wide"><label for="bfes-gl-note">' . esc_html__( 'Note for the door (optional)', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-gl-note" name="note" class="bfes-in" maxlength="300"></p></div>'
			. '<p class="bfes-gl-send"><label><input type="checkbox" name="send" value="1" checked> ' . esc_html__( 'Email them their tickets (QR codes) when there is an email address', 'artistlab-event-tickets-check-in' ) . '</label></p>'
			. '<p><button class="bfes-btn-ink">' . esc_html__( 'Add to the guest list', 'artistlab-event-tickets-check-in' ) . '</button></p></form>'
			. '<details class="bfes-gl-many"><summary>' . esc_html__( 'Add many at once', 'artistlab-event-tickets-check-in' ) . '</summary>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bfes_gl_bulk"><input type="hidden" name="event" value="' . (int) $event . '">' . wp_nonce_field( 'bfes_gl_bulk_' . $event, '_wpnonce', true, false )
			. '<p class="bfes-f"><label for="bfes-gl-lines">' . esc_html__( 'One person per line: name, email (optional), +guests (optional)', 'artistlab-event-tickets-check-in' ) . '</label><textarea id="bfes-gl-lines" name="lines" rows="6" class="bfes-in" placeholder="' . esc_attr( "Anna Berg, anna@example.com, +1\nTom Lee\nMira Shah, +2" ) . '"></textarea></p>'
			. '<p class="bfes-f"><label for="bfes-gl-list2">' . esc_html__( 'List', 'artistlab-event-tickets-check-in' ) . '</label>' . $list_in( 'bfes-gl-list2' ) . '</p>'
			. '<p class="bfes-gl-send"><label><input type="checkbox" name="send" value="1"> ' . esc_html__( 'Email them their tickets (QR codes) when there is an email address', 'artistlab-event-tickets-check-in' ) . '</label></p>'
			. '<p><button class="bfes-btn-line">' . esc_html__( 'Add all', 'artistlab-event-tickets-check-in' ) . '</button></p></form></details></section>';
	}

	private static function list_html( $event ) {
		$rows = BFES_Guest_List::entries( $event );
		if ( ! $rows ) {
			return '<p class="bfes-gl-none">' . esc_html__( 'Nobody on the guest list yet. Names you add get their own tickets, and door staff find them by name in the scanner.', 'artistlab-event-tickets-check-in' ) . '</p>';
		}
		$groups = array();
		$total  = 0;
		$in     = 0;
		foreach ( $rows as $o ) {
			$tk = BFES_Orders::tickets( (int) $o->id );
			$groups[ (string) $o->guest_list ][] = array( $o, $tk );
			$total += count( $tk );
			$in    += count( array_filter( $tk, static function ( $t ) { return (bool) $t->checked_in_at; } ) );
		}
		$h = '<section class="bfes-gl-list"><h2>' . esc_html__( 'On the guest list', 'artistlab-event-tickets-check-in' ) . ' <small>' . esc_html( sprintf( /* translators: 1: names, 2: people, 3: checked in. */ __( '%1$d names · %2$d people · %3$d in', 'artistlab-event-tickets-check-in' ), count( $rows ), $total, $in ) ) . '</small></h2>'
			. '<p><a href="' . esc_url( BFES_Admin_Attendees::url( array( 'event' => $event ) ) ) . '">' . esc_html__( 'Everyone with a ticket, with CSV: Attendees', 'artistlab-event-tickets-check-in' ) . '</a></p>';
		foreach ( $groups as $name => $entries ) {
			$h .= '<h3>' . esc_html( '' !== $name ? $name : __( 'No list', 'artistlab-event-tickets-check-in' ) ) . ' <small>' . esc_html( (string) array_sum( array_map( static function ( $e ) { return count( $e[1] ); }, $entries ) ) ) . '</small></h3><table class="widefat striped"><tbody>';
			foreach ( $entries as $e ) {
				list( $o, $tk ) = $e;
				$here           = count( array_filter( $tk, static function ( $t ) { return (bool) $t->checked_in_at; } ) );
				$h             .= '<tr><td><strong>' . esc_html( $o->buyer_name ) . '</strong>' . ( count( $tk ) > 1 ? ' <span class="bfes-gl-plus">+' . ( count( $tk ) - 1 ) . '</span>' : '' )
					. ( '' !== (string) $o->buyer_email ? '<br><small>' . esc_html( $o->buyer_email ) . '</small>' : '' )
					. ( '' !== (string) $o->admin_note ? '<br><small class="bfes-gl-note">' . esc_html( $o->admin_note ) . '</small>' : '' ) . '</td>'
					. '<td>' . ( $here ? '<span class="bfes-att-state is-in">✓ ' . esc_html( $here . ' / ' . count( $tk ) ) . '</span>' : '<span class="bfes-att-state is-out">' . esc_html( '0 / ' . count( $tk ) ) . '</span>' ) . '</td>'
					. '<td class="bfes-gl-acts">' . ( '' !== (string) $o->buyer_email ? self::form( 'resend', 'bfes_gl_resend_' . $o->id, array( 'order' => $o->id ), __( 'Email tickets', 'artistlab-event-tickets-check-in' ), 'bfes-btn-text' ) : '' )
					. '<a class="bfes-btn-text" href="' . esc_url( BFES_Admin::url( 'bfes-orders', array( 'order' => (int) $o->id ) ) ) . '">' . esc_html__( 'Tickets', 'artistlab-event-tickets-check-in' ) . '</a>'
					. self::form( 'remove', 'bfes_gl_remove_' . $o->id, array( 'order' => $o->id ), __( 'Remove', 'artistlab-event-tickets-check-in' ), 'bfes-btn-text bfes-danger' ) . '</td></tr>';
			}
			$h .= '</tbody></table>';
		}
		return $h . '</section>';
	}
}
