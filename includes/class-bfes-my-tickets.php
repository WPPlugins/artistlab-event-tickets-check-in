<?php
/**
 * "My tickets": [bfes_my_tickets] (the plugin makes a "My tickets" page with it). Buyers and guests see every ticket
 * bought with or for their email, each with a "Show ticket" button.
 *
 * No WordPress account is made and nobody is logged in to WordPress. A visitor shows that an email address is theirs
 * with a one-time link sent to it, or with "Continue with Google" (BFES_Google). This browser then gets a signed
 * cookie that opens this list, for that email, for 14 days, and nothing else ("Log out" removes it). People who are
 * logged in to WordPress anyway see the tickets of their account's email.
 *
 * One-time links work once, for 20 minutes, and open a "Log in" button rather than acting at once, so email scanners
 * that open links can't use them up. That button's form only works in the browser that showed it (the same random
 * value in a cookie and in the form), and every form here carries a nonce.
 *
 * The page holds nothing personal: the login box or the tickets load from admin-ajax.php, which is never cached, so
 * no page cache or CDN can show one person's tickets to someone else.
 *
 * Started as part of an earlier add-on by the same authors (Artist Lab), now reading this plugin's own orders and tickets.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_My_Tickets {

	const SHORTCODE   = 'bfes_my_tickets';
	const COOKIE      = 'bfes_my_tickets'; // Expiry, email, signature: opens this list and nothing else.
	const FORM_COOKIE = 'bfes_mt_form';    // Binds the "Log in" form to the browser that showed it.
	const NONCE       = 'bfes_my_tickets';
	const DAYS        = 14;
	const TOKEN_TTL   = 1200;  // 20 minutes.
	const EMAIL_LIMIT = 3;     // Login links per email per 15 minutes.
	const SITE_LIMIT  = 200;   // Login links per hour for the whole site.

	private static $scripted = false;

	public function register() {
		add_shortcode( self::SHORTCODE, array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'handle_request' ) );
		add_action( 'wp_ajax_bfes_mt_box', array( __CLASS__, 'ajax_box' ) );
		add_action( 'wp_ajax_nopriv_bfes_mt_box', array( __CLASS__, 'ajax_box' ) );
	}

	public static function page_url() {
		return BFES_Settings::my_tickets_url();
	}

	private static function is_tickets_page() {
		$post = is_singular() ? get_post() : null;
		if ( ! $post ) {
			return false;
		}
		return (int) get_option( BFES_Settings::MY_TICKETS_PAGE ) === $post->ID
			|| has_shortcode( $post->post_content, self::SHORTCODE )
			|| false !== strpos( (string) get_post_meta( $post->ID, '_elementor_data', true ), self::SHORTCODE );
	}

	/** The page's forms (send a link, use a link, log out), and no caching for the page. */
	public function handle_request() {
		if ( ! self::is_tickets_page() ) {
			return;
		}
		nocache_headers();
		do_action( 'litespeed_control_set_nocache', 'personal ticket page' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook: don't cache this page.
		header( 'Referrer-Policy: same-origin' );

		if ( ! isset( $_POST['_bfes_mt_nonce'] ) ) {
			return; // Not one of this page's forms.
		}
		$page = (string) get_permalink();
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_bfes_mt_nonce'] ) ), self::NONCE ) ) {
			self::redirect( add_query_arg( 'bfes_mt', 'stale', $page ) );
			return;
		}
		$action = isset( $_POST['bfes_mt_action'] ) ? sanitize_key( wp_unslash( $_POST['bfes_mt_action'] ) ) : '';
		if ( 'send' === $action ) {
			$email    = isset( $_POST['bfes_mt_email'] ) ? sanitize_email( wp_unslash( $_POST['bfes_mt_email'] ) ) : '';
			$redirect = isset( $_POST['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ), '' ) : '';
			self::redirect( add_query_arg( 'bfes_mt', self::send_link( $email, $page, $redirect ), $page ) );
		} elseif ( 'confirm' === $action ) {
			// Only in the browser that showed this form: the value in the form must match this browser's cookie.
			$form   = isset( $_POST['bfes_mt_form'] ) ? sanitize_key( wp_unslash( $_POST['bfes_mt_form'] ) ) : '';
			$cookie = isset( $_COOKIE[ self::FORM_COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::FORM_COOKIE ] ) ) : '';
			self::set_cookie( self::FORM_COOKIE, '', time() - HOUR_IN_SECONDS );
			if ( '' === $form || ! hash_equals( $cookie, $form ) ) {
				self::redirect( add_query_arg( 'bfes_mt', 'stale', $page ) );
				return;
			}
			$token = isset( $_POST['bfes_mt_token'] ) ? sanitize_text_field( wp_unslash( $_POST['bfes_mt_token'] ) ) : '';
			$to    = self::confirm_login( $token );
			self::redirect( $to ? $to : add_query_arg( 'bfes_mt', 'expired', $page ) );
		} elseif ( 'logout' === $action ) {
			self::end_session();
			self::redirect( $page );
		}
	}

	private static function redirect( $url ) {
		if ( apply_filters( 'bfes_my_tickets_exit_after_redirect', true ) ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/* ------------------------------------------------------------------ login links */

	/**
	 * Emails a login link when there are tickets for the address. Says the same either way, so the page doesn't tell
	 * strangers who has bought tickets.
	 *
	 * @return string sent, invalid or limited.
	 */
	public static function send_link( $email, $page, $redirect = '' ) {
		if ( ! is_email( $email ) ) {
			return 'invalid';
		}
		$email = strtolower( $email );
		$key   = 'bfes_mt_rl_' . md5( $email );
		$count = (int) get_transient( $key );
		$site  = (int) get_transient( 'bfes_mt_rl_site' );
		if ( $count >= self::EMAIL_LIMIT || $site >= self::SITE_LIMIT ) {
			return 'limited';
		}
		set_transient( $key, $count + 1, 15 * MINUTE_IN_SECONDS );
		set_transient( 'bfes_mt_rl_site', $site + 1, HOUR_IN_SECONDS );

		if ( ! BFES_Orders::tickets_for_email( $email ) ) {
			return 'sent'; // Nothing to show.
		}
		$token = wp_generate_password( 40, false );
		set_transient( 'bfes_mt_tok_' . hash( 'sha256', $token ), array( 'email' => $email, 'page' => $page, 'redirect' => $redirect ), self::TOKEN_TTL );

		$link = add_query_arg( 'bfes_login', rawurlencode( $token ), $page );
		$site = BFES_Settings::from_name();
		/* translators: %s: site name. */
		$subject = sprintf( __( 'Your login link for %s', 'artistlab-event-tickets-check-in' ), $site );
		/* translators: 1: login link, 2: site name. */
		$message = sprintf( __( "Hi,\n\nHere's your link to log in and see your tickets:\n\n%1\$s\n\nIt works once, within the next 20 minutes. If you didn't ask for it, you can ignore this email.\n\n%2\$s", 'artistlab-event-tickets-check-in' ), $link, $site );
		$headers = array( 'Reply-To: ' . BFES_Settings::reply_to() );
		if ( '' !== BFES_Settings::from_email() ) {
			$headers[] = 'From: ' . str_replace( array( '"', "\r", "\n", '<', '>' ), '', $site ) . ' <' . BFES_Settings::from_email() . '>';
		}
		wp_mail( $email, $subject, $message, $headers );
		return 'sent';
	}

	/**
	 * Uses a login link token (once) and opens My tickets for its email in this browser.
	 *
	 * @return string|false Where to go next, or false when the link is used up or expired.
	 */
	public static function confirm_login( $token ) {
		if ( ! is_string( $token ) || strlen( $token ) < 20 ) {
			return false;
		}
		$key  = 'bfes_mt_tok_' . hash( 'sha256', $token );
		$data = get_transient( $key );
		if ( ! is_array( $data ) || empty( $data['email'] ) || ! is_email( $data['email'] ) ) {
			return false;
		}
		delete_transient( $key ); // Works once.
		self::start_session( $data['email'] );
		foreach ( array( $data['redirect'] ?? '', $data['page'] ?? '' ) as $next ) {
			if ( $next ) {
				return $next;
			}
		}
		return self::page_url();
	}

	/* ------------------------------------------------------------------ the My tickets cookie */

	/**
	 * Opens My tickets for this (verified) email in this browser for 14 days. Not a WordPress login: the cookie is
	 * only read by this class, to choose whose tickets the list shows.
	 */
	public static function start_session( $email ) {
		$email   = strtolower( trim( (string) $email ) );
		$expires = time() + self::DAYS * DAY_IN_SECONDS;
		$body    = $expires . '.' . bin2hex( $email );
		self::set_cookie( self::COOKIE, $body . '.' . self::sign( $body ), $expires );
	}

	public static function end_session() {
		self::set_cookie( self::COOKIE, '', time() - DAY_IN_SECONDS );
	}

	/** The email this browser has shown to be its own (a valid, unexpired cookie), or ''. */
	public static function session_email() {
		$raw   = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		$parts = explode( '.', $raw );
		if ( 3 !== count( $parts ) || (int) $parts[0] < time() || '' === $parts[1] || ! ctype_xdigit( $parts[1] ) || 0 !== strlen( $parts[1] ) % 2 ) {
			return '';
		}
		if ( ! hash_equals( self::sign( $parts[0] . '.' . $parts[1] ), $parts[2] ) ) {
			return '';
		}
		$email = (string) hex2bin( $parts[1] );
		return is_email( $email ) ? $email : '';
	}

	private static function sign( $data ) {
		return hash_hmac( 'sha256', $data, wp_salt( 'auth' ) . '|' . self::COOKIE );
	}

	private static function set_cookie( $name, $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie( $name, $value, array(
			'expires'  => $expires,
			'path'     => '/',
			'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		) );
	}

	/* ------------------------------------------------------------------ tickets */

	/**
	 * Tickets grouped by event: upcoming events first (soonest first), then past ones (latest first).
	 *
	 * @return array { upcoming: array[], past: array[] }
	 */
	public static function grouped( $email ) {
		$events = array();
		$types  = array();
		foreach ( BFES_Orders::tickets_for_email( $email ) as $tk ) {
			$eid = (int) $tk->event_id;
			if ( ! isset( $events[ $eid ] ) ) {
				$ev             = BFES_Events::get( $eid );
				$when           = $ev ? BFES_Events::when( $ev ) : array( 'date' => '', 'time' => '' );
				$events[ $eid ] = array(
					'title'   => $ev ? $ev['title'] : __( 'Event', 'artistlab-event-tickets-check-in' ),
					'link'    => $ev && 'publish' === get_post_status( $eid ) ? $ev['url'] : '',
					'start'   => $ev && $ev['start'] ? $ev['start']->getTimestamp() : 0,
					'past'    => $ev ? $ev['past'] : false,
					'date'    => $when['date'],
					'time'    => $when['time'],
					'venue'   => $ev ? ( $ev['online'] ? __( 'Online', 'artistlab-event-tickets-check-in' ) : $ev['venue'] ) : '',
					'image'   => (string) get_the_post_thumbnail_url( $eid, 'medium_large' ),
					'tickets' => array(),
				);
			}
			if ( ! isset( $types[ $tk->ticket_type_id ] ) ) {
				$tt                            = BFES_Ticket_Types::get( (int) $tk->ticket_type_id );
				$types[ $tk->ticket_type_id ] = $tt ? $tt->name : '';
			}
			$events[ $eid ]['tickets'][] = array(
				'name' => $tk->holder_name,
				'type' => $types[ $tk->ticket_type_id ],
				'seat' => (string) ( $tk->seat ?? '' ),
				'code' => $tk->code,
				'used' => (bool) $tk->checked_in_at,
				'url'  => BFES_Orders::ticket_url( $tk ),
			);
		}
		$upcoming = array_filter( $events, static function ( $e ) { return ! $e['past']; } );
		$past     = array_diff_key( $events, $upcoming );
		uasort( $upcoming, static function ( $a, $b ) { return $a['start'] <=> $b['start']; } );
		uasort( $past, static function ( $a, $b ) { return $b['start'] <=> $a['start']; } );
		return array( 'upcoming' => array_values( $upcoming ), 'past' => array_values( $past ) );
	}

	/* ------------------------------------------------------------------ output */

	/** The shortcode: a placeholder that loads the box from admin-ajax.php, and the login form without JavaScript. */
	public function render() {
		wp_enqueue_style( 'bfes' );
		ob_start();
		echo '<div class="bfes-mt is-loading" data-bfes-mt="' . esc_url( add_query_arg( 'action', 'bfes_mt_box', admin_url( 'admin-ajax.php' ) ) ) . '" aria-live="polite">';
		echo '<p class="bfes-muted">' . esc_html__( 'Loading…', 'artistlab-event-tickets-check-in' ) . '</p><noscript>';
		self::render_login();
		echo '</noscript></div>';
		if ( ! self::$scripted ) {
			self::$scripted = true;
			$failed = esc_js( __( 'Sorry, this did not load. Please reload the page.', 'artistlab-event-tickets-check-in' ) );
			bfes_inline_script( 'my-tickets', '(function(){Array.prototype.forEach.call(document.querySelectorAll(".bfes-mt[data-bfes-mt]"),function(el){'
				. 'var q=new URLSearchParams(location.search),u=el.getAttribute("data-bfes-mt");["bfes_login","bfes_mt","redirect_to"].forEach(function(k){if(q.get(k)){u+="&"+k+"="+encodeURIComponent(q.get(k));}});'
				. 'fetch(u,{credentials:"same-origin",cache:"no-store"}).then(function(r){if(!r.ok){throw new Error(r.status);}return r.json();})'
				. '.then(function(d){el.innerHTML=d.html;el.classList.remove("is-loading");})'
				. '.catch(function(){el.innerHTML="<p class=\\"bfes-error\\">' . $failed . '</p>";el.classList.remove("is-loading");});});})();' );
		}
		return ob_get_clean();
	}

	public static function box_html() {
		ob_start();
		$email = self::session_email();
		$token = self::link_token();
		if ( is_user_logged_in() ) {
			self::render_tickets( wp_get_current_user()->user_email, true );
		} elseif ( '' !== $email ) {
			self::render_tickets( $email, false );
		} elseif ( '' !== $token ) {
			self::render_confirm( $token );
		} else {
			self::render_login();
		}
		return ob_get_clean();
	}

	/**
	 * The one-time token when the page was opened from the emailed link. Read-only: it only goes into the "Log in"
	 * form, which has its own nonce and only works in this browser.
	 */
	private static function link_token() {
		return isset( $_GET['bfes_login'] ) ? sanitize_text_field( wp_unslash( $_GET['bfes_login'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, see above.
	}

	/** admin-ajax.php?action=bfes_mt_box: never cached. */
	public static function ajax_box() {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
		}
		wp_send_json( array( 'html' => self::box_html() ) );
	}

	private static function here() {
		$url = self::page_url();
		return $url ? $url : (string) get_permalink();
	}

	private static function notice() {
		$messages = array(
			'sent'          => __( 'Check your inbox: if we have tickets for that email, a login link is on its way. It works once, within 20 minutes.', 'artistlab-event-tickets-check-in' ),
			'invalid'       => __( 'Please enter a valid email address.', 'artistlab-event-tickets-check-in' ),
			'limited'       => __( 'We\'ve sent a few links already. Please check your inbox (and spam folder), or try again in 15 minutes.', 'artistlab-event-tickets-check-in' ),
			'expired'       => __( 'That login link has been used or has expired. Ask for a new one below.', 'artistlab-event-tickets-check-in' ),
			'stale'         => __( 'That didn\'t work this time. Please try again (with a login link: open it from the email again).', 'artistlab-event-tickets-check-in' ),
			'google_cancel' => __( 'Google sign-in was cancelled.', 'artistlab-event-tickets-check-in' ),
			'google_state'  => __( 'That sign-in took too long or was opened in another window. Please try again.', 'artistlab-event-tickets-check-in' ),
			'google_error'  => __( 'Google sign-in did not work this time. Please try again, or use the email link below.', 'artistlab-event-tickets-check-in' ),
			'google_off'    => __( 'Google sign-in is not available right now. Please use the email link below.', 'artistlab-event-tickets-check-in' ),
		);
		$status = isset( $_GET['bfes_mt'] ) ? sanitize_key( wp_unslash( $_GET['bfes_mt'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which of the messages above to show.
		if ( isset( $messages[ $status ] ) ) {
			printf( '<p class="bfes-mt__notice bfes-mt__notice--%s" role="status">%s</p>', esc_attr( $status ), esc_html( $messages[ $status ] ) );
		}
	}

	private static function render_login() {
		$redirect = isset( $_GET['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ), '' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: where to go after logging in, checked by wp_validate_redirect().
		?>
		<div class="bfes-mt__card bfes-mt__login">
			<h2 class="bfes-mt__title"><?php esc_html_e( 'Your tickets', 'artistlab-event-tickets-check-in' ); ?></h2>
			<p><?php esc_html_e( 'Use the email you bought your tickets with, or the one your tickets were sent to. No password needed.', 'artistlab-event-tickets-check-in' ); ?></p>
			<?php self::notice(); ?>
			<?php if ( BFES_Google::configured() ) : ?>
				<a class="bfes-mt__google" href="<?php echo esc_url( BFES_Google::start_url( $redirect ) ); ?>" rel="nofollow"><?php echo self::google_logo(); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed SVG. ?><span><?php esc_html_e( 'Continue with Google', 'artistlab-event-tickets-check-in' ); ?></span></a>
				<p class="bfes-mt__or"><span><?php esc_html_e( 'or get a login link by email', 'artistlab-event-tickets-check-in' ); ?></span></p>
			<?php endif; ?>
			<form method="post" class="bfes-mt__form" action="<?php echo esc_url( self::here() ); ?>">
				<?php wp_nonce_field( self::NONCE, '_bfes_mt_nonce', false ); ?>
				<input type="hidden" name="bfes_mt_action" value="send">
				<?php if ( $redirect ) : ?>
					<input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirect ); ?>">
				<?php endif; ?>
				<label for="bfes-mt-email" class="bfes-mt__label"><?php esc_html_e( 'Email', 'artistlab-event-tickets-check-in' ); ?></label>
				<input id="bfes-mt-email" class="bfes-mt__input" type="email" name="bfes_mt_email" autocomplete="email" required>
				<button type="submit" class="bfes-btn"><?php esc_html_e( 'Email me a login link', 'artistlab-event-tickets-check-in' ); ?></button>
			</form>
		</div>
		<?php
	}

	private static function render_confirm( $token ) {
		$form = bin2hex( random_bytes( 16 ) );
		self::set_cookie( self::FORM_COOKIE, $form, time() + self::TOKEN_TTL );
		?>
		<div class="bfes-mt__card bfes-mt__login">
			<h2 class="bfes-mt__title"><?php esc_html_e( 'Log in to see your tickets', 'artistlab-event-tickets-check-in' ); ?></h2>
			<?php self::notice(); ?>
			<form method="post" class="bfes-mt__form" action="<?php echo esc_url( self::here() ); ?>">
				<?php wp_nonce_field( self::NONCE, '_bfes_mt_nonce', false ); ?>
				<input type="hidden" name="bfes_mt_action" value="confirm">
				<input type="hidden" name="bfes_mt_token" value="<?php echo esc_attr( $token ); ?>">
				<input type="hidden" name="bfes_mt_form" value="<?php echo esc_attr( $form ); ?>">
				<button type="submit" class="bfes-btn"><?php esc_html_e( 'Log in', 'artistlab-event-tickets-check-in' ); ?></button>
			</form>
		</div>
		<?php
	}

	/**
	 * @param string $email      Whose tickets.
	 * @param bool   $wp_account True when the visitor is logged in to WordPress (then "Log out" is WordPress's own).
	 */
	private static function render_tickets( $email, $wp_account ) {
		$groups = self::grouped( $email );
		?>
		<div class="bfes-mt__head">
			<h2 class="bfes-mt__title"><?php esc_html_e( 'Your tickets', 'artistlab-event-tickets-check-in' ); ?></h2>
			<div class="bfes-mt__who"><span><?php echo esc_html( $email ); ?></span> ·
				<?php if ( $wp_account ) : ?>
					<a href="<?php echo esc_url( wp_logout_url( self::here() ) ); ?>"><?php esc_html_e( 'Log out', 'artistlab-event-tickets-check-in' ); ?></a>
				<?php else : ?>
					<form method="post" class="bfes-mt__out" action="<?php echo esc_url( self::here() ); ?>">
						<?php wp_nonce_field( self::NONCE, '_bfes_mt_nonce', false ); ?>
						<input type="hidden" name="bfes_mt_action" value="logout">
						<button type="submit" class="bfes-mt__outbtn"><?php esc_html_e( 'Log out', 'artistlab-event-tickets-check-in' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
		if ( ! $groups['upcoming'] && ! $groups['past'] ) {
			echo '<div class="bfes-mt__card"><p>' . esc_html__( 'No tickets for this email yet. Bought them with another email? Log out and use that one.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
			return;
		}
		foreach ( $groups['upcoming'] as $event ) {
			self::render_event( $event );
		}
		if ( $groups['past'] ) {
			/* translators: %d: number of past events. */
			echo '<details class="bfes-mt__past"><summary>' . esc_html( sprintf( _n( 'Past event (%d)', 'Past events (%d)', count( $groups['past'] ), 'artistlab-event-tickets-check-in' ), count( $groups['past'] ) ) ) . '</summary>';
			foreach ( $groups['past'] as $event ) {
				self::render_event( $event );
			}
			echo '</details>';
		}
	}

	/** Google's standard "G" mark, as its sign-in button guidelines ask. */
	private static function google_logo() {
		return '<svg class="bfes-mt__g" viewBox="0 0 48 48" aria-hidden="true" focusable="false">'
			. '<path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>'
			. '<path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>'
			. '<path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>'
			. '<path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>'
			. '</svg>';
	}

	private static function render_event( array $e ) {
		?>
		<article class="bfes-mt-event">
			<?php if ( $e['image'] ) : ?>
				<img class="bfes-mt-event__img" src="<?php echo esc_url( $e['image'] ); ?>" alt="" loading="lazy">
			<?php endif; ?>
			<div class="bfes-mt-event__body">
				<h3 class="bfes-mt-event__title"><?php echo $e['link'] ? '<a href="' . esc_url( $e['link'] ) . '">' . esc_html( $e['title'] ) . '</a>' : esc_html( $e['title'] ); ?></h3>
				<p class="bfes-muted"><?php echo esc_html( implode( ' · ', array_filter( array( $e['date'], $e['time'], $e['venue'] ) ) ) ); ?></p>
				<ul class="bfes-mt-tickets">
					<?php foreach ( $e['tickets'] as $t ) : ?>
						<li class="bfes-mt-ticket">
							<div>
								<strong><?php echo esc_html( $t['name'] ); ?></strong>
								<span><?php echo esc_html( $t['type'] . ' · ' . $t['code'] ); ?></span>
								<?php if ( '' !== $t['seat'] ) : ?>
									<b class="bfes-co__seat"><?php echo esc_html( $t['seat'] ); ?></b>
								<?php endif; ?>
								<?php if ( $t['used'] ) : ?>
									<small><?php esc_html_e( 'Checked in', 'artistlab-event-tickets-check-in' ); ?></small>
								<?php endif; ?>
							</div>
							<a class="bfes-btn" href="<?php echo esc_url( $t['url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Show ticket', 'artistlab-event-tickets-check-in' ); ?></a>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</article>
		<?php
	}
}
