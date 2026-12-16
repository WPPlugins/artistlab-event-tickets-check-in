<?php
/**
 * "Continue with Google" on the My tickets page: Google's standard sign-in for websites (OAuth 2.0 with PKCE and
 * OpenID Connect), run from the server. The button is a plain link, so no Google script loads on the site and
 * nothing reaches Google until someone clicks it. Google tells us the person's name and verified email address.
 *
 *   ?bfes_google=start   starts the sign-in (redirects to Google)
 *   ?bfes_google=return  where Google sends people back (the "Authorized redirect URI")
 *
 * A sign-in opens My tickets for that address in this browser, like a login link does (BFES_My_Tickets: no
 * WordPress account is made and nobody is logged in to WordPress). Off until a client ID and secret are saved under
 * Event Tickets → Settings.
 *
 * Started as part of an earlier add-on by the same authors (Artist Lab).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Google {

	const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	const COOKIE     = 'bfes_g_state';
	const TTL        = 900;

	public function register() {
		add_action( 'init', array( __CLASS__, 'route' ), 5 );
	}

	public static function client_id() {
		return BFES_Settings::google_id();
	}

	public static function secret() {
		return BFES_Settings::google_secret();
	}

	public static function configured() {
		return '' !== self::client_id() && '' !== self::secret();
	}

	public static function redirect_uri() {
		return add_query_arg( 'bfes_google', 'return', home_url( '/' ) );
	}

	/** Link for the button; $redirect is where to go afterwards (for example back to the checkout). */
	public static function start_url( $redirect = '' ) {
		$args = array( 'bfes_google' => 'start' );
		if ( $redirect ) {
			$args['redirect_to'] = rawurlencode( $redirect );
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	public static function route() {
		$step = isset( $_GET['bfes_google'] ) ? sanitize_key( wp_unslash( $_GET['bfes_google'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which step of the sign-in this is.
		if ( 'start' !== $step && 'return' !== $step ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page caches read.
		}
		do_action( 'litespeed_control_set_nocache', 'google sign-in' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook: don't cache this page.
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
		}
		if ( 'start' === $step ) {
			self::start();
		} else {
			self::finish();
		}
		exit;
	}

	private static function start() {
		if ( ! self::configured() ) {
			self::back_with( 'google_off' );
		}
		$redirect = isset( $_GET['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ), '' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: where to go afterwards, checked by wp_validate_redirect().
		$state    = bin2hex( random_bytes( 16 ) );
		$verifier = self::b64url( random_bytes( 48 ) );
		$nonce    = bin2hex( random_bytes( 16 ) );
		set_transient( 'bfes_g_' . $state, array( 'v' => $verifier, 'n' => $nonce, 'r' => $redirect ), self::TTL );
		self::cookie( $state, time() + self::TTL );

		$url = add_query_arg( array_map( 'rawurlencode', array(
			'client_id'             => self::client_id(),
			'redirect_uri'          => self::redirect_uri(),
			'response_type'         => 'code',
			'scope'                 => 'openid email profile',
			'state'                 => $state,
			'nonce'                 => $nonce,
			'code_challenge'        => self::b64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
			'prompt'                => 'select_account',
		) ), apply_filters( 'bfes_google_auth_url', self::AUTH_URL ) );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- Google's sign-in page.
		exit;
	}

	private static function finish() {
		$state  = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Google's OAuth return: the one-time state stored for this browser (cookie) is the check, below.
		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		self::cookie( '', time() - 3600 );
		// The state must be the one this browser was given, and it works once.
		$saved = ( '' !== $state && '' !== $cookie && hash_equals( $cookie, $state ) ) ? get_transient( 'bfes_g_' . $state ) : false;
		if ( '' !== $state ) {
			delete_transient( 'bfes_g_' . $state );
		}
		if ( ! is_array( $saved ) ) {
			self::back_with( 'google_state' );
		}
		if ( isset( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Google's OAuth return, after the state check above.
			self::back_with( 'google_cancel', $saved['r'] );
		}
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Google's OAuth return, after the state check above.
		if ( '' === $code ) {
			self::back_with( 'google_error', $saved['r'] );
		}

		$response = wp_remote_post( apply_filters( 'bfes_google_token_url', self::TOKEN_URL ), array(
			'timeout' => 15,
			'body'    => array(
				'code'          => $code,
				'client_id'     => self::client_id(),
				'client_secret' => self::secret(),
				'redirect_uri'  => self::redirect_uri(),
				'grant_type'    => 'authorization_code',
				'code_verifier' => $saved['v'],
			),
		) );
		$body   = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		$claims = ( is_array( $body ) && 200 === (int) wp_remote_retrieve_response_code( $response ) )
			? self::claims( isset( $body['id_token'] ) ? (string) $body['id_token'] : '', $saved['n'] )
			: new WP_Error( 'bfes_google', 'token exchange failed' );
		if ( is_wp_error( $claims ) ) {
			self::back_with( 'google_error', $saved['r'] );
		}

		BFES_My_Tickets::start_session( $claims['email'] ); // Google has verified this address.
		$next = $saved['r'] ? $saved['r'] : BFES_My_Tickets::page_url();
		wp_safe_redirect( $next ? $next : home_url( '/' ) );
		exit;
	}

	/**
	 * Reads Google's ID token. It comes straight from Google's token endpoint over HTTPS in exchange for our client
	 * secret, so (as Google's OpenID Connect guide says) its signature needs no separate check; the claims still do.
	 *
	 * @return array|WP_Error { email, name }
	 */
	public static function claims( $jwt, $nonce ) {
		$parts = explode( '.', (string) $jwt );
		$data  = 3 === count( $parts ) ? json_decode( (string) self::b64url_decode( $parts[1] ), true ) : null;
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'bfes_google', 'unreadable token' );
		}
		$aud      = isset( $data['aud'] ) ? (array) $data['aud'] : array();
		$verified = isset( $data['email_verified'] ) && ( true === $data['email_verified'] || 'true' === $data['email_verified'] );
		$ok       = isset( $data['iss'] ) && in_array( $data['iss'], array( 'accounts.google.com', 'https://accounts.google.com' ), true )
			&& in_array( self::client_id(), $aud, true )
			&& isset( $data['exp'] ) && (int) $data['exp'] > time() - 300
			&& isset( $data['nonce'] ) && is_string( $data['nonce'] ) && hash_equals( (string) $nonce, $data['nonce'] )
			&& $verified && ! empty( $data['email'] ) && is_email( $data['email'] );
		if ( ! $ok ) {
			return new WP_Error( 'bfes_google', 'token rejected' );
		}
		return array(
			'email' => strtolower( trim( $data['email'] ) ),
			'name'  => isset( $data['name'] ) ? trim( wp_strip_all_tags( (string) $data['name'] ) ) : '',
		);
	}

	private static function back_with( $message, $redirect = '' ) {
		$page = BFES_My_Tickets::page_url();
		$url  = $page ? add_query_arg( 'bfes_mt', $message, $page ) : home_url( '/' );
		if ( $page && $redirect ) {
			$url = add_query_arg( 'redirect_to', rawurlencode( $redirect ), $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	private static function cookie( $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie( self::COOKIE, $value, array( 'expires' => $expires, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
	}

	public static function b64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public static function b64url_decode( $text ) {
		$text = strtr( (string) $text, '-_', '+/' );
		return base64_decode( $text . str_repeat( '=', ( 4 - strlen( $text ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}
}
