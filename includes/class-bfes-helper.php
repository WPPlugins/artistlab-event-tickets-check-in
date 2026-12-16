<?php
/**
 * Sample content and "support access".
 *
 * Sample event: a complete published event (photo, programme, paid and free tickets, a speaker and an organiser)
 * to try templates, checkout, coupons and widgets. Everything it makes is marked and can be removed in one go.
 *
 * Support access: a key the site owner creates (Settings → Advanced) and gives to their developer or support. It
 * only opens the few routes under /bfes/v1/helper/ (sample events, the design, the cookie banner, widgets, a test
 * coupon, a status summary). It is not a login: no one is logged in or acts as a WordPress user (what the routes
 * make is credited to the person who created the key), it cannot see orders, customers or users, and it cannot
 * change anything else. The key is sent in the X-Bfes-Helper-Key header, kept only as a hash, and ends after 7 days.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Helper {

	const OPTION = 'bfes_helper';
	const HEADER = 'HTTP_X_BFES_HELPER_KEY';
	const DAYS   = 7;
	const SAMPLE = '_bfes_sample';

	/** The person who created the support key, while a support request runs (the author of what it makes). */
	private static $key_owner = 0;

	public function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_bfes_helper_key', array( __CLASS__, 'admin_create' ) );
		add_action( 'admin_post_bfes_helper_off', array( __CLASS__, 'admin_off' ) );
		add_action( 'admin_post_bfes_sample_event', array( __CLASS__, 'admin_sample' ) );
		add_action( 'admin_post_bfes_sample_remove', array( __CLASS__, 'admin_sample_remove' ) );
	}

	/* ------------------------------------------------------------------ key */

	private static function hash( $key ) {
		return hash_hmac( 'sha256', (string) $key, wp_salt( 'auth' ) );
	}

	public static function state() {
		$s = get_option( self::OPTION, array() );
		if ( ! is_array( $s ) || empty( $s['hash'] ) ) {
			return null;
		}
		if ( (int) $s['expires'] < time() ) {
			return null;
		}
		return $s;
	}

	/** A new key (replaces any old one). Returns the key: it is never stored and cannot be shown again. */
	public static function create_key( $user_id ) {
		$key = 'bfes_' . wp_generate_password( 40, false, false );
		update_option( self::OPTION, array( 'hash' => self::hash( $key ), 'user' => (int) $user_id, 'created' => time(), 'expires' => time() + self::DAYS * DAY_IN_SECONDS, 'used' => 0 ), false );
		return $key;
	}

	public static function revoke() {
		delete_option( self::OPTION );
	}

	private static function client() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return 'bfes_helper_fail_' . substr( md5( $ip . wp_salt( 'nonce' ) ), 0, 16 );
	}

	/** Permission check for the helper routes. */
	public static function allowed() {
		$fails = (int) get_transient( self::client() );
		if ( $fails >= 20 ) {
			return new WP_Error( 'bfes_helper_slow', 'Too many wrong keys. Try again in a few minutes.', array( 'status' => 429 ) );
		}
		$given = isset( $_SERVER[ self::HEADER ] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER[ self::HEADER ] ) ) ) : '';
		$s     = self::state();
		if ( '' === $given || ! $s || ! hash_equals( $s['hash'], self::hash( $given ) ) ) {
			static $counted = false; // WordPress may ask twice in one request (for the Allow header): count once.
			if ( '' !== $given && ! $counted ) {
				$counted = true;
				set_transient( self::client(), $fails + 1, 10 * MINUTE_IN_SECONDS );
			}
			return new WP_Error( 'bfes_helper_key', 'Support access is off, has ended, or the key is wrong.', array( 'status' => 401 ) );
		}
		$user = get_userdata( (int) $s['user'] );
		if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
			return new WP_Error( 'bfes_helper_key', 'The person who created this key can no longer manage the site.', array( 'status' => 401 ) );
		}
		self::$key_owner = (int) $user->ID; // Only credited as the author of what the routes make; nobody is logged in.
		if ( time() - (int) $s['used'] > 60 ) {
			$s['used'] = time();
			update_option( self::OPTION, $s, false );
		}
		return true;
	}

	/* ------------------------------------------------------------------ routes */

	public static function routes() {
		$ns   = 'bfes/v1';
		$perm = array( __CLASS__, 'allowed' );
		register_rest_route( $ns, '/helper/ping', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => static function () {
				nocache_headers();
				$given = isset( $_SERVER[ self::HEADER ] ) && '' !== trim( sanitize_text_field( wp_unslash( $_SERVER[ self::HEADER ] ) ) );
				return array( 'header_received' => $given, 'access_on' => null !== self::state(), 'version' => BFES_VERSION );
			},
		) );
		register_rest_route( $ns, '/helper/status', array( 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => array( __CLASS__, 'status' ) ) );
		register_rest_route( $ns, '/helper/sample-event', array( 'methods' => 'POST', 'permission_callback' => $perm, 'callback' => static function ( WP_REST_Request $r ) {
			$id = self::sample_event( (array) $r->get_json_params() );
			return is_wp_error( $id ) ? $id : array( 'id' => $id, 'url' => get_permalink( $id ), 'tickets' => array_map( array( 'BFES_Ticket_Types', 'to_public' ), BFES_Ticket_Types::for_event( $id ) ) );
		} ) );
		register_rest_route( $ns, '/helper/remove-samples', array( 'methods' => 'POST', 'permission_callback' => $perm, 'callback' => static function () {
			return self::remove_samples();
		} ) );
		register_rest_route( $ns, '/helper/design', array( 'methods' => 'POST', 'permission_callback' => $perm, 'callback' => static function ( WP_REST_Request $r ) {
			$tpl   = sanitize_key( (string) $r['template'] );
			$event = (int) $r['event'];
			if ( '' !== $tpl && ! BFES_Templates::get( $tpl ) ) { // A preset name: use the saved copy, or save one.
				if ( ! isset( BFES_Templates::presets()[ $tpl ] ) ) {
					return new WP_Error( 'bfes_helper_tpl', 'Unknown design.', array( 'status' => 400 ) );
				}
				$found = '';
				foreach ( BFES_Templates::all() as $t ) {
					if ( ( $t['preset'] ?? '' ) === $tpl && 'classic' !== $t['id'] ) {
						$found = $t['id'];
						break;
					}
				}
				$tpl = '' !== $found ? $found : BFES_Templates::save( BFES_Templates::from_preset( $tpl ) );
			}
			if ( $event ) {
				if ( BFES_Events::TYPE !== get_post_type( $event ) ) {
					return new WP_Error( 'bfes_helper_event', 'Not an event.', array( 'status' => 400 ) );
				}
				update_post_meta( $event, BFES_Templates::META, $tpl );
			} else {
				update_option( BFES_Templates::DEFAULT, $tpl );
			}
			return array( 'template' => $tpl, 'event' => $event, 'default' => BFES_Templates::default_id() );
		} ) );
		do_action( 'bfes_helper_routes', $ns, $perm ); // ArtistLab Event Tickets Pro: cookie banner, widgets, coupons.
	}

	public static function status() {
		$events = array();
		foreach ( get_posts( array( 'post_type' => BFES_Events::TYPE, 'post_status' => array( 'publish', 'draft', 'future', 'pending' ), 'numberposts' => 30, 'orderby' => 'date', 'order' => 'DESC' ) ) as $p ) {
			$e        = BFES_Events::get( $p->ID );
			$events[] = array(
				'id'       => $p->ID,
				'title'    => $e['title'],
				'status'   => $p->post_status,
				'url'      => get_permalink( $p ),
				'start'    => $e['start'] ? $e['start']->format( DATE_ATOM ) : null,
				'template' => (string) get_post_meta( $p->ID, BFES_Templates::META, true ),
				'tickets'  => count( BFES_Ticket_Types::for_event( $p->ID ) ),
				'sample'   => (bool) get_post_meta( $p->ID, self::SAMPLE, true ),
			);
		}
		$s = self::state();
		return (array) apply_filters( 'bfes_helper_status', array(
			'version'    => BFES_VERSION,
			'wp'         => get_bloginfo( 'version' ),
			'php'        => PHP_VERSION,
			'timezone'   => wp_timezone_string(),
			'currency'   => BFES_Settings::currency(),
			'pages'      => array( 'checkout' => BFES_Settings::checkout_url(), 'my_tickets' => BFES_Settings::my_tickets_url(), 'terms' => BFES_Settings::terms_url() ),
			'payments'   => array( 'stripe_ready' => class_exists( 'BFES_Stripe' ) && BFES_Stripe::ready(), 'mode' => (string) get_option( 'bfes_stripe_mode', 'test' ) ),
			'events'     => $events,
			'templates'  => array_values( array_map( static function ( $t ) { return array( 'id' => $t['id'], 'name' => $t['name'] ); }, BFES_Templates::all() ) ),
			'default_template' => BFES_Templates::default_id(),
			'pro'        => defined( 'BFES_PRO_VERSION' ) ? BFES_PRO_VERSION : null,
			'consent_on' => class_exists( 'BFES_Consent' ) && BFES_Consent::enabled(),
			'engage'     => class_exists( 'BFES_Engage' ) ? array( 'video' => (bool) BFES_Engage::get()['video']['on'], 'contact' => (bool) BFES_Engage::get()['contact']['on'] ) : null,
			'tracking'   => array( 'meta_pixel' => '' !== (string) get_option( 'bfes_meta_pixel', '' ), 'google' => '' !== (string) get_option( 'bfes_gtag_ids', '' ) ),
			'access_ends' => $s ? gmdate( DATE_ATOM, (int) $s['expires'] ) : null,
		) );
	}

	/* ------------------------------------------------------------------ sample event */

	/** A generated photo in the plugin's colours (no download needed). Returns an attachment id or 0. */
	private static function sample_image( $name, $variant = 0 ) {
		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagejpeg' ) ) {
			return 0;
		}
		$w   = 1600;
		$h   = 900;
		$img = imagecreatetruecolor( $w, $h );
		$top = array( array( 27, 18, 20 ), array( 44, 24, 48 ), array( 20, 32, 40 ) )[ $variant % 3 ];
		$bot = array( array( 92, 42, 46 ), array( 120, 60, 90 ), array( 40, 90, 96 ) )[ $variant % 3 ];
		for ( $y = 0; $y < $h; $y++ ) {
			$t = $y / $h;
			$c = imagecolorallocate( $img, (int) ( $top[0] + ( $bot[0] - $top[0] ) * $t ), (int) ( $top[1] + ( $bot[1] - $top[1] ) * $t ), (int) ( $top[2] + ( $bot[2] - $top[2] ) * $t ) );
			imageline( $img, 0, $y, $w, $y, $c );
		}
		mt_srand( 7 + $variant ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		for ( $i = 0; $i < 26; $i++ ) { // Soft "stage lights".
			$r = mt_rand( 60, 260 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$g = imagecolorallocatealpha( $img, 200, 164, 106, mt_rand( 96, 120 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			imagefilledellipse( $img, mt_rand( 0, $w ), mt_rand( 0, (int) ( $h * .8 ) ), $r, $r, $g ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$gold = imagecolorallocate( $img, 200, 164, 106 );
		for ( $x = 0; $x < $w; $x += 26 ) { // A ticket's perforation.
			imagefilledrectangle( $img, $x, (int) ( $h * .78 ), $x + 14, (int) ( $h * .78 ) + 3, $gold );
		}
		imagesetthickness( $img, 3 );
		imageellipse( $img, (int) ( $w * .78 ), (int) ( $h * .36 ), 380, 380, $gold );
		ob_start();
		imagejpeg( $img, null, 84 );
		$bytes = ob_get_clean();
		imagedestroy( $img );
		$up = wp_upload_bits( sanitize_file_name( $name . '.jpg' ), null, $bytes );
		if ( ! empty( $up['error'] ) ) {
			return 0;
		}
		$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => $name, 'post_status' => 'inherit', 'post_author' => self::author() ), $up['file'] );
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $up['file'] ) );
		update_post_meta( $id, self::SAMPLE, 1 );
		return (int) $id;
	}

	private static function sample_person( $name, array $data ) {
		$id = BFES_People::save( array_merge( array( 'name' => $name, 'status' => 'publish' ), $data ) );
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		// Sample content is only made by an administrator or with their support key: online straight away, theirs.
		wp_update_post( array( 'ID' => (int) $id, 'post_status' => 'publish', 'post_author' => self::author() ) );
		update_post_meta( $id, self::SAMPLE, 1 );
		return (int) $id;
	}

	/** Who sample content belongs to: the logged-in administrator, or the creator of the support key in use. */
	private static function author() {
		return self::$key_owner ? self::$key_owner : get_current_user_id();
	}

	/** The person who created the support key, during a support request (0 otherwise). For add-ons' helper routes. */
	public static function key_owner() {
		return self::$key_owner;
	}

	/**
	 * @param array $a { title, days (from today), paid (euro), images (bool) }
	 * @return int|WP_Error
	 */
	public static function sample_event( array $a = array() ) {
		$tz    = wp_timezone();
		$days  = max( 1, min( 365, (int) ( $a['days'] ?? 21 ) ) );
		$start = ( new DateTimeImmutable( 'now', $tz ) )->setTime( 20, 0 )->modify( '+' . $days . ' days' );
		$end   = $start->modify( '+6 hours' );
		$title = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		$title = '' !== $title ? $title : __( 'Sample: Rooftop Summer Night', 'artistlab-event-tickets-check-in' );
		$text  = '<p>' . esc_html__( 'This is a sample event made by ArtistLab Event Tickets, so you can see a full event page: photo, details, programme, tickets, speakers and organiser. Change anything, or remove all sample content with one click on the dashboard.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<p>' . esc_html__( 'A warm night above the city: live DJs, a terrace bar and the best view in town. Doors open at 8 pm, the last song plays at 2 am.', 'artistlab-event-tickets-check-in' ) . '</p>';
		$id = wp_insert_post( array( 'post_type' => BFES_Events::TYPE, 'post_status' => 'publish', 'post_author' => self::author(), 'post_title' => $title, 'post_content' => $text, 'post_excerpt' => __( 'Live DJs, a terrace bar and the best view in town.', 'artistlab-event-tickets-check-in' ) ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$meta = array(
			'_bfes_start'     => $start->getTimestamp(),
			'_bfes_end'       => $end->getTimestamp(),
			'_bfes_tz'        => $tz->getName(),
			'_bfes_mode'      => 'venue',
			'_bfes_venue'     => __( 'Sample Rooftop', 'artistlab-event-tickets-check-in' ),
			'_bfes_address'   => 'Musterstraße 1',
			'_bfes_city'      => 'Berlin',
			'_bfes_programme' => wp_json_encode( array(
				array( 'time' => '20:00', 'title' => __( 'Doors open', 'artistlab-event-tickets-check-in' ), 'who' => '', 'note' => __( 'Welcome drink on the terrace', 'artistlab-event-tickets-check-in' ) ),
				array( 'time' => '21:00', 'title' => __( 'Sunset set', 'artistlab-event-tickets-check-in' ), 'who' => 'DJ Sample', 'note' => '' ),
				array( 'time' => '23:00', 'title' => __( 'Headliner', 'artistlab-event-tickets-check-in' ), 'who' => 'DJ Sample', 'note' => '' ),
			) ),
			self::SAMPLE      => 1,
		);
		foreach ( $meta as $k => $v ) {
			update_post_meta( $id, $k, $v );
		}
		if ( ! isset( $a['images'] ) || $a['images'] ) {
			$photo = self::sample_image( 'sample-event-cover', 0 );
			if ( $photo ) {
				set_post_thumbnail( $id, $photo );
			}
			$gallery = array_filter( array( self::sample_image( 'sample-event-photo-1', 1 ), self::sample_image( 'sample-event-photo-2', 2 ) ) );
			if ( $gallery ) {
				update_post_meta( $id, '_bfes_gallery', implode( ',', $gallery ) );
			}
		}
		$paid = isset( $a['paid'] ) ? (string) $a['paid'] : '19';
		BFES_Ticket_Types::save_for_event( $id, array(
			array( 'name' => __( 'Early bird', 'artistlab-event-tickets-check-in' ), 'description' => __( 'Entry and a welcome drink.', 'artistlab-event-tickets-check-in' ), 'price' => $paid, 'capacity' => 100, 'max' => 10 ),
			array( 'name' => __( 'Guest list (free)', 'artistlab-event-tickets-check-in' ), 'description' => __( 'Free entry before 10 pm.', 'artistlab-event-tickets-check-in' ), 'price' => '0', 'capacity' => 50, 'max' => 4 ),
			array( 'name' => 'VIP', 'description' => __( 'Terrace lounge and two drinks.', 'artistlab-event-tickets-check-in' ), 'price' => '49', 'capacity' => 20, 'max' => 4 ),
		), BFES_Events::timezone( $id ) );
		$dj  = self::sample_person( 'DJ Sample', array( 'roles' => array( 'speaker' ), 'job_title' => 'DJ', 'short' => __( 'House and disco classics, sunset to sunrise.', 'artistlab-event-tickets-check-in' ) ) );
		$org = self::sample_person( __( 'Sample Organiser', 'artistlab-event-tickets-check-in' ), array( 'roles' => array( 'organiser' ), 'job_title' => __( 'Guest list & tickets', 'artistlab-event-tickets-check-in' ), 'company' => get_bloginfo( 'name' ), 'email' => 'hello@example.com', 'phone' => '+49 30 1234567', 'website' => home_url( '/' ) ) );
		if ( $dj ) {
			BFES_People::set_for_event( $id, 'speakers', array( $dj ) );
		}
		if ( $org ) {
			BFES_People::set_for_event( $id, 'organisers', array( $org ) );
		}
		return (int) $id;
	}

	/** Removes everything marked as sample. Events with orders are moved to the trash instead (orders stay). */
	public static function remove_samples() {
		global $wpdb;
		$done = array( 'events' => 0, 'people' => 0, 'images' => 0 );
		$ids  = get_posts( array( 'post_type' => array( BFES_Events::TYPE, BFES_People::TYPE, 'attachment' ), 'post_status' => 'any', 'numberposts' => 200, 'fields' => 'ids', 'meta_key' => self::SAMPLE, 'meta_value' => 1 ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $ids as $id ) {
			$type = get_post_type( $id );
			if ( BFES_Events::TYPE === $type ) {
				$orders = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . BFES_Install::table( 'orders' ) . ' WHERE event_id = %d', $id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
				if ( $orders ) {
					wp_trash_post( $id );
				} else {
					$wpdb->delete( BFES_Install::table( 'ticket_types' ), array( 'event_id' => $id ) ); // phpcs:ignore WordPress.DB
					wp_delete_post( $id, true );
				}
				++$done['events'];
			} elseif ( 'attachment' === $type ) {
				wp_delete_attachment( $id, true );
				++$done['images'];
			} else {
				wp_delete_post( $id, true );
				++$done['people'];
			}
		}
		return $done;
	}

	public static function count_samples() {
		return count( get_posts( array( 'post_type' => BFES_Events::TYPE, 'post_status' => 'any', 'numberposts' => 50, 'fields' => 'ids', 'meta_key' => self::SAMPLE, 'meta_value' => 1 ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	}

	/* ------------------------------------------------------------------ admin actions */

	private static function guard( $action ) {
		check_admin_referer( $action );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
	}

	public static function admin_create() {
		self::guard( 'bfes_helper_key' );
		set_transient( 'bfes_helper_show_' . get_current_user_id(), self::create_key( get_current_user_id() ), 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( BFES_Admin::url( 'bfes-settings' ) . '#advanced' );
		exit;
	}

	public static function admin_off() {
		self::guard( 'bfes_helper_off' );
		self::revoke();
		wp_safe_redirect( BFES_Admin::url( 'bfes-settings' ) . '#advanced' );
		exit;
	}

	public static function admin_sample() {
		self::guard( 'bfes_sample_event' );
		$id = self::sample_event();
		wp_safe_redirect( is_wp_error( $id ) ? BFES_Admin::url() : BFES_Admin::url( BFES_Admin::SLUG, array( 'sample' => (int) $id ) ) );
		exit;
	}

	public static function admin_sample_remove() {
		self::guard( 'bfes_sample_remove' );
		self::remove_samples();
		wp_safe_redirect( BFES_Admin::url( BFES_Admin::SLUG, array( 'sample' => 'removed' ) ) );
		exit;
	}

	/** The "Support access" section for Settings → Advanced. */
	public static function settings_html() {
		$s    = self::state();
		$key  = get_transient( 'bfes_helper_show_' . get_current_user_id() );
		$out  = '<p class="bfes-set-row__desc">' . esc_html__( 'Lets your developer or support create sample events and try designs, coupons, the cookie banner and the widgets on this site, without your password. The key opens nothing else: no orders, customers, users or other settings. It ends after 7 days, and you can turn it off at any time.', 'artistlab-event-tickets-check-in' ) . '</p>';
		if ( false !== $key ) {
			delete_transient( 'bfes_helper_show_' . get_current_user_id() );
			$out .= '<div class="bfes-helper-key"><p><strong>' . esc_html__( 'Your support key. Copy it now: it is shown only once.', 'artistlab-event-tickets-check-in' ) . '</strong></p><input type="text" class="bfes-in" readonly spellcheck="false" value="' . esc_attr( $key ) . '" onclick="this.select()" data-helper-key><p class="bfes-set-row__desc">' . esc_html__( 'Give it only through a secure form, never in a chat or email.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
		}
		if ( $s ) {
			/* translators: 1: date, 2: time ago or "not yet". */
			$state = sprintf( __( 'On until %1$s. Last used: %2$s.', 'artistlab-event-tickets-check-in' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $s['expires'] ), $s['used'] ? sprintf( /* translators: %s: time. */ __( '%s ago', 'artistlab-event-tickets-check-in' ), human_time_diff( (int) $s['used'] ) ) : __( 'not yet', 'artistlab-event-tickets-check-in' ) );
		} else {
			$state = __( 'Off.', 'artistlab-event-tickets-check-in' );
		}
		$out .= '<div class="bfes-set-row"><div class="bfes-set-row__text"><p class="bfes-set-row__title">' . esc_html__( 'Status', 'artistlab-event-tickets-check-in' ) . '</p><p class="bfes-set-row__desc">' . esc_html( $state ) . '</p></div><div class="bfes-set-row__control">'
			. '<a class="bfes-btn-line" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bfes_helper_key' ), 'bfes_helper_key' ) ) . '">' . esc_html( $s ? __( 'Make a new key', 'artistlab-event-tickets-check-in' ) : __( 'Create a support key', 'artistlab-event-tickets-check-in' ) ) . '</a>'
			. ( $s ? '<a class="bfes-btn-text bfes-danger" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bfes_helper_off' ), 'bfes_helper_off' ) ) . '">' . esc_html__( 'Turn off', 'artistlab-event-tickets-check-in' ) . '</a>' : '' )
			. '</div></div>';
		return $out;
	}
}
