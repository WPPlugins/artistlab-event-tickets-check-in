<?php
/**
 * A ticket's own page: /?bfes_ticket=<secret>. Shows the QR code (it holds this same address, so scanning it with
 * any phone camera opens the ticket, and the check-in scanner of stage 4 reads the secret from it), the event, who
 * the ticket is for, the ticket type and the short code. No login: the 40-character secret is the key, as with
 * a paper ticket. Never cached, never indexed, the secret isn't passed on to other sites (Referrer-Policy), and it
 * prints on one page.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Ticket_Page {

	/** @var string CSS of a ticket design (ArtistLab Event Tickets Pro), added after ours. */
	public static $css_extra = '';

	public function register() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 1 );
	}

	public static function maybe_render() {
		if ( ! isset( $_GET['bfes_ticket'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: shows the ticket whose 40-character secret is in the link (the secret is the permission, like WordPress's password-reset links).
			return;
		}
		$secret = sanitize_key( wp_unslash( $_GET['bfes_ticket'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, see above.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page caches read.
		}
		do_action( 'litespeed_control_set_nocache', 'personal ticket' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook: don't cache this page.
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'Content-Type: text/html; charset=utf-8' );

		$ticket = BFES_Orders::ticket_by_secret( $secret );
		$order  = $ticket ? BFES_Orders::get( (int) $ticket->order_id ) : null;
		if ( ! $ticket || ! $order || BFES_Orders::COMPLETED !== $order->status ) {
			status_header( 404 );
			echo self::html( __( 'Ticket not found', 'artistlab-event-tickets-check-in' ), '<div class="card"><h1>' . esc_html__( 'Ticket not found', 'artistlab-event-tickets-check-in' ) . '</h1><p>' . esc_html__( 'This link is not (or no longer) a valid ticket. Please check the link in your email.', 'artistlab-event-tickets-check-in' ) . '</p></div>' ); // phpcs:ignore WordPress.Security.EscapeOutput
			exit;
		}
		status_header( 200 );
		echo self::html( __( 'Your ticket', 'artistlab-event-tickets-check-in' ), self::ticket_html( $ticket, $order ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function ticket_html( $ticket, $order ) {
		$ev    = BFES_Events::get( (int) $ticket->event_id );
		$tt    = BFES_Ticket_Types::get( (int) $ticket->ticket_type_id );
		$when  = $ev ? BFES_Events::when( $ev ) : array( 'date' => '', 'time' => '' );
		$where = $ev ? ( $ev['online'] ? __( 'Online', 'artistlab-event-tickets-check-in' ) : $ev['venue'] ) : '';
		$state = 'valid';
		$label = __( 'Valid ticket', 'artistlab-event-tickets-check-in' );
		if ( 'cancelled' === $ticket->status ) {
			$state = 'cancelled';
			$label = __( 'Cancelled: this ticket is no longer valid', 'artistlab-event-tickets-check-in' );
		} elseif ( $ticket->checked_in_at ) {
			$state = 'used';
			/* translators: %s: time of check-in. */
			$label = sprintf( __( 'Checked in %s', 'artistlab-event-tickets-check-in' ), wp_date( 'j M Y, H:i', strtotime( $ticket->checked_in_at . ' UTC' ), $ev ? new DateTimeZone( $ev['tz'] ) : null ) );
		} elseif ( $ev && $ev['past'] ) {
			$state = 'past';
			$label = __( 'This event is over', 'artistlab-event-tickets-check-in' );
		}
		$qr = 'cancelled' === $state ? '' : BFES_QR::svg( BFES_Orders::ticket_url( $ticket ), 260, __( 'QR code of this ticket', 'artistlab-event-tickets-check-in' ) );

		$facts = '';
		foreach ( array_filter( array(
			__( 'Date', 'artistlab-event-tickets-check-in' )  => $when['date'],
			__( 'Time', 'artistlab-event-tickets-check-in' )  => $when['time'],
			__( 'Where', 'artistlab-event-tickets-check-in' ) => $where,
		) ) as $k => $v ) {
			$facts .= '<div><dt>' . esc_html( $k ) . '</dt><dd>' . esc_html( $v ) . ( __( 'Where', 'artistlab-event-tickets-check-in' ) === $k && $ev && ! $ev['online'] && '' !== $ev['address'] ? '<small>' . esc_html( $ev['address'] ) . '</small>' : '' ) . ( __( 'Where', 'artistlab-event-tickets-check-in' ) === $k && BFES_Frontend::directions_url( $ev ) ? '<a class="bfes-tp-dir" href="' . esc_url( BFES_Frontend::directions_url( $ev ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Directions', 'artistlab-event-tickets-check-in' ) . ' ↗</a>' : '' ) . '</dd></div>';
		}
		if ( $ev && '' !== $ev['online_url'] && 'venue' !== $ev['mode'] && 'cancelled' !== $state ) {
			$facts .= '<div><dt>' . esc_html__( 'Online', 'artistlab-event-tickets-check-in' ) . '</dt><dd><a href="' . esc_url( $ev['online_url'] ) . '" rel="noopener">' . esc_html__( 'Join the event online', 'artistlab-event-tickets-check-in' ) . '</a></dd></div>';
		}
		if ( $ev && '' !== $ev['contact'] ) {
			$facts .= '<div><dt>' . esc_html__( 'Questions', 'artistlab-event-tickets-check-in' ) . '</dt><dd><a href="mailto:' . esc_attr( $ev['contact'] ) . '">' . esc_html( $ev['contact'] ) . '</a></dd></div>';
		}
		// ArtistLab Event Tickets Pro: ticket designs. It gets everything shown below and may return its own markup and CSS.
		$data   = array(
			'event_id' => $ev ? (int) $ev['id'] : 0,
			'title'    => $ev ? $ev['title'] : '',
			'url'      => $ev ? $ev['url'] : '',
			'image'    => $ev && has_post_thumbnail( $ev['id'] ) ? (string) get_the_post_thumbnail_url( $ev['id'], 'large' ) : '',
			'date'     => $when['date'],
			'time'     => $when['time'],
			'where'    => $where,
			'address'  => $ev && ! $ev['online'] ? $ev['address'] : '',
			'facts'    => $facts,
			'qr'       => $qr,
			'holder'   => $ticket->holder_name,
			'type'     => $tt ? $tt->name : '',
			'seat'     => (string) ( $ticket->seat ?? '' ),
			'code'     => $ticket->code,
			'state'    => $state,
			'label'    => $label,
			/* translators: %s: order number. */
			'order'    => sprintf( __( 'Order %s', 'artistlab-event-tickets-check-in' ), BFES_Orders::number( $order ) ),
			'my'       => BFES_Settings::my_tickets_url(),
		);
		$custom = apply_filters( 'bfes_ticket_render', null, $data, $ticket, $order );
		if ( is_array( $custom ) && ! empty( $custom['html'] ) ) {
			self::$css_extra = (string) ( $custom['css'] ?? '' );
			return self::staff_html( $ticket, $order, $state ) . $custom['html'] . self::give_back_html( $ticket );
		}
		return self::staff_html( $ticket, $order, $state ) . '<article class="card ticket is-' . esc_attr( $state ) . '">'
			. '<p class="eyebrow">' . esc_html__( 'Ticket', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<h1>' . ( $ev ? '<a href="' . esc_url( $ev['url'] ) . '">' . esc_html( $ev['title'] ) . '</a>' : '' ) . '</h1>'
			. '<dl class="facts">' . $facts . '</dl>'
			. '<div class="stub">'
			. ( $qr ? '<div class="qr">' . $qr . '</div>' : '' )
			. '<p class="holder">' . esc_html( $ticket->holder_name ) . '</p>'
			. '<p class="type">' . esc_html( $tt ? $tt->name : '' ) . '</p>'
			. ( '' !== (string) ( $ticket->seat ?? '' ) ? '<p class="seat">' . esc_html( $ticket->seat ) . '</p>' : '' )
			. '<p class="code">' . esc_html( $ticket->code ) . '</p>'
			. '<p class="state" role="status">' . esc_html( $label ) . '</p>'
			. '</div>'
			/* translators: %s: order number. */
			. '<p class="foot">' . esc_html( sprintf( __( 'Order %s', 'artistlab-event-tickets-check-in' ), BFES_Orders::number( $order ) ) ) . ' · <button type="button" onclick="window.print()">' . esc_html__( 'Print', 'artistlab-event-tickets-check-in' ) . '</button>'
			. ( BFES_Settings::my_tickets_url() ? ' · <a href="' . esc_url( BFES_Settings::my_tickets_url() ) . '">' . esc_html__( 'My tickets', 'artistlab-event-tickets-check-in' ) . '</a>' : '' ) . '</p>'
			. '</article>' . self::give_back_html( $ticket );
	}

	/** Free tickets: "Can't come?" gives the place back (to the waiting list, or back on sale). */
	private static function give_back_html( $ticket ) {
		if ( isset( $_GET['bfes_gave_back'] ) && 'cancelled' === $ticket->status ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which message to show.
			return '<p class="gave-back" role="status">' . esc_html__( 'Done: your place was given back. Thanks for letting us know!', 'artistlab-event-tickets-check-in' ) . '</p>';
		}
		if ( ! BFES_Guest_List::can_give_back( $ticket ) ) {
			return '';
		}
		return '<details class="give-back"><summary>' . esc_html__( 'Can\'t come?', 'artistlab-event-tickets-check-in' ) . '</summary>'
			. '<p>' . esc_html__( 'Give your place back so someone else can come. This ticket stops working; it cannot be undone.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bfes_cant_come"><input type="hidden" name="ticket" value="' . esc_attr( $ticket->secret ) . '">' . wp_nonce_field( 'bfes_cant_come_' . $ticket->secret, '_bfes_cc_nonce', false, false )
			. '<button type="submit">' . esc_html__( 'Give my place back', 'artistlab-event-tickets-check-in' ) . '</button></form></details>';
	}

	/** For door staff who opened the ticket with their phone's camera: the result and a "Check in" button. */
	private static function staff_html( $ticket, $order, $state ) {
		if ( ! is_user_logged_in() || ! BFES_Check_In::allowed() ) {
			return '';
		}
		$msgs = array(
			'ok'        => array( 'ok', __( 'Checked in. Welcome!', 'artistlab-event-tickets-check-in' ) ),
			'already'   => array( 'warn', __( 'This ticket was already checked in.', 'artistlab-event-tickets-check-in' ) ),
			'cancelled' => array( 'bad', __( 'Cancelled or refunded: do not let in.', 'artistlab-event-tickets-check-in' ) ),
		);
		$r   = isset( $_GET['checkin'] ) ? sanitize_key( wp_unslash( $_GET['checkin'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which message to show.
		$out = isset( $msgs[ $r ] ) ? '<p class="staff-msg is-' . $msgs[ $r ][0] . '" role="alert">' . esc_html( $msgs[ $r ][1] ) . '</p>' : '';
		if ( 'valid' === $state || 'past' === $state ) {
			$out .= '<form class="staff" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bfes_ticket_check_in"><input type="hidden" name="ticket" value="' . esc_attr( $ticket->secret ) . '">'
				. wp_nonce_field( 'bfes_check_in_' . $ticket->secret, '_wpnonce', false, false )
				. '<button type="submit">' . esc_html__( 'Check in this ticket', 'artistlab-event-tickets-check-in' ) . '</button><small>' . esc_html__( 'You see this because you are door staff.', 'artistlab-event-tickets-check-in' ) . '</small></form>';
		}
		return $out;
	}

	/** A whole ticket page around $body with $css added (ArtistLab Event Tickets Pro: previews of ticket designs). */
	public static function document( $title, $body, $css = '' ) {
		$keep            = self::$css_extra;
		self::$css_extra = (string) $css;
		$out             = self::html( $title, $body );
		self::$css_extra = $keep;
		return $out;
	}

	private static function html( $title, $body ) {
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		// The page stands alone (no theme), so its styles are printed through WordPress's style queue right here.
		$styles = wp_styles();
		$handle = 'bfes-ticket-page';
		if ( ! $styles->query( $handle, 'registered' ) ) {
			wp_register_style( $handle, false, array(), BFES_VERSION );
		}
		$done = array_search( $handle, $styles->done, true );
		if ( false !== $done ) {
			unset( $styles->done[ $done ] ); // Printable again (previews build several pages).
		}
		$styles->registered[ $handle ]->extra['after'] = array();
		wp_add_inline_style( $handle, self::css() . self::$css_extra );
		ob_start();
		wp_print_styles( array( $handle ) );
		$css = ob_get_clean();
		return '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">'
			. '<title>' . esc_html( $title . ' · ' . $site ) . '</title>' . $css . '</head><body class="' . ( '' !== self::$css_extra ? 'has-design' : '' ) . '">'
			. '<header><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( $site ) . '</a></header><main>' . $body . '</main></body></html>';
	}

	private static function css() {
		return ':root{--ink:#1d1d1f;--muted:#6e6e73;--line:#d2d2d7;--bg:#f5f5f7;--accent:#0071e3;--ok:#1d7a3a;--bad:#c2252d}'
			. '*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:17px/1.47 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;letter-spacing:-.01em;-webkit-font-smoothing:antialiased}'
			. 'header{padding:16px;text-align:center}header a{color:var(--ink);text-decoration:none;font-weight:600;font-size:17px}'
			. '.give-back{margin:16px 4px 0;font-size:15px;color:var(--muted)}.give-back summary{cursor:pointer;text-align:center}.give-back p{margin:10px 0}.give-back button{width:100%;min-height:46px;border:1px solid var(--line);border-radius:980px;background:#fff;color:var(--bad);font:600 16px/1 inherit;cursor:pointer}.gave-back{margin:16px 0 0;padding:14px 18px;border-radius:14px;background:#fff;text-align:center;font-weight:600}@media print{.give-back{display:none}}'
			. '.staff-msg{margin:0 0 12px;padding:14px 18px;border-radius:14px;font-weight:600;color:#fff;background:var(--ok)}.staff-msg.is-warn{background:#b25e00}.staff-msg.is-bad{background:var(--bad)}'
			. '.staff{margin:0 0 14px;padding:16px;border-radius:18px;background:#fff;text-align:center}.staff button{width:100%;min-height:52px;border:0;border-radius:980px;background:var(--accent);color:#fff;font:600 17px/1 inherit;cursor:pointer}.staff small{display:block;margin-top:8px;color:var(--muted)}'
			. 'main{max-width:440px;margin:0 auto;padding:8px 16px 40px}.card{background:#fff;border-radius:24px;padding:26px 24px;box-shadow:0 1px 2px rgba(0,0,0,.04),0 12px 32px rgba(0,0,0,.08)}'
			. '.eyebrow{margin:0 0 4px;font-size:15px;color:var(--muted)}'
			. 'h1{margin:0 0 18px;font-size:28px;line-height:1.12;letter-spacing:-.025em;font-weight:700}h1 a{color:inherit;text-decoration:none}'
			. '.facts{display:grid;grid-template-columns:1fr 1fr;gap:14px 16px;margin:0 0 22px}.facts>div:last-child:nth-child(odd){grid-column:1/-1}.facts dt{font-size:13px;color:var(--muted)}.facts dd{margin:2px 0 0;font-size:17px;font-weight:600}.facts small{display:block;color:var(--muted);font-size:14px;font-weight:400}'
			. '.stub{margin:0 -24px;padding:24px 24px 4px;border-top:2px dashed var(--line);text-align:center}'
			. '.qr{display:inline-block;padding:10px;background:#fff;border-radius:16px;box-shadow:inset 0 0 0 1px var(--line)}.qr svg{display:block;width:min(240px,64vw);height:auto}'
			. '.seat{margin:10px 0 0;display:inline-block;padding:8px 16px;border-radius:12px;background:var(--bg);font-size:17px;font-weight:600}.holder{margin:16px 0 0;font-size:22px;font-weight:700;letter-spacing:-.02em}.type{margin:2px 0 0;color:var(--muted)}'
			. '.code{margin:10px 0 0;font:600 19px/1.2 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;letter-spacing:3px}'
			. '.state{display:inline-block;margin:14px 0 0;padding:6px 14px;border-radius:980px;font-size:15px;font-weight:600;background:rgba(29,122,58,.1);color:var(--ok)}'
			. '.is-used .state,.is-past .state{background:rgba(110,110,115,.12);color:var(--muted)}.is-cancelled .state{background:rgba(194,37,45,.1);color:var(--bad)}'
			. '.foot{margin:20px 0 0;font-size:15px;color:var(--muted);text-align:center}.foot a,.foot button{color:var(--accent);font:inherit;background:none;border:0;padding:0;text-decoration:none;cursor:pointer}'
			. '@media print{body{background:#fff}header,.foot button{display:none}main{padding:0}.card{box-shadow:none;border:1px solid var(--line)}}';
	}

}
