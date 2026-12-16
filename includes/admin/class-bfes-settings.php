<?php
/**
 * Event Tickets → Settings, in tabs:
 *
 *   Event page   what visitors see: date, time, place, map link, organiser, "only X left", sale end, programme, terms
 *   Payments     Stripe (on/off, test/live keys, webhook, Klarna, connection test), PayPal (Pro), currency, VAT
 *   Checkout     reservation time, email typed twice, names per ticket, terms page, organiser's default terms, pages
 *   Emails       sender name and address, reply address
 *   Advanced     photos and videos, Google sign-in
 *
 * One form for all tabs (switching tabs loses nothing); "Save changes" saves everything. Secret keys are never shown
 * again after saving (only their last four characters); an empty field keeps them.
 *
 * The getters are used everywhere (also outside the admin).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Settings {

	const GROUP           = 'bfes_settings';
	const CHECKOUT_PAGE   = 'bfes_checkout_page';
	const MY_TICKETS_PAGE = 'bfes_my_tickets_page';
	const TERMS_PAGE      = 'bfes_terms_page';
	const FROM_NAME       = 'bfes_email_from_name';
	const FROM_EMAIL      = 'bfes_email_from';
	const REPLY_TO        = 'bfes_email_reply_to';
	const GOOGLE_ID       = 'bfes_google_client_id';
	const GOOGLE_SECRET   = 'bfes_google_client_secret';

	/** Event page switches and their defaults. */
	const SHOW = array(
		'date'      => 1,
		'time'      => 1,
		'location'  => 1,
		'map'       => 1,
		'map_embed' => 1,
		'organiser' => 1,
		'left'      => 1,
		'sale_end'  => 0,
		'programme' => 1,
		'speakers'  => 1,
		'terms'     => 1,
	);

	/** Currencies: symbol, symbol before the amount, decimal mark, thousands mark. */
	const CURRENCIES = array(
		'EUR' => array( '€', false, ',', '.' ),
		'CHF' => array( 'CHF', true, '.', "'" ),
		'GBP' => array( '£', true, '.', ',' ),
		'USD' => array( '$', true, '.', ',' ),
		'SEK' => array( 'kr', false, ',', ' ' ),
		'DKK' => array( 'kr.', false, ',', '.' ),
		'PLN' => array( 'zł', false, ',', ' ' ),
		'INR' => array( '₹', true, '.', ',' ),
	);

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', static function () {
			if ( 'bfes-settings' === ( isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				wp_enqueue_media();
			}
		} );
	}

	/** Settings that change how the plugin works everywhere (front end, REST, cron). */
	public static function hooks() {
		add_filter( 'bfes_hold_minutes', array( __CLASS__, 'hold_minutes' ) );
		add_filter( 'bfes_show_left_below', array( __CLASS__, 'left_below' ) );
	}

	/* ------------------------------------------------------------------ getters */

	private static function page_url( $option ) {
		$id = (int) get_option( $option );
		return $id && 'publish' === get_post_status( $id ) ? (string) get_permalink( $id ) : '';
	}

	public static function checkout_url() {
		return self::page_url( self::CHECKOUT_PAGE );
	}

	public static function my_tickets_url() {
		return self::page_url( self::MY_TICKETS_PAGE );
	}

	/** The terms page to accept at checkout ('' = no checkbox). */
	public static function terms_url() {
		return (string) apply_filters( 'bfes_terms_url', self::page_url( self::TERMS_PAGE ) );
	}

	public static function privacy_url() {
		return (string) get_privacy_policy_url();
	}

	public static function from_name() {
		$n = trim( (string) get_option( self::FROM_NAME, '' ) );
		return '' !== $n ? $n : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/** '' = WordPress's default sender (or the SMTP plugin's). */
	public static function from_email() {
		return (string) get_option( self::FROM_EMAIL, '' );
	}

	public static function reply_to() {
		$r = (string) get_option( self::REPLY_TO, '' );
		return '' !== $r ? $r : (string) get_option( 'admin_email' );
	}

	/** @return string[] Where admin notifications go (Settings → Emails), default the site's admin email. */
	public static function admin_emails() {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) get_option( 'bfes_admin_emails', '' ) ) as $e ) {
			$e = strtolower( sanitize_email( $e ) );
			if ( is_email( $e ) ) {
				$out[] = $e;
			}
		}
		return $out ? array_values( array_unique( $out ) ) : array( strtolower( (string) get_option( 'admin_email' ) ) );
	}

	/** Does checkout ask for a phone number? (Always when a WhatsApp automation for customers or guests is on.) */
	public static function ask_phone() {
		return (bool) get_option( 'bfes_ask_phone', 0 ) || self::whatsapp_for_buyers();
	}

	/** Is a WhatsApp automation for customers, guests or everyone switched on (and WhatsApp set up)? */
	public static function whatsapp_for_buyers() {
		if ( ! class_exists( 'BFES_WhatsApp' ) || ! class_exists( 'BFES_Automations' ) || ! BFES_WhatsApp::ready() ) {
			return false;
		}
		foreach ( BFES_Automations::all() as $r ) {
			if ( $r['enabled'] && 'whatsapp' === $r['channel'] && 'admin' !== $r['audience'] ) {
				return true;
			}
		}
		return false;
	}

	public static function google_id() {
		return defined( 'BFES_GOOGLE_CLIENT_ID' ) ? (string) BFES_GOOGLE_CLIENT_ID : trim( (string) get_option( self::GOOGLE_ID, '' ) );
	}

	public static function google_secret() {
		return defined( 'BFES_GOOGLE_CLIENT_SECRET' ) ? (string) BFES_GOOGLE_CLIENT_SECRET : trim( (string) get_option( self::GOOGLE_SECRET, '' ) );
	}

	/** Does the event page show this part? (keys of SHOW) */
	public static function show( $what ) {
		return (bool) get_option( 'bfes_show_' . $what, self::SHOW[ $what ] ?? 1 );
	}

	/** Tickets are chosen on a page of their own (the event page shows a floating button), or on the event page. */
	public static function ticket_page() {
		return (bool) get_option( 'bfes_ticket_page', 1 );
	}

	public static function hold_minutes( $minutes = 15 ) {
		return max( 5, min( 60, (int) get_option( 'bfes_hold_minutes', $minutes ) ) );
	}

	public static function left_below( $n = 15 ) {
		return self::show( 'left' ) ? max( 1, (int) get_option( 'bfes_left_below', $n ) ) : -1;
	}

	public static function email_twice() {
		return (bool) get_option( 'bfes_email_twice', 1 );
	}

	public static function guest_names() {
		return (bool) get_option( 'bfes_guest_names', 1 );
	}

	public static function currency() {
		$c = strtoupper( (string) get_option( 'bfes_currency', 'EUR' ) );
		return isset( self::CURRENCIES[ $c ] ) ? $c : 'EUR';
	}

	/** Format of a currency for the browser: { symbol, before, decimal, thousands }. */
	public static function currency_format( $code = null ) {
		$f = self::CURRENCIES[ $code ? strtoupper( $code ) : self::currency() ] ?? self::CURRENCIES['EUR'];
		return array( 'symbol' => $f[0], 'before' => $f[1], 'decimal' => $f[2], 'thousands' => $f[3] );
	}

	/** VAT rate in percent included in the prices (0 = don't show VAT). */
	public static function vat_rate() {
		return max( 0, min( 50, (float) str_replace( ',', '.', (string) get_option( 'bfes_vat_rate', '0' ) ) ) );
	}

	/** "incl. 19 % VAT: 3,19 €" for a gross amount, or '' when VAT is not shown. */
	public static function vat_line( $cents, $currency = 'EUR' ) {
		$rate = self::vat_rate();
		if ( $rate <= 0 || $cents <= 0 ) {
			return '';
		}
		$vat = (int) round( $cents - $cents / ( 1 + $rate / 100 ) );
		/* translators: 1: rate, 2: amount. */
		return sprintf( __( 'incl. %1$s %% VAT: %2$s', 'artistlab-event-tickets-check-in' ), rtrim( rtrim( number_format( $rate, 2, ',', '' ), '0' ), ',' ), BFES_Ticket_Types::money( $vat, $currency ) );
	}

	/* ------------------------------------------------------------------ saving */

	public function menu() {
		add_submenu_page( BFES_Admin::SLUG, __( 'Settings', 'artistlab-event-tickets-check-in' ), __( 'Settings', 'artistlab-event-tickets-check-in' ), 'manage_options', 'bfes-settings', array( $this, 'page' ) );
	}

	public function register_settings() {
		$bool = static function ( $v ) { return $v ? 1 : 0; };
		$text = static function ( $v ) { return trim( sanitize_text_field( (string) $v ) ); };
		foreach ( array( self::CHECKOUT_PAGE, self::MY_TICKETS_PAGE, self::TERMS_PAGE ) as $o ) {
			register_setting( self::GROUP, $o, array( 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => 0 ) );
		}
		foreach ( self::SHOW as $k => $default ) {
			register_setting( self::GROUP, 'bfes_show_' . $k, array( 'type' => 'integer', 'sanitize_callback' => $bool, 'default' => $default ) );
		}
		register_setting( self::GROUP, 'bfes_ticket_page', array( 'type' => 'integer', 'sanitize_callback' => $bool, 'default' => 1 ) );
		register_setting( self::GROUP, 'bfes_waitlist', array( 'type' => 'integer', 'sanitize_callback' => $bool, 'default' => 1 ) );
		register_setting( self::GROUP, 'bfes_waitlist_hours', array( 'type' => 'integer', 'sanitize_callback' => static function ( $v ) { return max( 1, min( 168, (int) $v ) ); }, 'default' => 24 ) );
		register_setting( self::GROUP, 'bfes_left_below', array( 'type' => 'integer', 'sanitize_callback' => static function ( $v ) { return max( 1, min( 1000, (int) $v ) ); }, 'default' => 15 ) );
		register_setting( self::GROUP, 'bfes_hold_minutes', array( 'type' => 'integer', 'sanitize_callback' => static function ( $v ) { return max( 5, min( 60, (int) $v ) ); }, 'default' => 15 ) );
		register_setting( self::GROUP, 'bfes_email_twice', array( 'type' => 'integer', 'sanitize_callback' => $bool, 'default' => 1 ) );
		register_setting( self::GROUP, 'bfes_guest_names', array( 'type' => 'integer', 'sanitize_callback' => $bool, 'default' => 1 ) );
		register_setting( self::GROUP, 'bfes_currency', array( 'type' => 'string', 'sanitize_callback' => static function ( $v ) { $v = strtoupper( (string) $v ); return isset( self::CURRENCIES[ $v ] ) ? $v : 'EUR'; }, 'default' => 'EUR' ) );
		register_setting( self::GROUP, 'bfes_vat_rate', array( 'type' => 'string', 'sanitize_callback' => static function ( $v ) { return (string) max( 0, min( 50, (float) str_replace( ',', '.', (string) $v ) ) ); }, 'default' => '0' ) );
		register_setting( self::GROUP, self::FROM_NAME, array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
		register_setting( self::GROUP, self::FROM_EMAIL, array( 'type' => 'string', 'sanitize_callback' => 'sanitize_email', 'default' => '' ) );
		register_setting( self::GROUP, 'bfes_admin_emails', array( 'type' => 'string', 'sanitize_callback' => static function ( $v ) { return implode( ', ', array_filter( array_map( 'sanitize_email', preg_split( '/[\s,;]+/', (string) $v ) ), 'is_email' ) ); }, 'default' => '' ) );
		register_setting( self::GROUP, 'bfes_ask_phone', array( 'type' => 'integer', 'sanitize_callback' => $bool, 'default' => 0 ) );
		register_setting( self::GROUP, self::REPLY_TO, array( 'type' => 'string', 'sanitize_callback' => 'sanitize_email', 'default' => '' ) );
		register_setting( self::GROUP, self::GOOGLE_ID, array( 'type' => 'string', 'sanitize_callback' => $text, 'default' => '' ) );
		register_setting( self::GROUP, self::GOOGLE_SECRET, array( 'type' => 'string', 'sanitize_callback' => static function ( $v ) { return self::keep_secret( self::GOOGLE_SECRET, $v ); }, 'default' => '' ) );
		register_setting( self::GROUP, 'bfes_stripe_enabled', array( 'type' => 'integer', 'sanitize_callback' => $bool, 'default' => 1 ) );
		register_setting( self::GROUP, 'bfes_stripe_mode', array( 'type' => 'string', 'sanitize_callback' => static function ( $v ) { return 'live' === $v ? 'live' : 'test'; }, 'default' => 'test' ) );
		register_setting( self::GROUP, 'bfes_stripe_klarna', array( 'type' => 'integer', 'sanitize_callback' => $bool, 'default' => 0 ) );
		foreach ( array( 'test', 'live' ) as $mode ) {
			register_setting( self::GROUP, 'bfes_stripe_pk_' . $mode, array( 'type' => 'string', 'sanitize_callback' => $text, 'default' => '' ) );
			foreach ( array( 'sk', 'whsec' ) as $k ) {
				$opt = 'bfes_stripe_' . $k . '_' . $mode;
				register_setting( self::GROUP, $opt, array( 'type' => 'string', 'sanitize_callback' => static function ( $v ) use ( $opt ) { return self::keep_secret( $opt, $v ); }, 'default' => '' ) );
			}
		}
		register_setting( self::GROUP, 'bfes_default_terms', array( 'type' => 'string', 'sanitize_callback' => array( __CLASS__, 'sanitize_terms' ), 'default' => '' ) );
		register_setting( self::GROUP, BFES_Media::KEEP_ORIGINALS, array( 'type' => 'integer', 'sanitize_callback' => $bool, 'default' => 1 ) );
	}

	public static function keep_secret( $opt, $value ) {
		if ( ! empty( $_POST[ $opt . '_remove' ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- options.php checked the nonce.
			return '';
		}
		$value = trim( sanitize_text_field( (string) $value ) );
		return '' !== $value ? $value : (string) get_option( $opt, '' );
	}

	/** Default organiser terms: simple formatting allowed; every version is kept for the orders that accepted it. */
	public static function sanitize_terms( $value ) {
		$value = trim( wp_kses_post( (string) $value ) );
		BFES_Events::remember_terms( $value );
		return $value;
	}

	/* ------------------------------------------------------------------ page pieces */

	public static function toggle( $opt, $default, $label ) {
		return '<span class="bfes-sw"><input type="hidden" name="' . esc_attr( $opt ) . '" value="0"><input type="checkbox" role="switch" id="' . esc_attr( $opt ) . '" name="' . esc_attr( $opt ) . '" value="1"' . checked( (int) get_option( $opt, $default ), 1, false ) . ' aria-label="' . esc_attr( $label ) . '"><label for="' . esc_attr( $opt ) . '" aria-hidden="true"></label></span>';
	}

	public static function row( $title, $desc, $control, $id = '' ) {
		return '<div class="bfes-set-row"' . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '><div class="bfes-set-row__text"><p class="bfes-set-row__title">' . esc_html( $title ) . '</p>' . ( '' !== $desc ? '<p class="bfes-set-row__desc">' . $desc . '</p>' : '' ) . '</div><div class="bfes-set-row__control">' . $control . '</div></div>'; // $desc and $control are escaped by the callers.
	}

	public static function secret( $opt, $placeholder ) {
		$saved = (string) get_option( $opt, '' );
		$hint  = '' !== $saved ? sprintf( /* translators: %s: last characters. */ __( 'Saved (…%s). Leave empty to keep it.', 'artistlab-event-tickets-check-in' ), substr( $saved, -4 ) ) : $placeholder;
		return '<span class="bfes-secret"><input type="password" autocomplete="new-password" spellcheck="false" class="bfes-in" name="' . esc_attr( $opt ) . '" value="" placeholder="' . esc_attr( $hint ) . '">'
			. '<button type="button" class="bfes-secret__eye" data-eye aria-label="' . esc_attr__( 'Show what you type', 'artistlab-event-tickets-check-in' ) . '"><span class="dashicons dashicons-visibility" aria-hidden="true"></span></button></span>'
			. ( '' !== $saved ? '<label class="bfes-secret__rm"><input type="checkbox" name="' . esc_attr( $opt ) . '_remove" value="1"> ' . esc_html__( 'remove the saved one', 'artistlab-event-tickets-check-in' ) . '</label>' : '' );
	}

	public static function section( $id, $title, $sub, $body ) {
		return '<section class="bfes-set-card" id="bfes-set-' . esc_attr( $id ) . '"><header><h2>' . esc_html( $title ) . '</h2>' . ( '' !== $sub ? '<p>' . esc_html( $sub ) . '</p>' : '' ) . '</header>' . $body . '</section>';
	}

	/* ------------------------------------------------------------------ page */

	public function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = array(
			'event'    => array( __( 'Event page', 'artistlab-event-tickets-check-in' ), array( 'show' => __( 'What visitors see', 'artistlab-event-tickets-check-in' ), 'tickets-display' => __( 'Tickets', 'artistlab-event-tickets-check-in' ) ) ),
			'payments' => array( __( 'Payments', 'artistlab-event-tickets-check-in' ), array( 'methods' => __( 'Payment methods', 'artistlab-event-tickets-check-in' ), 'currency' => __( 'Currency', 'artistlab-event-tickets-check-in' ), 'tax' => __( 'VAT', 'artistlab-event-tickets-check-in' ) ) ),
			'checkout' => array( __( 'Checkout', 'artistlab-event-tickets-check-in' ), array( 'form' => __( 'Checkout form', 'artistlab-event-tickets-check-in' ), 'terms' => __( 'Terms and conditions', 'artistlab-event-tickets-check-in' ), 'pages' => __( 'Pages', 'artistlab-event-tickets-check-in' ) ) ),
			'emails'   => array( __( 'Emails', 'artistlab-event-tickets-check-in' ), array( 'sender' => __( 'Sender', 'artistlab-event-tickets-check-in' ), 'admin-mail' => __( 'Admin notifications', 'artistlab-event-tickets-check-in' ) ) ),
			'advanced' => array( __( 'Advanced', 'artistlab-event-tickets-check-in' ), array( 'media' => __( 'Photos and videos', 'artistlab-event-tickets-check-in' ), 'google' => __( 'Google sign-in', 'artistlab-event-tickets-check-in' ), 'helper' => __( 'Support access', 'artistlab-event-tickets-check-in' ) ) ),
		);
		// ArtistLab Event Tickets Pro adds tabs: key => array( label, array( section id => label ), callback returning the HTML ).
		$tabs = (array) apply_filters( 'bfes_settings_tabs', $tabs );
		if ( isset( $tabs['advanced'] ) ) { // Advanced stays last.
			$adv = $tabs['advanced'];
			unset( $tabs['advanced'] );
			$tabs['advanced'] = $adv;
		}
		$notes = '';
		$test  = get_transient( 'bfes_stripe_test_' . get_current_user_id() );
		if ( false !== $test ) {
			delete_transient( 'bfes_stripe_test_' . get_current_user_id() );
			$notes .= '<div class="notice notice-' . ( 'ok' === $test ? 'success' : 'error' ) . '"><p>' . esc_html( 'ok' === $test ? __( 'Stripe answered: the secret key works.', 'artistlab-event-tickets-check-in' ) : sprintf( /* translators: %s: error. */ __( 'Stripe connection failed: %s', 'artistlab-event-tickets-check-in' ), $test ) ) . '</p></div>';
		}

		ob_start();
		settings_errors();
		$notes = ob_get_clean() . $notes;
		echo '<div class="wrap bfes-admin bfes-set"><form method="post" action="options.php" id="bfes-settings-form">';
		settings_fields( self::GROUP );
		echo '<div class="bfes-set-head"><h1>' . esc_html__( 'Settings', 'artistlab-event-tickets-check-in' ) . '</h1><button type="submit" class="bfes-btn-ink">' . esc_html__( 'Save changes', 'artistlab-event-tickets-check-in' ) . '</button></div><hr class="wp-header-end">' . $notes; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<nav class="bfes-set-tabs" role="tablist">';
		foreach ( $tabs as $k => $t ) {
			echo '<button type="button" role="tab" data-tab="' . esc_attr( $k ) . '" aria-selected="false">' . esc_html( $t[0] ) . '</button>';
		}
		echo '</nav>';
		foreach ( $tabs as $k => $t ) {
			echo '<div class="bfes-set-panel" data-panel="' . esc_attr( $k ) . '" hidden><aside class="bfes-set-side"><ul>';
			foreach ( $t[1] as $sid => $label ) {
				echo '<li><a href="#bfes-set-' . esc_attr( $sid ) . '">' . esc_html( $label ) . '</a></li>';
			}
			echo '</ul><div class="bfes-set-help"><p>' . esc_html__( 'Changes apply to every event. Save to keep them.', 'artistlab-event-tickets-check-in' ) . '</p></div></aside><div class="bfes-set-main">';
			echo call_user_func( isset( $t[2] ) && is_callable( $t[2] ) ? $t[2] : array( __CLASS__, 'tab_' . $k ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
			echo '</div></div>';
		}
		echo '</form></div>';
		self::script();
	}

	private static function tab_event() {
		$s = array(
			'date'      => array( __( 'Date', 'artistlab-event-tickets-check-in' ), __( 'The day of the event, above the description.', 'artistlab-event-tickets-check-in' ) ),
			'time'      => array( __( 'Time', 'artistlab-event-tickets-check-in' ), __( 'Start and end time.', 'artistlab-event-tickets-check-in' ) ),
			'location'  => array( __( 'Place', 'artistlab-event-tickets-check-in' ), __( 'Venue and address (online events say "Online").', 'artistlab-event-tickets-check-in' ) ),
			'map'       => array( __( 'Map link', 'artistlab-event-tickets-check-in' ), __( 'The venue links to Google Maps, and tickets and ticket emails get a "Directions" link.', 'artistlab-event-tickets-check-in' ) ),
			'map_embed' => array( __( 'Map on the event page', 'artistlab-event-tickets-check-in' ), __( 'A map under the details. It loads from Google Maps only when a visitor clicks "Show map": nothing goes to Google before that.', 'artistlab-event-tickets-check-in' ) ),
			'organiser' => array( __( 'Organiser', 'artistlab-event-tickets-check-in' ), __( 'Who organises the event.', 'artistlab-event-tickets-check-in' ) ),
			'programme' => array( __( 'Programme', 'artistlab-event-tickets-check-in' ), __( 'The running order, when an event has one.', 'artistlab-event-tickets-check-in' ) ),
			'speakers'  => array( __( 'Speakers and organisers', 'artistlab-event-tickets-check-in' ), __( 'Cards with photo, bio and links, when an event has them.', 'artistlab-event-tickets-check-in' ) ),
			'terms'     => array( __( 'Terms and conditions', 'artistlab-event-tickets-check-in' ), __( 'The organiser\'s terms, folded away under the tickets (buyers still accept them at checkout).', 'artistlab-event-tickets-check-in' ) ),
		);
		$rows = '';
		foreach ( $s as $k => $v ) {
			$rows .= self::row( $v[0], esc_html( $v[1] ), self::toggle( 'bfes_show_' . $k, self::SHOW[ $k ], $v[0] ) );
		}
		$t = self::row( __( 'Tickets on their own page', 'artistlab-event-tickets-check-in' ), esc_html__( 'Visitors choose their tickets on a page of their own; the event page shows a floating "Get tickets" button with the prices. Off: the tickets sit next to the event details.', 'artistlab-event-tickets-check-in' ), self::toggle( 'bfes_ticket_page', 1, __( 'Tickets on their own page', 'artistlab-event-tickets-check-in' ) ) )
			. self::row( __( '"Only X left"', 'artistlab-event-tickets-check-in' ), esc_html__( 'Shows how many tickets are left when few remain: creates urgency, hides big empty numbers.', 'artistlab-event-tickets-check-in' ) . '<br><label>' . esc_html__( 'when at most', 'artistlab-event-tickets-check-in' ) . ' <input type="number" min="1" max="1000" class="bfes-in bfes-in--tiny" name="bfes_left_below" value="' . (int) get_option( 'bfes_left_below', 15 ) . '"> ' . esc_html__( 'are left', 'artistlab-event-tickets-check-in' ) . '</label>', self::toggle( 'bfes_show_left', 1, __( 'Only X left', 'artistlab-event-tickets-check-in' ) ) )
			. self::row( __( 'Sale end date', 'artistlab-event-tickets-check-in' ), esc_html__( 'Shows "Sale ends …" under ticket types that have an end date (for example early bird).', 'artistlab-event-tickets-check-in' ), self::toggle( 'bfes_show_sale_end', 0, __( 'Sale end date', 'artistlab-event-tickets-check-in' ) ) );
		$t .= self::row( __( 'Waiting list', 'artistlab-event-tickets-check-in' ), esc_html__( 'When a ticket is sold out, visitors can join a waiting list. When places free up (a refund, a cancelled ticket, more stock), the first in line gets an email with the places reserved for them.', 'artistlab-event-tickets-check-in' ) . '<br><label>' . esc_html__( 'Hours to book', 'artistlab-event-tickets-check-in' ) . ' <input class="bfes-in bfes-in--num" style="display:inline-block;width:90px" type="number" min="1" max="168" name="bfes_waitlist_hours" value="' . (int) get_option( 'bfes_waitlist_hours', 24 ) . '"></label>', self::toggle( 'bfes_waitlist', 1, __( 'Waiting list', 'artistlab-event-tickets-check-in' ) ) );
		return self::section( 'show', __( 'What visitors see', 'artistlab-event-tickets-check-in' ), __( 'Switch parts of the event page on or off.', 'artistlab-event-tickets-check-in' ), $rows )
			. self::section( 'tickets-display', __( 'Tickets', 'artistlab-event-tickets-check-in' ), '', $t );
	}

	private static function tab_payments() {
		$mode   = BFES_Stripe::mode();
		$ready  = BFES_Stripe::ready();
		$status = ! get_option( 'bfes_stripe_enabled', 1 ) ? __( 'Switched off.', 'artistlab-event-tickets-check-in' ) : ( $ready ? sprintf( /* translators: %s: test or live. */ __( 'Ready in %s mode.', 'artistlab-event-tickets-check-in' ), $mode ) : __( 'Not set up: only free tickets can be booked.', 'artistlab-event-tickets-check-in' ) );
		$keys   = '';
		foreach ( array( 'test' => __( 'Test keys', 'artistlab-event-tickets-check-in' ), 'live' => __( 'Live keys', 'artistlab-event-tickets-check-in' ) ) as $m => $label ) {
			$keys .= '<fieldset class="bfes-set-keys" data-mode="' . esc_attr( $m ) . '"><legend>' . esc_html( $label ) . '</legend><div class="bfes-set-grid">'
				. '<p><label>' . esc_html__( 'Publishable key', 'artistlab-event-tickets-check-in' ) . '<input class="bfes-in" spellcheck="false" name="bfes_stripe_pk_' . esc_attr( $m ) . '" value="' . esc_attr( (string) get_option( 'bfes_stripe_pk_' . $m, '' ) ) . '" placeholder="pk_' . esc_attr( $m ) . '_…"></label></p>'
				. '<p><label>' . esc_html__( 'Secret key', 'artistlab-event-tickets-check-in' ) . self::secret( 'bfes_stripe_sk_' . $m, 'sk_' . $m . '_…' ) . '</label></p>'
				. '<p class="bfes-set-wide"><label>' . esc_html__( 'Webhook signing secret', 'artistlab-event-tickets-check-in' ) . self::secret( 'bfes_stripe_whsec_' . $m, 'whsec_…' ) . '</label></p></div></fieldset>';
		}
		$stripe = '<div class="bfes-pay' . ( get_option( 'bfes_stripe_enabled', 1 ) ? '' : ' is-off' ) . '" id="bfes-payments"><div class="bfes-pay__head"><div><p class="bfes-pay__name">Stripe</p><p class="bfes-set-row__desc">' . esc_html__( 'Cards, Apple Pay, Google Pay, Klarna. Card details go straight to Stripe; an order counts as paid only when Stripe confirms it to this site.', 'artistlab-event-tickets-check-in' ) . '</p></div>' . self::toggle( 'bfes_stripe_enabled', 1, 'Stripe' ) . '</div>'
			. '<div class="bfes-pay__body"><p class="bfes-pay__status ' . ( $ready && get_option( 'bfes_stripe_enabled', 1 ) ? 'is-ok' : 'is-off' ) . '">' . esc_html( $status ) . ( $ready && '' === BFES_Stripe::webhook_secret() ? ' <strong>' . esc_html__( 'The webhook signing secret is missing: orders would never be marked paid.', 'artistlab-event-tickets-check-in' ) . '</strong>' : '' ) . ' <a class="bfes-btn-line" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bfes_stripe_test' ), 'bfes_stripe_test' ) ) . '">' . esc_html__( 'Test the connection', 'artistlab-event-tickets-check-in' ) . '</a></p>'
			. '<div class="bfes-pick bfes-pick--small"><label><input type="radio" name="bfes_stripe_mode" value="test"' . checked( $mode, 'test', false ) . '><span>' . esc_html__( 'Test mode', 'artistlab-event-tickets-check-in' ) . '</span></label><label><input type="radio" name="bfes_stripe_mode" value="live"' . checked( $mode, 'live', false ) . '><span>' . esc_html__( 'Live: real money', 'artistlab-event-tickets-check-in' ) . '</span></label></div>'
			. '<p class="bfes-set-row__desc">' . esc_html__( 'Keys: Stripe dashboard → Developers → API keys. Start with test mode and the test card 4242 4242 4242 4242.', 'artistlab-event-tickets-check-in' ) . '</p>' . $keys
			. '<p><label class="bfes-lbl">' . esc_html__( 'Webhook address', 'artistlab-event-tickets-check-in' ) . '<input type="text" class="bfes-in" readonly value="' . esc_attr( BFES_Stripe::webhook_url() ) . '" onclick="this.select()"></label></p>'
			. '<p class="bfes-set-row__desc">' . esc_html__( 'In Stripe: Developers → Webhooks → Add endpoint, paste this address, choose payment_intent.succeeded, payment_intent.payment_failed and charge.refunded, then copy the signing secret (whsec_…) above. Once for test mode, once for live mode.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. self::row( 'Klarna', esc_html__( 'Pay later or in parts. Switch Klarna on in your Stripe dashboard first.', 'artistlab-event-tickets-check-in' ), self::toggle( 'bfes_stripe_klarna', 0, 'Klarna' ) ) . '</div></div>';
		// ArtistLab Event Tickets Pro adds PayPal here (its own card with keys and switches).
		$paypal = (string) apply_filters( 'bfes_settings_payment_methods', '<div class="bfes-pay is-soon"><div class="bfes-pay__head"><div><p class="bfes-pay__name">PayPal</p><p class="bfes-set-row__desc">' . esc_html__( 'PayPal, Pay Later and cards through PayPal come with ArtistLab Event Tickets Pro.', 'artistlab-event-tickets-check-in' ) . '</p></div><span class="bfes-stamp is-draft">Pro</span></div></div>' );
		$cur    = '<select name="bfes_currency" class="bfes-in bfes-in--auto">';
		foreach ( self::CURRENCIES as $code => $f ) {
			$cur .= '<option value="' . esc_attr( $code ) . '"' . selected( self::currency(), $code, false ) . '>' . esc_html( $code . ' (' . $f[0] . ')' ) . '</option>';
		}
		$cur .= '</select>';
		return self::section( 'methods', __( 'Payment methods', 'artistlab-event-tickets-check-in' ), __( 'Without a payment method only free tickets can be booked.', 'artistlab-event-tickets-check-in' ), $stripe . $paypal )
			. self::section( 'currency', __( 'Currency', 'artistlab-event-tickets-check-in' ), '', self::row( __( 'Currency for new ticket types', 'artistlab-event-tickets-check-in' ), esc_html( sprintf( /* translators: %s: example price. */ __( 'Shown like %s. Ticket types keep the currency they were made with.', 'artistlab-event-tickets-check-in' ), BFES_Ticket_Types::money( 123450, self::currency() ) ) ), $cur ) )
			. self::section( 'tax', __( 'VAT', 'artistlab-event-tickets-check-in' ), '', self::row( __( 'VAT included in the prices', 'artistlab-event-tickets-check-in' ), esc_html__( 'For example 19 (Germany, most tickets) or 7 (some cultural events). Shown as "incl. 19 % VAT" at checkout, on the order and in the email. 0 = not shown. Invoices with VAT: see the Invoices tab.', 'artistlab-event-tickets-check-in' ), '<input type="text" inputmode="decimal" class="bfes-in bfes-in--tiny" name="bfes_vat_rate" value="' . esc_attr( (string) get_option( 'bfes_vat_rate', '0' ) ) . '"> %' ) );
	}

	private static function tab_checkout() {
		$pages = static function ( $option, $none ) {
			return wp_dropdown_pages( array( 'name' => esc_attr( $option ), 'id' => esc_attr( $option ), 'selected' => (int) get_option( $option ), 'show_option_none' => esc_html( $none ), 'option_none_value' => 0, 'echo' => 0, 'class' => 'bfes-in bfes-in--auto' ) );
		};
		$form = self::row( __( 'Reservation time', 'artistlab-event-tickets-check-in' ), esc_html__( 'How long chosen tickets are held for a buyer while they check out (5–60 minutes).', 'artistlab-event-tickets-check-in' ), '<input type="number" min="5" max="60" class="bfes-in bfes-in--tiny" name="bfes_hold_minutes" value="' . (int) self::hold_minutes() . '"> ' . esc_html__( 'min', 'artistlab-event-tickets-check-in' ) )
			. self::row( __( 'Email typed twice', 'artistlab-event-tickets-check-in' ), esc_html__( 'Catches typos, so tickets reach the buyer.', 'artistlab-event-tickets-check-in' ), self::toggle( 'bfes_email_twice', 1, __( 'Email typed twice', 'artistlab-event-tickets-check-in' ) ) )
			. self::row( __( 'Phone number', 'artistlab-event-tickets-check-in' ), esc_html__( 'Ask for a phone number (optional for the buyer). Asked anyway, with a WhatsApp opt-in, while a WhatsApp automation for customers or guests is on.', 'artistlab-event-tickets-check-in' ), self::toggle( 'bfes_ask_phone', 0, __( 'Phone number', 'artistlab-event-tickets-check-in' ) ) )
			. self::row( __( 'Name on each ticket', 'artistlab-event-tickets-check-in' ), esc_html__( 'For several tickets, ask for each guest\'s name and (optional) email; guests with an email get their own ticket.', 'artistlab-event-tickets-check-in' ), self::toggle( 'bfes_guest_names', 1, __( 'Name on each ticket', 'artistlab-event-tickets-check-in' ) ) );
		$terms = self::row( __( 'Site terms page', 'artistlab-event-tickets-check-in' ), esc_html__( 'When set, buyers tick "I accept the terms" (the time is saved on the order).', 'artistlab-event-tickets-check-in' ), $pages( self::TERMS_PAGE, __( '— No checkbox —', 'artistlab-event-tickets-check-in' ) ) )
			. '<div class="bfes-set-row bfes-set-row--stack"><div class="bfes-set-row__text"><p class="bfes-set-row__title">' . esc_html__( 'Organiser\'s default terms', 'artistlab-event-tickets-check-in' ) . '</p><p class="bfes-set-row__desc">' . esc_html__( 'For events without terms of their own (set in the event editor). Buyers must accept them; each order keeps the exact text. Empty = none.', 'artistlab-event-tickets-check-in' ) . '</p></div><textarea name="bfes_default_terms" class="bfes-in" rows="8">' . esc_textarea( (string) get_option( 'bfes_default_terms', '' ) ) . '</textarea></div>';
		$p = self::row( __( 'Checkout page', 'artistlab-event-tickets-check-in' ), esc_html__( 'A page with [bfes_checkout]. Buyers also see their order there.', 'artistlab-event-tickets-check-in' ), $pages( self::CHECKOUT_PAGE, __( '— None —', 'artistlab-event-tickets-check-in' ) ) )
			. self::row( __( 'My tickets page', 'artistlab-event-tickets-check-in' ), esc_html__( 'A page with [bfes_my_tickets].', 'artistlab-event-tickets-check-in' ), $pages( self::MY_TICKETS_PAGE, __( '— None —', 'artistlab-event-tickets-check-in' ) ) );
		return self::section( 'form', __( 'Checkout form', 'artistlab-event-tickets-check-in' ), '', $form ) . self::section( 'terms', __( 'Terms and conditions', 'artistlab-event-tickets-check-in' ), '', $terms ) . self::section( 'pages', __( 'Pages', 'artistlab-event-tickets-check-in' ), '', $p );
	}

	private static function tab_emails() {
		$rows = self::row( __( 'From name', 'artistlab-event-tickets-check-in' ), '', '<input class="bfes-in" name="' . esc_attr( self::FROM_NAME ) . '" value="' . esc_attr( (string) get_option( self::FROM_NAME, '' ) ) . '" placeholder="' . esc_attr( get_bloginfo( 'name' ) ) . '">' )
			. self::row( __( 'From address', 'artistlab-event-tickets-check-in' ), esc_html__( 'An address of this website\'s domain that your mail service may send from. Empty: WordPress\'s default.', 'artistlab-event-tickets-check-in' ), '<input type="email" class="bfes-in" name="' . esc_attr( self::FROM_EMAIL ) . '" value="' . esc_attr( (string) get_option( self::FROM_EMAIL, '' ) ) . '">' )
			. self::row( __( 'Replies go to', 'artistlab-event-tickets-check-in' ), esc_html__( 'An event\'s own contact email (set in the editor) wins.', 'artistlab-event-tickets-check-in' ), '<input type="email" class="bfes-in" name="' . esc_attr( self::REPLY_TO ) . '" value="' . esc_attr( (string) get_option( self::REPLY_TO, '' ) ) . '" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '">' );
		$admin = self::row( __( 'Admin notifications go to', 'artistlab-event-tickets-check-in' ), esc_html__( 'One or more addresses, separated by commas: new bookings, refunds and the other "Admin" automations. Empty: the site\'s admin email.', 'artistlab-event-tickets-check-in' ), '<input class="bfes-in" name="bfes_admin_emails" value="' . esc_attr( (string) get_option( 'bfes_admin_emails', '' ) ) . '" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '">' )
			. self::row( __( 'What is sent when', 'artistlab-event-tickets-check-in' ), esc_html__( 'Ticket emails, reminders, admin notifications and WhatsApp messages are set up as automations.', 'artistlab-event-tickets-check-in' ), '<a class="bfes-btn-line" href="' . esc_url( BFES_Admin::url( 'bfes-automations' ) ) . '">' . esc_html__( 'Open Automations', 'artistlab-event-tickets-check-in' ) . '</a>' );
		return self::section( 'sender', __( 'Sender', 'artistlab-event-tickets-check-in' ), __( 'For ticket, refund and login emails.', 'artistlab-event-tickets-check-in' ), $rows )
			. self::section( 'admin-mail', __( 'Admin notifications', 'artistlab-event-tickets-check-in' ), '', $admin );
	}

	private static function tab_advanced() {
		$webp = BFES_Media::webp_supported();
		$mark = static function ( $ok, $good, $bad ) { return '<span class="bfes-pay__status ' . ( $ok ? 'is-ok' : 'is-off' ) . '">' . esc_html( $ok ? $good : $bad ) . '</span>'; };
		$media = self::row( __( 'Photos', 'artistlab-event-tickets-check-in' ), $mark( $webp, __( 'Made smaller automatically: WebP, quality 82, at most 2400 px (usually 70–90 % smaller).', 'artistlab-event-tickets-check-in' ), __( 'Made smaller automatically: JPEG, quality 82, at most 2400 px (this server cannot write WebP).', 'artistlab-event-tickets-check-in' ) ), '' )
			/* ArtistLab Event Tickets Pro replaces this row with the video settings (ffmpeg). */
			. (string) apply_filters( 'bfes_settings_video_rows', self::row( __( 'Videos', 'artistlab-event-tickets-check-in' ), esc_html__( 'Used as uploaded. For long or big videos, a YouTube or Vimeo link loads faster. ArtistLab Event Tickets Pro can make uploaded videos smaller when the server has ffmpeg.', 'artistlab-event-tickets-check-in' ), '' ) )
			. self::row( __( 'Keep original uploads', 'artistlab-event-tickets-check-in' ), esc_html( sprintf( /* translators: %s: size. */ __( 'Safer; switch off to save disk space. Largest upload this server accepts: %s.', 'artistlab-event-tickets-check-in' ), size_format( wp_max_upload_size() ) ) ), self::toggle( BFES_Media::KEEP_ORIGINALS, 1, __( 'Keep original uploads', 'artistlab-event-tickets-check-in' ) ) );
		$copy   = static function ( $v ) { return '<input type="text" class="bfes-in" readonly value="' . esc_attr( $v ) . '" onclick="this.select()">'; };
		$google = '<p class="bfes-set-row__desc">' . esc_html__( 'Optional "Continue with Google" on My tickets. In Google Cloud Console create an OAuth client of type "Web application" with these two addresses, then paste its client ID and secret.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. self::row( __( 'Authorized JavaScript origin', 'artistlab-event-tickets-check-in' ), '', $copy( untrailingslashit( home_url() ) ) )
			. self::row( __( 'Authorized redirect URI', 'artistlab-event-tickets-check-in' ), '', $copy( BFES_Google::redirect_uri() ) );
		if ( defined( 'BFES_GOOGLE_CLIENT_ID' ) || defined( 'BFES_GOOGLE_CLIENT_SECRET' ) ) {
			$google .= self::row( __( 'Google client', 'artistlab-event-tickets-check-in' ), esc_html__( 'Set in wp-config.php.', 'artistlab-event-tickets-check-in' ), '' );
		} else {
			$google .= self::row( __( 'Client ID', 'artistlab-event-tickets-check-in' ), '', '<input class="bfes-in" spellcheck="false" name="' . esc_attr( self::GOOGLE_ID ) . '" value="' . esc_attr( (string) get_option( self::GOOGLE_ID, '' ) ) . '" placeholder="1234567890-abc…">' )
				. self::row( __( 'Client secret', 'artistlab-event-tickets-check-in' ), '', self::secret( self::GOOGLE_SECRET, 'GOCSPX-…' ) );
		}
		$google .= self::row( __( 'Status', 'artistlab-event-tickets-check-in' ), $mark( BFES_Google::configured(), __( 'Google sign-in is on.', 'artistlab-event-tickets-check-in' ), __( 'Off: only the email login link is offered.', 'artistlab-event-tickets-check-in' ) ), '' );
		return self::section( 'media', __( 'Photos and videos', 'artistlab-event-tickets-check-in' ), __( 'Uploads from the event editor are made smaller without visible loss. Other media is not touched.', 'artistlab-event-tickets-check-in' ), $media )
			. self::section( 'google', __( 'Google sign-in', 'artistlab-event-tickets-check-in' ), '', $google )
			. self::section( 'helper', __( 'Support access', 'artistlab-event-tickets-check-in' ), '', BFES_Helper::settings_html() )
			. ( class_exists( 'BFES_Importer_Eventin' ) && BFES_Importer_Eventin::available() ? self::section( 'import', __( 'Import', 'artistlab-event-tickets-check-in' ), '', self::row( __( 'Eventin', 'artistlab-event-tickets-check-in' ), esc_html__( 'Eventin events were found on this site. Copy them with their tickets and buyers into ArtistLab Event Tickets.', 'artistlab-event-tickets-check-in' ), '<a class="bfes-btn-line" href="' . esc_url( BFES_Admin_Import::url() ) . '">' . esc_html__( 'Import from Eventin', 'artistlab-event-tickets-check-in' ) . '</a>' ) ) : '' );
	}

	/** Tabs (remembered in the address), show what you type in secret fields. */
	private static function script() {
		ob_start();
		?>
		(function () {
			var f = document.getElementById('bfes-settings-form'); if (!f) { return; }
			var tabs = f.querySelectorAll('[data-tab]'), panels = f.querySelectorAll('[data-panel]');
			function show(k) {
				var found = false;
				Array.prototype.forEach.call(panels, function (p) { var on = p.getAttribute('data-panel') === k; p.hidden = !on; found = found || on; });
				if (!found) { return show('event'); }
				Array.prototype.forEach.call(tabs, function (t) { t.setAttribute('aria-selected', t.getAttribute('data-tab') === k ? 'true' : 'false'); });
				try { history.replaceState(null, '', '#' + k); } catch (e) {}
				var ref = f.querySelector('input[name=_wp_http_referer]'); if (ref) { ref.value = ref.value.replace(/#.*$/, '') + '#' + k; }
			}
			Array.prototype.forEach.call(tabs, function (t) { t.addEventListener('click', function () { show(t.getAttribute('data-tab')); }); });
			var h = (location.hash || '#event').slice(1);
			if (h === 'bfes-payments') { h = 'payments'; }
			show(h.split('-')[0] === 'bfes' ? 'event' : h);
			f.addEventListener('change', function (e) {
				var c = e.target.closest('.bfes-pay__head .bfes-sw input'); if (c) { c.closest('.bfes-pay').classList.toggle('is-off', !c.checked); }
			});
			f.addEventListener('click', function (e) {
				var pick = e.target.closest('[data-pick-logo], [data-unpick-logo]');
				if (pick) {
					var box = pick.closest('[data-inv-logo]'), inp = box.querySelector('input'), img = box.querySelector('img'), rm = box.querySelector('[data-unpick-logo]');
					if (pick.hasAttribute('data-unpick-logo')) { inp.value = '0'; img.style.display = 'none'; rm.hidden = true; return; }
					if (!window.wp || !wp.media) { return; }
					var fr = wp.media({ library: { type: 'image' }, multiple: false });
					fr.on('select', function () { var a = fr.state().get('selection').first().toJSON(); inp.value = a.id; img.src = ((a.sizes && (a.sizes.thumbnail || a.sizes.full)) || a).url; img.style.display = ''; rm.hidden = false; });
					fr.open(); return;
				}
				var b = e.target.closest('[data-eye]'); if (!b) { return; }
				var i = b.parentNode.querySelector('input'); i.type = i.type === 'password' ? 'text' : 'password';
				b.firstElementChild.className = 'dashicons ' + (i.type === 'password' ? 'dashicons-visibility' : 'dashicons-hidden');
			});
		})();
		<?php
		bfes_inline_script( 'settings', (string) ob_get_clean() );
	}
}
