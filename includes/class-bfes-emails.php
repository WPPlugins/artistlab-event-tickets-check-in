<?php
/**
 * Ticket emails, sent when an order is completed:
 *
 * - to the buyer: the order (what, total, order number), the event, and a "Show ticket" button for every ticket;
 * - to each guest whose email was given at checkout (and isn't the buyer's): only their own tickets.
 *
 * The buttons open the ticket page with the QR code (no login needed). Plain HTML tables with inline styles, so
 * they look right in Gmail, Outlook and Apple Mail; a text version is included. Sent with wp_mail(), so an SMTP
 * plugin delivers them.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Emails {

	public function register() {
		// With ArtistLab Event Tickets Pro the automations send these (editable, plus WhatsApp and reminders); without it the
		// fixed emails below go out: tickets to the buyer and guests, a note to the admins, and the refund email.
		add_action( 'bfes_order_completed', array( __CLASS__, 'basic_booked' ), 20 );
		add_action( 'bfes_order_refunded', array( __CLASS__, 'basic_refunded' ), 20 );
	}

	public static function automations() {
		return class_exists( 'BFES_Automations' );
	}

	public static function basic_booked( $order_id ) {
		if ( ! self::automations() ) {
			self::send_legacy( $order_id );
			self::send_admin( $order_id );
		}
	}

	public static function basic_refunded( $order_id ) {
		if ( ! self::automations() ) {
			self::send_refund( $order_id );
		}
	}

	/** "Send the tickets again" (order screen). @return int Messages sent. */
	public static function send_for_order( $order_id ) {
		return self::automations() ? BFES_Automations::resend_order( $order_id ) : self::send_legacy( $order_id );
	}

	/** "New order" to the admin addresses (Settings → Emails). @return int Emails sent. */
	public static function send_admin( $order_id ) {
		$order = BFES_Orders::get( $order_id );
		if ( ! $order ) {
			return 0;
		}
		$ev      = BFES_Events::get( (int) $order->event_id );
		/* translators: 1: order number, 2: event. */
		$subject = sprintf( __( 'New order %1$s: %2$s', 'artistlab-event-tickets-check-in' ), BFES_Orders::number( $order ), $ev ? $ev['title'] : '' );
		$html    = self::layout( $subject, self::order_block( $order, true ) . self::event_block( $ev ) );
		$text    = $subject . "\n" . $order->buyer_name . ' · ' . $order->buyer_email . "\n" . BFES_Ticket_Types::money( (int) $order->total_cents, $order->currency ) . "\n";
		$answers = BFES_Questions::decode( $order->answers ?? '' );
		foreach ( BFES_Orders::tickets( (int) $order->id ) as $t ) {
			foreach ( BFES_Questions::decode( $t->answers ?? '' ) as $a ) {
				$a['label'] = $t->holder_name . ', ' . $a['label'];
				$answers[]  = $a;
			}
		}
		$text   .= $answers ? "\n" . BFES_Questions::text( $answers, "\n" ) . "\n" : '';
		$sent    = 0;
		foreach ( BFES_Settings::admin_emails() as $to ) {
			$sent += self::send( $to, array( 'subject' => $subject, 'html' => $html, 'text' => $text ) ) ? 1 : 0;
		}
		return $sent;
	}

	/** Earlier versions' fixed ticket emails (kept for add-ons that call them). @return int Emails sent. */
	public static function send_legacy( $order_id ) {
		$order = BFES_Orders::get( $order_id );
		if ( ! $order || BFES_Orders::COMPLETED !== $order->status ) {
			return 0;
		}
		$switched = $order->locale && function_exists( 'switch_to_locale' ) ? switch_to_locale( $order->locale ) : false;
		$tickets  = BFES_Orders::tickets( $order->id );
		$sent     = 0;

		$mail  = self::buyer_email( $order, $tickets );
		$sent += self::send( $order->buyer_email, $mail ) ? 1 : 0;

		$guests = array();
		foreach ( $tickets as $tk ) {
			$e = strtolower( (string) $tk->holder_email );
			if ( '' !== $e && $e !== strtolower( $order->buyer_email ) ) {
				$guests[ $e ][] = $tk;
			}
		}
		foreach ( $guests as $email => $theirs ) {
			$sent += self::send( $email, self::guest_email( $order, $theirs ) ) ? 1 : 0;
		}
		if ( $switched ) {
			restore_previous_locale();
		}
		return $sent;
	}

	public static function send( $to, array $mail ) {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$from    = BFES_Settings::from_email();
		$name    = str_replace( array( '"', "\r", "\n", '<', '>' ), '', BFES_Settings::from_name() );
		if ( '' !== $from ) {
			$headers[] = 'From: ' . $name . ' <' . $from . '>';
		} else {
			$filter = static function () use ( $name ) { return $name; };
			add_filter( 'wp_mail_from_name', $filter );
		}
		$headers[] = 'Reply-To: ' . ( ! empty( $mail['reply_to'] ) && is_email( $mail['reply_to'] ) ? $mail['reply_to'] : BFES_Settings::reply_to() );
		$alt       = static function ( $phpmailer ) use ( $mail ) { $phpmailer->AltBody = $mail['text']; }; // phpcs:ignore WordPress.NamingConventions
		add_action( 'phpmailer_init', $alt );
		$mail = apply_filters( 'bfes_email', $mail, $to );
		$ics  = ! empty( $mail['ics_event'] ) ? BFES_Calendar::temp_file( BFES_Events::get( (int) $mail['ics_event'] ) ) : ''; // The event for the recipient's calendar.
		$ok   = wp_mail( $to, $mail['subject'], $mail['html'], $headers, array_filter( array_merge( (array) ( $mail['attachments'] ?? array() ), array( $ics ) ) ) );
		BFES_Calendar::remove_temp( $ics );
		foreach ( (array) ( $mail['temp_files'] ?? array() ) as $tmp ) { // Files made only for this email (Pro: PDF tickets), in a bfes-… folder.
			if ( is_string( $tmp ) && 0 === strpos( basename( dirname( $tmp ) ), 'bfes-' ) && is_file( $tmp ) ) {
				wp_delete_file( $tmp );
				@rmdir( dirname( $tmp ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- only our own, now empty folder.
			}
		}
		remove_action( 'phpmailer_init', $alt );
		if ( isset( $filter ) ) {
			remove_filter( 'wp_mail_from_name', $filter );
		}
		return (bool) $ok;
	}

	/** Tells the buyer their money is on its way back and the tickets are no longer valid. */
	public static function send_refund( $order_id ) {
		$order = BFES_Orders::get( $order_id );
		if ( ! $order ) {
			return false;
		}
		$ev    = BFES_Events::get( (int) $order->event_id );
		$title = $ev ? $ev['title'] : '';
		/* translators: %s: event. */
		$subject = sprintf( __( 'Refund for %s', 'artistlab-event-tickets-check-in' ), $title );
		$hello   = sprintf( /* translators: %s: first name. */ __( 'Hi %s,', 'artistlab-event-tickets-check-in' ), strtok( $order->buyer_name, ' ' ) );
		$paid    = (int) $order->total_cents > 0;
		$log     = BFES_Orders::refunds( $order );
		$last    = $log ? end( $log ) : null;
		$amount  = $last && ! empty( $last['full'] ) ? (int) $last['cents'] : (int) $order->total_cents; // After partial refunds: what was left.
		/* translators: 1: amount, 2: order number. */
		$what = $paid ? sprintf( __( 'we have refunded %1$s for order %2$s. Depending on your bank it shows up in 5–10 days.', 'artistlab-event-tickets-check-in' ), BFES_Ticket_Types::money( $amount, $order->currency ), BFES_Orders::number( $order ) ) : sprintf( /* translators: %s: order number. */ __( 'order %s has been cancelled.', 'artistlab-event-tickets-check-in' ), BFES_Orders::number( $order ) );
		$void = __( 'The tickets of this order are no longer valid.', 'artistlab-event-tickets-check-in' );
		$body = self::p( $hello ) . self::p( $what ) . self::p( $void ) . self::event_block( $ev );
		return self::send( $order->buyer_email, array( 'subject' => $subject, 'html' => self::layout( $subject, $body ), 'text' => $hello . "\n\n" . $what . "\n" . $void . "\n", 'reply_to' => $ev ? $ev['contact'] : '' ) );
	}

	/** Part of an order refunded (single tickets and/or an amount). */
	public static function send_part_refund( $order_id, array $refund ) {
		$order = BFES_Orders::get( $order_id );
		if ( ! $order || '' === (string) $order->buyer_email ) {
			return false;
		}
		$switched = $order->locale && function_exists( 'switch_to_locale' ) ? switch_to_locale( $order->locale ) : false;
		$ev       = BFES_Events::get( (int) $order->event_id );
		/* translators: %s: event. */
		$subject = sprintf( __( 'Refund for %s', 'artistlab-event-tickets-check-in' ), $ev ? $ev['title'] : '' );
		$hello   = sprintf( /* translators: %s: first name. */ __( 'Hi %s,', 'artistlab-event-tickets-check-in' ), strtok( $order->buyer_name, ' ' ) );
		$lines   = array( $hello );
		if ( (int) $refund['cents'] > 0 ) {
			/* translators: 1: amount, 2: order number. */
			$lines[] = sprintf( __( 'we have refunded %1$s for order %2$s. Depending on your bank it shows up in 5–10 days.', 'artistlab-event-tickets-check-in' ), BFES_Ticket_Types::money( (int) $refund['cents'], $order->currency ), BFES_Orders::number( $order ) );
		}
		$names = array();
		foreach ( BFES_Orders::tickets( $order_id ) as $k ) {
			if ( in_array( (int) $k->id, $refund['tickets'], true ) ) {
				$names[] = $k->holder_name . ' (' . $k->code . ')';
			}
		}
		if ( $names ) {
			/* translators: %s: names and codes of the tickets. */
			$lines[] = sprintf( _n( 'This ticket is no longer valid: %s.', 'These tickets are no longer valid: %s.', count( $names ), 'artistlab-event-tickets-check-in' ), implode( ', ', $names ) );
			$lines[] = __( 'Your other tickets stay valid.', 'artistlab-event-tickets-check-in' );
		}
		if ( '' !== (string) ( $refund['note'] ?? '' ) ) {
			$lines[] = (string) $refund['note'];
		}
		$body = implode( '', array_map( array( __CLASS__, 'p' ), $lines ) ) . self::event_block( $ev );
		$sent = self::send( $order->buyer_email, array( 'subject' => $subject, 'html' => self::layout( $subject, $body ), 'text' => implode( "\n\n", $lines ) . "\n", 'reply_to' => $ev ? $ev['contact'] : '' ) );
		if ( $switched ) {
			restore_previous_locale();
		}
		return $sent;
	}

	/** @return array { subject, html, text } */
	public static function buyer_email( $order, array $tickets ) {
		$ev    = BFES_Events::get( (int) $order->event_id );
		$title = $ev ? $ev['title'] : '';
		$first = strtok( $order->buyer_name, ' ' );
		$n     = count( $tickets );
		$subject = 1 === $n
			/* translators: %s: event. */
			? sprintf( __( 'Your ticket for %s', 'artistlab-event-tickets-check-in' ), $title )
			/* translators: 1: number of tickets, 2: event. */
			: sprintf( _n( 'Your %1$d ticket for %2$s', 'Your %1$d tickets for %2$s', $n, 'artistlab-event-tickets-check-in' ), $n, $title );
		/* translators: %s: first name. */
		$hello = sprintf( __( 'Hi %s,', 'artistlab-event-tickets-check-in' ), $first );
		$intro = _n( 'thank you for your order. Here is your ticket: show the QR code at the entrance, on your phone or printed.', 'thank you for your order. Here are your tickets: show the QR codes at the entrance, on your phone or printed.', $n, 'artistlab-event-tickets-check-in' );
		$order_rows = '';
		foreach ( BFES_Orders::items( $order->id ) as $it ) {
			$order_rows .= self::row( $it->qty . ' × ' . $it->name, BFES_Ticket_Types::money( (int) $it->price_cents * (int) $it->qty, $order->currency ) );
		}
		$order_rows .= self::row( '<strong>' . esc_html__( 'Total', 'artistlab-event-tickets-check-in' ) . '</strong>', '<strong>' . esc_html( BFES_Ticket_Types::money( (int) $order->total_cents, $order->currency ) ) . '</strong>', true );
		$vat         = BFES_Settings::vat_line( (int) $order->total_cents, $order->currency );
		if ( '' !== $vat ) {
			$order_rows .= self::row( '', $vat );
		}
		/* translators: %s: order number. */
		$order_head = sprintf( __( 'Order %s', 'artistlab-event-tickets-check-in' ), BFES_Orders::number( $order ) );
		$guests     = array_filter( $tickets, static function ( $t ) use ( $order ) { return '' !== $t->holder_email && strtolower( $t->holder_email ) !== strtolower( $order->buyer_email ); } );
		$body       = self::p( $hello ) . self::p( $intro ) . self::event_block( $ev ) . self::tickets_block( $tickets )
			. ( $guests ? self::p( __( 'Guests whose email you entered get their own ticket by email too.', 'artistlab-event-tickets-check-in' ), true ) : '' )
			. '<h3 style="margin:28px 0 8px;font-size:16px">' . esc_html( $order_head ) . '</h3><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:15px">' . $order_rows . '</table>'
			. self::button( BFES_Orders::order_url( $order ), __( 'View your order', 'artistlab-event-tickets-check-in' ), true )
			. self::my_tickets_line();
		$text = $hello . "\n\n" . $intro . "\n\n" . self::event_text( $ev ) . "\n" . self::tickets_text( $tickets ) . "\n" . $order_head . ': ' . BFES_Ticket_Types::money( (int) $order->total_cents, $order->currency ) . "\n" . BFES_Orders::order_url( $order ) . "\n";
		return array( 'subject' => $subject, 'html' => self::layout( $subject, $body ), 'text' => $text, 'reply_to' => $ev ? $ev['contact'] : '', 'ics_event' => $ev ? $ev['id'] : 0, 'ticket_ids' => array_map( static function ( $t ) { return (int) $t->id; }, $tickets ) );
	}

	/** @return array { subject, html, text } */
	public static function guest_email( $order, array $tickets ) {
		$ev    = BFES_Events::get( (int) $order->event_id );
		$title = $ev ? $ev['title'] : '';
		$n     = count( $tickets );
		/* translators: %s: event. */
		$subject = sprintf( _n( 'Your ticket for %s', 'Your tickets for %s', $n, 'artistlab-event-tickets-check-in' ), $title );
		$first   = strtok( $tickets[0]->holder_name, ' ' );
		/* translators: %s: first name. */
		$hello = sprintf( __( 'Hi %s,', 'artistlab-event-tickets-check-in' ), $first );
		$intro = 1 === $n
			/* translators: %s: buyer's name. */
			? sprintf( __( '%s booked a ticket for you. Show the QR code at the entrance, on your phone or printed.', 'artistlab-event-tickets-check-in' ), $order->buyer_name )
			/* translators: 1: buyer's name, 2: number of tickets. */
			: sprintf( _n( '%1$s booked %2$d ticket for you. Show the QR codes at the entrance, on your phone or printed.', '%1$s booked %2$d tickets for you. Show the QR codes at the entrance, on your phone or printed.', $n, 'artistlab-event-tickets-check-in' ), $order->buyer_name, $n );
		$body  = self::p( $hello ) . self::p( $intro ) . self::event_block( $ev ) . self::tickets_block( $tickets ) . self::my_tickets_line();
		$text  = $hello . "\n\n" . $intro . "\n\n" . self::event_text( $ev ) . "\n" . self::tickets_text( $tickets );
		return array( 'subject' => $subject, 'html' => self::layout( $subject, $body ), 'text' => $text, 'reply_to' => $ev ? $ev['contact'] : '', 'ics_event' => $ev ? $ev['id'] : 0, 'ticket_ids' => array_map( static function ( $t ) { return (int) $t->id; }, $tickets ) );
	}

	/** What was bought, total and VAT, and a button to the order (the admin's order screen for $admin). */
	public static function order_block( $order, $admin = false ) {
		$rows = '';
		foreach ( BFES_Orders::items( $order->id ) as $it ) {
			$rows .= self::row( $it->qty . ' × ' . $it->name, BFES_Ticket_Types::money( (int) $it->price_cents * (int) $it->qty, $order->currency ) );
		}
		if ( (int) ( $order->discount_cents ?? 0 ) > 0 ) {
			/* translators: %s: coupon code. */
			$rows .= self::row( sprintf( __( 'Coupon %s', 'artistlab-event-tickets-check-in' ), $order->coupon_code ), '-' . BFES_Ticket_Types::amount( (int) $order->discount_cents, $order->currency ) );
		}
		$rows .= self::row( '<strong>' . esc_html__( 'Total', 'artistlab-event-tickets-check-in' ) . '</strong>', '<strong>' . esc_html( BFES_Ticket_Types::money( (int) $order->total_cents, $order->currency ) ) . '</strong>', true );
		$vat   = BFES_Settings::vat_line( (int) $order->total_cents, $order->currency );
		if ( '' !== $vat ) {
			$rows .= self::row( '', $vat );
		}
		foreach ( class_exists( 'BFES_Invoices' ) ? BFES_Invoices::links( (int) $order->id ) : array() as $inv ) {
			$label = BFES_Invoices::CREDIT === $inv['kind'] ? __( 'Cancellation invoice', 'artistlab-event-tickets-check-in' ) : __( 'Invoice', 'artistlab-event-tickets-check-in' );
			$rows .= '<tr><td style="padding:8px 0;border-top:1px solid #e5e5ea;">' . esc_html( $label . ' ' . $inv['number'] ) . '</td><td align="right" style="padding:8px 0;border-top:1px solid #e5e5ea;"><a href="' . esc_url( $inv['url'] ) . '" style="color:#1d1d1f;font-weight:600">' . esc_html__( 'Download (PDF)', 'artistlab-event-tickets-check-in' ) . '</a></td></tr>';
		}
		/* translators: %s: order number. */
		$head = sprintf( __( 'Order %s', 'artistlab-event-tickets-check-in' ), BFES_Orders::number( $order ) );
		$who  = $admin ? '<p style="margin:0 0 8px;font-size:14px;color:#6e6e73">' . esc_html( $order->buyer_name . ' · ' . $order->buyer_email . ( ! empty( $order->buyer_phone ) ? ' · ' . $order->buyer_phone : '' ) ) . '</p>' : '';
		return '<h3 style="margin:28px 0 8px;font-size:16px">' . esc_html( $head ) . '</h3>' . $who . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:15px">' . $rows . '</table>'
			. ( $admin ? BFES_Questions::email_block( $order ) : '' ) // The answers to the checkout questions, for the organiser.
			. ( $admin ? self::button( BFES_Admin::url( 'bfes-orders', array( 'order' => (int) $order->id ) ), __( 'Open the order', 'artistlab-event-tickets-check-in' ), true ) : self::button( BFES_Orders::order_url( $order ), __( 'View your order', 'artistlab-event-tickets-check-in' ), true ) );
	}

	/* ------------------------------------------------------------------ pieces */

	public static function p( $text, $muted = false ) {
		return '<p style="margin:0 0 16px;font-size:16px;line-height:1.55' . ( $muted ? ';color:#6e6e73;font-size:14px' : '' ) . '">' . esc_html( $text ) . '</p>';
	}

	public static function row( $left, $right, $top = false ) {
		$b = $top ? 'border-top:2px solid #1d1d1f;' : 'border-top:1px solid #e5e5ea;';
		return '<tr><td style="padding:8px 0;' . $b . '">' . ( $top ? $left : esc_html( $left ) ) . '</td><td align="right" style="padding:8px 0;' . $b . '">' . ( $top ? $right : esc_html( $right ) ) . '</td></tr>';
	}

	public static function button( $url, $label, $quiet = false ) {
		$style = $quiet ? 'background:#ffffff;color:#1d1d1f;border:1px solid #d2d2d7' : 'background:#0071e3;color:#ffffff;border:1px solid #0071e3';
		return '<p style="margin:18px 0"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:12px 24px;border-radius:980px;' . $style . ';font-weight:600;text-decoration:none;font-size:15px">' . esc_html( $label ) . '</a></p>';
	}

	public static function event_facts( $ev ) {
		if ( ! $ev ) {
			return array();
		}
		$when  = BFES_Events::when( $ev );
		$where = $ev['online'] ? __( 'Online', 'artistlab-event-tickets-check-in' ) : trim( $ev['venue'] . ( '' !== $ev['address'] ? ', ' . $ev['address'] : '' ), ', ' );
		return array_filter( array(
			__( 'Date', 'artistlab-event-tickets-check-in' )  => $when['date'],
			__( 'Time', 'artistlab-event-tickets-check-in' )  => $when['time'],
			__( 'Where', 'artistlab-event-tickets-check-in' ) => $where,
		) );
	}

	/** The event box. $no_online: without the online link (admin emails, cancelled tickets). */
	public static function event_block( $ev, $no_online = false ) {
		if ( ! $ev ) {
			return '';
		}
		$rows = '';
		foreach ( self::event_facts( $ev ) as $k => $v ) {
			$rows .= '<tr><td style="padding:3px 14px 3px 0;color:#6e6e73;font-size:13px;vertical-align:top">' . esc_html( $k ) . '</td><td style="padding:3px 0;font-size:15px">' . esc_html( $v ) . '</td></tr>';
		}
		if ( ! $no_online && '' !== $ev['online_url'] && 'venue' !== $ev['mode'] ) {
			$rows .= '<tr><td style="padding:3px 14px 3px 0;color:#6e6e73;font-size:13px;vertical-align:top">' . esc_html__( 'Online', 'artistlab-event-tickets-check-in' ) . '</td><td style="padding:3px 0;font-size:15px"><a href="' . esc_url( $ev['online_url'] ) . '" style="color:#1d1d1f">' . esc_html__( 'Join the event online', 'artistlab-event-tickets-check-in' ) . '</a></td></tr>';
		}
		$dir = BFES_Frontend::directions_url( $ev );
		if ( $dir ) {
			$rows .= '<tr><td style="padding:3px 14px 3px 0;color:#6e6e73;font-size:13px;vertical-align:top">' . esc_html__( 'Directions', 'artistlab-event-tickets-check-in' ) . '</td><td style="padding:3px 0;font-size:15px"><a href="' . esc_url( $dir ) . '" style="color:#1d1d1f">Google Maps</a></td></tr>';
		}
		$cal = BFES_Calendar::links( $ev );
		if ( $cal ) {
			$rows .= '<tr><td style="padding:3px 14px 3px 0;color:#6e6e73;font-size:13px;vertical-align:top">' . esc_html__( 'Calendar', 'artistlab-event-tickets-check-in' ) . '</td><td style="padding:3px 0;font-size:15px"><a href="' . esc_url( $cal['google'] ) . '" style="color:#1d1d1f">Google</a> · <a href="' . esc_url( $cal['ics'] ) . '" style="color:#1d1d1f">' . esc_html__( 'Apple, Outlook', 'artistlab-event-tickets-check-in' ) . '</a></td></tr>';
		}
		return '<div style="margin:0 0 22px;padding:18px 20px;border-radius:16px;background:#f5f5f7"><p style="margin:0 0 8px;font-size:19px;font-weight:700"><a href="' . esc_url( $ev['url'] ) . '" style="color:#1d1d1f;text-decoration:none">' . esc_html( $ev['title'] ) . '</a></p>'
			. '<table role="presentation" cellpadding="0" cellspacing="0">' . $rows . '</table></div>';
	}

	public static function tickets_block( array $tickets ) {
		$out    = '';
		$types  = array();
		$accent = $tickets ? (string) apply_filters( 'bfes_ticket_accent', '#0071e3', (int) $tickets[0]->event_id ) : '#0071e3'; // ArtistLab Event Tickets Pro: the ticket design's colour.
		$accent = sanitize_hex_color( $accent ) ? $accent : '#0071e3';
		foreach ( $tickets as $tk ) {
			if ( ! isset( $types[ $tk->ticket_type_id ] ) ) {
				$tt                            = BFES_Ticket_Types::get( (int) $tk->ticket_type_id );
				$types[ $tk->ticket_type_id ] = $tt ? $tt->name : '';
			}
			$out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 12px;border:1px solid #e5e5ea;border-radius:14px;border-collapse:separate"><tr>'
				. '<td style="padding:14px 16px"><p style="margin:0;font-size:16px;font-weight:700">' . esc_html( $tk->holder_name ) . '</p>'
				. '<p style="margin:2px 0 0;font-size:14px;color:#6e6e73">' . esc_html( $types[ $tk->ticket_type_id ] ) . ' · ' . esc_html( $tk->code ) . '</p>' . ( '' !== (string) ( $tk->seat ?? '' ) ? '<p style="margin:4px 0 0;font-size:15px;font-weight:600">' . esc_html( $tk->seat ) . '</p>' : '' ) . '</td>'
				. '<td align="right" style="padding:14px 16px;white-space:nowrap"><a href="' . esc_url( BFES_Orders::ticket_url( $tk ) ) . '" style="display:inline-block;padding:10px 18px;border-radius:980px;background:' . esc_attr( $accent ) . ';color:#ffffff;font-weight:600;text-decoration:none;font-size:14px">' . esc_html__( 'Show ticket', 'artistlab-event-tickets-check-in' ) . '</a></td>'
				. '</tr></table>';
		}
		return $out;
	}

	public static function my_tickets_line() {
		$url = BFES_Settings::my_tickets_url();
		return $url ? '<p style="margin:22px 0 0;font-size:14px;color:#6e6e73">' . esc_html__( 'All your tickets, any time:', 'artistlab-event-tickets-check-in' ) . ' <a href="' . esc_url( $url ) . '" style="color:#1d1d1f">' . esc_html__( 'My tickets', 'artistlab-event-tickets-check-in' ) . '</a></p>' : '';
	}

	public static function event_text( $ev, $no_online = false ) {
		if ( ! $ev ) {
			return '';
		}
		$out = $ev['title'] . "\n";
		foreach ( self::event_facts( $ev ) as $k => $v ) {
			$out .= $k . ': ' . $v . "\n";
		}
		if ( ! $no_online && '' !== $ev['online_url'] && 'venue' !== $ev['mode'] ) {
			$out .= __( 'Online', 'artistlab-event-tickets-check-in' ) . ': ' . $ev['online_url'] . "\n";
		}
		return $out;
	}

	public static function tickets_text( array $tickets ) {
		$out = '';
		foreach ( $tickets as $tk ) {
			$out .= $tk->holder_name . ( '' !== (string) ( $tk->seat ?? '' ) ? ', ' . $tk->seat : '' ) . ' (' . $tk->code . '): ' . BFES_Orders::ticket_url( $tk ) . "\n";
		}
		return $out;
	}

	public static function layout( $title, $body ) {
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . esc_html( $title ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f5f5f7;color:#1d1d1f;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f7"><tr><td align="center" style="padding:28px 12px">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:20px;border-collapse:separate;overflow:hidden"><tr><td style="padding:22px 28px 0;color:#1d1d1f;font-size:17px;font-weight:700;letter-spacing:-.2px">' . esc_html( $site ) . '</td></tr>'
			. '<tr><td style="padding:28px">' . $body . '</td></tr></table>'
			. '<p style="margin:16px 0 0;font-size:12px;color:#6e6e73">' . esc_html( $site ) . ' · ' . esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</p>'
			. '</td></tr></table></body></html>';
	}
}
