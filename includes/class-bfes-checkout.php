<?php
/**
 * The checkout page: [bfes_checkout] (the plugin makes a "Checkout" page with it).
 *
 *   ?hold=<token>             the form: what is reserved and for how long, the buyer's name and email, optionally a
 *                             name and email for each ticket, the terms; then "Get tickets".
 *   ?order=<id>&key=<key>     afterwards (and from the email): the order with its tickets.
 *
 * Everything personal loads from the API (never cached); the page itself is the same for everybody. It is still
 * marked not to be cached, because it is a checkout.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Checkout {

	const SHORTCODE = 'bfes_checkout';

	public function register() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		add_filter( 'bfes_checkout_url', array( __CLASS__, 'checkout_url' ), 5 );
		add_action( 'template_redirect', array( __CLASS__, 'no_cache' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ), 20 );
	}

	public static function checkout_url( $url ) {
		return '' !== (string) $url ? $url : BFES_Settings::checkout_url();
	}

	private static function is_checkout() {
		$id = (int) get_option( BFES_Settings::CHECKOUT_PAGE );
		return ( $id && is_page( $id ) ) || ( is_singular() && has_shortcode( (string) get_post_field( 'post_content', get_the_ID() ), self::SHORTCODE ) );
	}

	public static function no_cache() {
		if ( self::is_checkout() ) {
			nocache_headers();
			do_action( 'litespeed_control_set_nocache', 'checkout' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook: don't cache this page.
			header( 'X-Robots-Tag: noindex' );
			header( 'Referrer-Policy: same-origin' );
		}
	}

	public static function register_assets() {
		wp_register_script( 'bfes-checkout', plugins_url( 'assets/checkout.js', BFES_FILE ), array(), BFES_VERSION, true );
		wp_localize_script( 'bfes-checkout', 'BFES_CHECKOUT', array(
			'api'     => esc_url_raw( rest_url( BFES_Rest::NS . '/' ) ),
			'terms'   => esc_url_raw( BFES_Settings::terms_url() ),
			'privacy' => esc_url_raw( BFES_Settings::privacy_url() ),
			'home'    => esc_url_raw( home_url( '/' ) ),
			'payReady' => BFES_Payments::any_ready(),
			'gateways' => BFES_Payments::ready_list(),
			'email2'   => BFES_Settings::email_twice(),
			'guests'   => BFES_Settings::guest_names(),
			'askPhone' => BFES_Settings::ask_phone(),
			'whatsapp' => BFES_Settings::whatsapp_for_buyers(),
			'invoiceCompany' => class_exists( 'BFES_Invoices' ) && BFES_Invoices::ask_company(),
			'coupons'  => class_exists( 'BFES_Coupons' ),
			'stripeJs' => 'https://js.stripe.com/v3/',
			'i18n'    => array(
				'loading'     => __( 'Loading…', 'artistlab-event-tickets-check-in' ),
				'bWant'       => __( 'I need an invoice for a company', 'artistlab-event-tickets-check-in' ),
				'bCompany'    => __( 'Company', 'artistlab-event-tickets-check-in' ),
				'bStreet'     => __( 'Street and number', 'artistlab-event-tickets-check-in' ),
				'bCity'       => __( 'Postcode and city', 'artistlab-event-tickets-check-in' ),
				'bCountry'    => __( 'Country', 'artistlab-event-tickets-check-in' ),
				'bCountryDefault' => __( 'Germany', 'artistlab-event-tickets-check-in' ),
				'bVat'        => __( 'VAT ID (optional)', 'artistlab-event-tickets-check-in' ),
				'bVatHint'    => __( 'For example DE123456789.', 'artistlab-event-tickets-check-in' ),
				'bCompanyNeeded' => __( 'Please enter the company name for the invoice.', 'artistlab-event-tickets-check-in' ),
				'bStreetNeeded'  => __( 'Please enter the street and number for the invoice.', 'artistlab-event-tickets-check-in' ),
				'bCityNeeded'    => __( 'Please enter the postcode and city for the invoice.', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: invoice number. */
				'invoiceN'    => __( 'Invoice %s', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: invoice number. */
				'creditN'     => __( 'Cancellation invoice %s', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: time left, e.g. 9:59. */
				'reserved'    => __( 'Your tickets are reserved for %s.', 'artistlab-event-tickets-check-in' ),
				'expired'     => __( 'Your reservation ran out, so the tickets went back on sale. Please choose them again.', 'artistlab-event-tickets-check-in' ),
				'backToEvent' => __( 'Back to the event', 'artistlab-event-tickets-check-in' ),
				'noHold'      => __( 'Nothing is reserved. Choose your tickets on an event page first.', 'artistlab-event-tickets-check-in' ),
				'seeEvents'   => __( 'See events', 'artistlab-event-tickets-check-in' ),
				'yourOrder'   => __( 'Your order', 'artistlab-event-tickets-check-in' ),
				'total'       => __( 'Total', 'artistlab-event-tickets-check-in' ),
				'yourDetails' => __( 'Your details', 'artistlab-event-tickets-check-in' ),
				'name'        => __( 'Full name', 'artistlab-event-tickets-check-in' ),
				'email'       => __( 'Email', 'artistlab-event-tickets-check-in' ),
				'email2'      => __( 'Email again', 'artistlab-event-tickets-check-in' ),
				'phone'       => __( 'Mobile number (optional)', 'artistlab-event-tickets-check-in' ),
				'phoneHint'   => __( 'With country code, for example +49 151 23456789.', 'artistlab-event-tickets-check-in' ),
				'waOptin'     => __( 'Send my tickets and event updates by WhatsApp (also to the numbers I enter for my guests).', 'artistlab-event-tickets-check-in' ),
				'guestPhone'  => __( 'Their mobile (optional)', 'artistlab-event-tickets-check-in' ),
				'emailHint'   => __( 'Your tickets are sent here.', 'artistlab-event-tickets-check-in' ),
				'emailsDiffer' => __( 'The two email addresses are not the same.', 'artistlab-event-tickets-check-in' ),
				'guests'      => __( 'Who are the tickets for?', 'artistlab-event-tickets-check-in' ),
				'guestsHint'  => __( 'Optional. Each name is printed on its ticket (empty: your name). With an email, that person also gets their own ticket.', 'artistlab-event-tickets-check-in' ),
				/* translators: %d: ticket number. */
				'ticketN'     => __( 'Ticket %d', 'artistlab-event-tickets-check-in' ),
				'guestName'   => __( 'Name on the ticket', 'artistlab-event-tickets-check-in' ),
				'guestEmail'  => __( 'Their email (optional)', 'artistlab-event-tickets-check-in' ),
				'questions'   => __( 'A few questions', 'artistlab-event-tickets-check-in' ),
				'perTicket'   => __( 'About each ticket', 'artistlab-event-tickets-check-in' ),
				'optional'    => __( 'optional', 'artistlab-event-tickets-check-in' ),
				'choose'      => __( 'Please choose', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: the question. */
				'qNeeded'     => __( 'Please answer "%s".', 'artistlab-event-tickets-check-in' ),
				/* translators: 1: the question, 2: ticket number. */
				'qNeededN'    => __( 'Please answer "%1$s" for ticket %2$d.', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: link to the terms. */
				'acceptTerms' => __( 'I accept the %s.', 'artistlab-event-tickets-check-in' ),
				'terms'       => __( 'terms', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: organiser's name. */
				'acceptEventTerms' => __( 'I accept the terms and conditions of %s for this event.', 'artistlab-event-tickets-check-in' ),
				'theOrganiser'     => __( 'the organiser', 'artistlab-event-tickets-check-in' ),
				'readEventTerms'   => __( 'Read the terms and conditions', 'artistlab-event-tickets-check-in' ),
				'needEventTerms'   => __( 'Please accept the organiser\'s terms and conditions to continue.', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: link to the privacy policy. */
				'privacyNote' => __( 'We use your details for this order and your tickets. See our %s.', 'artistlab-event-tickets-check-in' ),
				'privacy'     => __( 'privacy policy', 'artistlab-event-tickets-check-in' ),
				'getFree'     => __( 'Get tickets', 'artistlab-event-tickets-check-in' ),
				'sendRequest' => __( 'Send request', 'artistlab-event-tickets-check-in' ),
				'requestNote' => __( 'The organiser confirms each booking for this event. You get an email with your tickets as soon as yours is approved.', 'artistlab-event-tickets-check-in' ),
				'requested'   => __( 'Thanks, your request was sent. The organiser confirms each booking for this event: you get an email with your tickets as soon as yours is approved.', 'artistlab-event-tickets-check-in' ),
				'declined'    => __( 'Sorry, the organiser could not confirm this request.', 'artistlab-event-tickets-check-in' ),
				'couponQ'     => __( 'Have a coupon code?', 'artistlab-event-tickets-check-in' ),
				'couponApply' => __( 'Apply', 'artistlab-event-tickets-check-in' ),
				'couponRemove' => __( 'Remove', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: coupon code. */
				'couponLabel' => __( 'Coupon %s', 'artistlab-event-tickets-check-in' ),
				'getFreeOne'  => __( 'Get ticket', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: amount. */
				'pay'         => __( 'Pay %s', 'artistlab-event-tickets-check-in' ),
				'toPayment'   => __( 'Continue to payment', 'artistlab-event-tickets-check-in' ),
				'payTitle'    => __( 'Payment', 'artistlab-event-tickets-check-in' ),
				'payWith'     => __( 'Pay with', 'artistlab-event-tickets-check-in' ),
				'payNoHandler' => __( 'This payment method could not be loaded. Please reload the page or choose another one.', 'artistlab-event-tickets-check-in' ),
				'payNote'     => __( 'Secure payment by Stripe. Your card details go straight to Stripe and never reach this website. Your tickets are emailed as soon as the payment is confirmed.', 'artistlab-event-tickets-check-in' ),
				'payFailed'   => __( 'The payment did not go through. Please try again or choose another way to pay.', 'artistlab-event-tickets-check-in' ),
				'payLoadFailed' => __( 'The payment form could not be loaded. Please check your connection and reload the page.', 'artistlab-event-tickets-check-in' ),
				'payLong'     => __( 'Your payment is still being confirmed. You can close this page: your tickets are emailed as soon as it is done.', 'artistlab-event-tickets-check-in' ),
				'payLater'    => __( 'Online payment is not set up on this site yet, so only free tickets can be booked here.', 'artistlab-event-tickets-check-in' ),
				'working'     => __( 'One moment…', 'artistlab-event-tickets-check-in' ),
				'cancel'      => __( 'Cancel and give the tickets back', 'artistlab-event-tickets-check-in' ),
				'error'       => __( 'Sorry, something went wrong. Please try again.', 'artistlab-event-tickets-check-in' ),
				'thanks'      => __( 'You\'re in!', 'artistlab-event-tickets-check-in' ),
				'addCal'      => __( 'Add to calendar', 'artistlab-event-tickets-check-in' ),
				'icsCal'      => __( 'Apple Calendar, Outlook (.ics)', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: email address. */
				'sentTo'      => __( 'We\'ve emailed your tickets to %s. You can also open them here:', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: order number. */
				'orderN'      => __( 'Order %s', 'artistlab-event-tickets-check-in' ),
				'showTicket'  => __( 'Show ticket', 'artistlab-event-tickets-check-in' ),
				'myTickets'   => __( 'All your tickets: My tickets', 'artistlab-event-tickets-check-in' ),
				'pending'     => __( 'We are waiting for your payment to be confirmed. This page updates by itself.', 'artistlab-event-tickets-check-in' ),
				'failed'      => __( 'Sorry, these tickets sold out while you were checking out. Nothing was charged.', 'artistlab-event-tickets-check-in' ),
				'cancelled'   => __( 'This order was cancelled.', 'artistlab-event-tickets-check-in' ),
				'notFound'    => __( 'We could not find this order. Please use the link in your email.', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: email address. */
				'guestGets'   => __( 'emailed to %s', 'artistlab-event-tickets-check-in' ),
			),
		) );
	}

	public static function shortcode() {
		wp_enqueue_style( 'bfes' );
		wp_enqueue_script( 'bfes-checkout' );
		return '<div class="bfes-checkout" data-bfes-checkout aria-live="polite"><p class="bfes-muted">' . esc_html__( 'Loading…', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<noscript><p>' . esc_html__( 'Please switch on JavaScript to check out.', 'artistlab-event-tickets-check-in' ) . '</p></noscript></div>';
	}
}
