<?php
/**
 * Events: the post type `bfes_event` (address /event/<name>/), its categories, and the event's facts kept as post
 * meta. Start and end are Unix times (UTC); the event's own time zone is kept beside them, so "22:00 in Berlin"
 * stays 22:00 in Berlin whatever the site's or the visitor's time zone.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Events {

	const TYPE     = 'bfes_event';
	const TAXONOMY = 'bfes_category';

	const META = array(
		'_bfes_start'     => 'integer', // Unix time.
		'_bfes_end'       => 'integer', // Unix time.
		'_bfes_tz'        => 'string',  // IANA, e.g. Europe/Berlin.
		'_bfes_venue'     => 'string',
		'_bfes_address'   => 'string',
		'_bfes_city'      => 'string',
		'_bfes_online'    => 'boolean',
		'_bfes_organiser' => 'string',
	);

	public function register() {
		add_action( 'init', array( __CLASS__, 'register_types' ) );
		add_filter( 'query_vars', static function ( $v ) { $v[] = 'bfes_tickets'; return $v; } );
	}

	/** The address of an event's tickets page. */
	public static function tickets_url( $event_id ) {
		$url = (string) get_permalink( $event_id );
		if ( '' === $url ) {
			return '';
		}
		return get_option( 'permalink_structure' ) && false === strpos( $url, '?' ) ? trailingslashit( $url ) . 'tickets/' : add_query_arg( 'bfes_tickets', 1, $url );
	}

	/** Are we on an event's tickets page? */
	public static function is_tickets_view() {
		return is_singular( self::TYPE ) && get_query_var( 'bfes_tickets' );
	}

	public static function register_types() {
		register_post_type( self::TYPE, array(
			'labels'       => array(
				'name'          => __( 'Events', 'artistlab-event-tickets-check-in' ),
				'singular_name' => __( 'Event', 'artistlab-event-tickets-check-in' ),
				'add_new_item'  => __( 'Add event', 'artistlab-event-tickets-check-in' ),
				'edit_item'     => __( 'Edit event', 'artistlab-event-tickets-check-in' ),
				'all_items'     => __( 'All events', 'artistlab-event-tickets-check-in' ),
				'menu_name'     => __( 'ArtistLab Event Tickets', 'artistlab-event-tickets-check-in' ),
			),
			'public'       => true,
			'show_in_menu' => false, // ArtistLab Event Tickets has its own menu (BFES_Admin).
			'show_in_rest' => true,
			'menu_icon'    => 'dashicons-tickets-alt',
			'supports'     => array( 'title', 'editor', 'thumbnail', 'excerpt', 'custom-fields' ),
			'has_archive'  => false,
			'rewrite'      => array( 'slug' => apply_filters( 'bfes_event_slug', 'event' ), 'with_front' => false ),
		) );
		// Each event's tickets page: /event/<name>/tickets/ (or ?bfes_tickets=1 without pretty addresses).
		add_rewrite_rule( '^' . preg_quote( apply_filters( 'bfes_event_slug', 'event' ), '#' ) . '/([^/]+)/tickets/?$', 'index.php?' . self::TYPE . '=$matches[1]&bfes_tickets=1', 'top' );
		register_taxonomy( self::TAXONOMY, self::TYPE, array(
			'labels'            => array( 'name' => __( 'Event categories', 'artistlab-event-tickets-check-in' ), 'singular_name' => __( 'Event category', 'artistlab-event-tickets-check-in' ) ),
			'public'            => true,
			'hierarchical'      => true,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			'rewrite'           => array( 'slug' => 'event-category', 'with_front' => false ),
		) );
		foreach ( self::META as $key => $type ) {
			register_post_meta( self::TYPE, $key, array(
				'type'          => $type,
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			) );
		}
	}

	/**
	 * Everything the front end needs about an event.
	 *
	 * @return array|null { id, title, url, start, end (DateTimeImmutable in the event's zone, or null), tz, venue,
	 *                      address, city, online, organiser, past }
	 */
	public static function get( $event_id ) {
		$post = get_post( $event_id );
		if ( ! $post || self::TYPE !== $post->post_type ) {
			return null;
		}
		$tz    = self::timezone( $event_id );
		$start = (int) get_post_meta( $event_id, '_bfes_start', true );
		$end   = (int) get_post_meta( $event_id, '_bfes_end', true );
		$end   = $end ? $end : $start;
		return array(
			'id'        => (int) $event_id,
			'title'     => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'url'       => get_permalink( $post ),
			'tickets_url' => self::tickets_url( $event_id ),
			'start'     => $start ? ( new DateTimeImmutable( '@' . $start ) )->setTimezone( $tz ) : null,
			'end'       => $end ? ( new DateTimeImmutable( '@' . $end ) )->setTimezone( $tz ) : null,
			'tz'        => $tz->getName(),
			'venue'     => (string) get_post_meta( $event_id, '_bfes_venue', true ),
			'address'   => (string) get_post_meta( $event_id, '_bfes_address', true ),
			'city'      => (string) get_post_meta( $event_id, '_bfes_city', true ),
			'online'    => (bool) get_post_meta( $event_id, '_bfes_online', true ),
			'organiser' => (string) get_post_meta( $event_id, '_bfes_organiser', true ),
			'mode'      => in_array( get_post_meta( $event_id, '_bfes_mode', true ), array( 'venue', 'online', 'hybrid' ), true ) ? (string) get_post_meta( $event_id, '_bfes_mode', true ) : ( get_post_meta( $event_id, '_bfes_online', true ) ? 'online' : 'venue' ),
			'online_url' => (string) get_post_meta( $event_id, '_bfes_online_url', true ), // Ticket holders only: never in public output.
			'contact'   => (string) get_post_meta( $event_id, '_bfes_contact', true ),
			'programme' => self::programme( $event_id ),
			'gallery'   => self::ids( $event_id, '_bfes_gallery' ),
			'venue_photos' => self::ids( $event_id, '_bfes_venue_photos' ),
			'video'     => (int) get_post_meta( $event_id, '_bfes_video', true ),
			'video_url' => (string) get_post_meta( $event_id, '_bfes_video_url', true ),
			'past'      => $end && $end < time(),
		);
	}

	/**
	 * The organiser's terms for an event: its own, or the default ones from Settings ('' = none).
	 *
	 * @return array { html, version } version is a short fingerprint of the text; every version ever saved is kept
	 *               (BFES_Events::terms_version()) so an order can always show what the buyer accepted.
	 */
	public static function terms( $event_id ) {
		$own  = trim( (string) get_post_meta( $event_id, '_bfes_terms', true ) );
		$html = '' !== $own ? $own : trim( (string) get_option( 'bfes_default_terms', '' ) );
		return array( 'html' => $html, 'version' => '' === $html ? '' : substr( sha1( $html ), 0, 12 ) );
	}

	/** Keeps a copy of every version of terms text (event meta, or the option for the default terms). */
	public static function remember_terms( $html, $event_id = 0 ) {
		$html = trim( (string) $html );
		if ( '' === $html ) {
			return;
		}
		$v    = substr( sha1( $html ), 0, 12 );
		$all  = $event_id ? get_post_meta( $event_id, '_bfes_terms_versions', true ) : get_option( 'bfes_default_terms_versions', array() );
		$all  = is_array( $all ) ? $all : array();
		if ( ! isset( $all[ $v ] ) ) {
			$all[ $v ] = array( 'html' => $html, 'at' => time() );
			$event_id ? update_post_meta( $event_id, '_bfes_terms_versions', $all ) : update_option( 'bfes_default_terms_versions', $all, false );
		}
	}

	/** The text of a terms version an order accepted (event first, then the default ones), or ''. */
	public static function terms_version( $event_id, $version ) {
		foreach ( array( get_post_meta( $event_id, '_bfes_terms_versions', true ), get_option( 'bfes_default_terms_versions', array() ) ) as $all ) {
			if ( is_array( $all ) && isset( $all[ $version ]['html'] ) ) {
				return (string) $all[ $version ]['html'];
			}
		}
		return '';
	}

	/** Attachment ids kept as a comma list in a meta field (gallery, venue photos). @return int[] */
	public static function ids( $event_id, $key ) {
		return array_values( array_filter( array_map( 'intval', explode( ',', (string) get_post_meta( $event_id, $key, true ) ) ) ) );
	}

	/** An event's questions and answers. @return array[] [ { q, a } ] (a: simple HTML) */
	public static function faq( $event_id ) {
		$f = json_decode( (string) get_post_meta( $event_id, '_bfes_faq', true ), true );
		return is_array( $f ) ? array_values( array_filter( $f, static function ( $r ) { return is_array( $r ) && '' !== trim( (string) ( $r['q'] ?? '' ) ); } ) ) : array();
	}

	/** Saves an event's FAQ from the editor (at most 30; answers keep simple formatting). */
	public static function save_faq( $event_id, $rows ) {
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$q = is_array( $r ) ? mb_substr( trim( sanitize_text_field( (string) ( $r['q'] ?? '' ) ) ), 0, 300 ) : '';
			$a = is_array( $r ) ? mb_substr( trim( wp_kses( (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) ( $r['a'] ?? '' ) ), array( 'a' => array( 'href' => true ), 'strong' => array(), 'b' => array(), 'em' => array(), 'i' => array(), 'br' => array(), 'ul' => array(), 'ol' => array(), 'li' => array(), 'p' => array() ) ) ), 0, 3000 ) : '';
			if ( '' !== $q && '' !== $a && count( $out ) < 30 ) {
				$out[] = array( 'q' => $q, 'a' => $a );
			}
		}
		if ( $out ) {
			update_post_meta( $event_id, '_bfes_faq', wp_slash( wp_json_encode( $out ) ) );
		} else {
			delete_post_meta( $event_id, '_bfes_faq' );
		}
	}

	/** @return array[] [ { time, title, who, note } ] */
	public static function programme( $event_id ) {
		$p = json_decode( (string) get_post_meta( $event_id, '_bfes_programme', true ), true );
		return is_array( $p ) ? array_values( array_filter( $p, 'is_array' ) ) : array();
	}

	public static function timezone( $event_id ) {
		$name = (string) get_post_meta( $event_id, '_bfes_tz', true );
		try {
			return '' !== $name ? new DateTimeZone( $name ) : wp_timezone();
		} catch ( Exception $e ) {
			return wp_timezone();
		}
	}

	/** "Thu, 31 Dec 2026" and "22:00 – 05:00" (the end day is shown when it isn't the next morning). */
	public static function when( array $e ) {
		if ( ! $e['start'] ) {
			return array( 'date' => '', 'time' => '' );
		}
		$date = wp_date( 'D, j M Y', $e['start']->getTimestamp(), $e['start']->getTimezone() );
		$time = $e['start']->format( 'H:i' );
		if ( $e['end'] && $e['end'] != $e['start'] ) { // phpcs:ignore WordPress.PHP.StrictComparisons -- DateTime objects.
			$days  = (int) $e['start']->setTime( 0, 0 )->diff( $e['end']->setTime( 0, 0 ) )->days;
			$time .= ' – ' . ( $days > 1 ? wp_date( 'D, j M', $e['end']->getTimestamp(), $e['end']->getTimezone() ) . ', ' : '' ) . $e['end']->format( 'H:i' );
		}
		return array( 'date' => $date, 'time' => $time );
	}

	/**
	 * Published events, soonest first (or latest first for past ones).
	 *
	 * @param array $args { when: upcoming|past, city: string, category: slug, limit: int, dates: next|all }
	 *                    dates "next" (default): a repeating event once, with its soonest date (latest when past).
	 * @return int[]
	 */
	public static function query( array $args = array() ) {
		$args  = wp_parse_args( $args, array( 'when' => 'upcoming', 'city' => '', 'category' => '', 'limit' => 12, 'dates' => 'next' ) );
		$past  = 'past' === $args['when'];
		$limit = max( 1, min( 100, (int) $args['limit'] ) );
		$once  = 'all' !== $args['dates'];
		$q     = array(
			'post_type'      => self::TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => $once ? min( 400, $limit * 6 ) : $limit,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => '_bfes_start', // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'meta_value_num',
			'order'          => $past ? 'DESC' : 'ASC',
			'meta_query'     => array( array( 'key' => '_bfes_end', 'value' => time(), 'compare' => $past ? '<' : '>=', 'type' => 'NUMERIC' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
		);
		if ( '' !== $args['city'] ) {
			$q['meta_query'][] = array( 'key' => '_bfes_city', 'value' => sanitize_text_field( $args['city'] ) );
		}
		if ( '' !== $args['category'] ) {
			$q['tax_query'] = array( array( 'taxonomy' => self::TAXONOMY, 'field' => 'slug', 'terms' => array_map( 'sanitize_title', explode( ',', $args['category'] ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$ids = array_map( 'intval', get_posts( $q ) );
		if ( $once ) {
			$seen = array();
			$ids  = array_values( array_filter( $ids, static function ( $id ) use ( &$seen ) {
				$s = BFES_Recurring::series_of( $id );
				if ( ! $s ) {
					return true;
				}
				if ( isset( $seen[ $s ] ) ) {
					return false;
				}
				$seen[ $s ] = true;
				return true;
			} ) );
		}
		return array_slice( $ids, 0, $limit );
	}
}
