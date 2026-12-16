<?php
/**
 * The calendar view: a month of events as a grid (an agenda list where the space is narrow, e.g. phones).
 *
 *   [bfes_calendar category="" city="" month=""]   month: YYYY-MM to start there (default: this month)
 *   block event-suite/calendar, Elementor widget "Event calendar"
 *
 * Every date of a repeating event shows on its day; an event over several days shows on each. The arrows load the
 * month before or after without reloading the page (bfes/v1/calendar); without JavaScript they are plain links
 * (?bfes_cal=YYYY-MM). Past events are muted, sold-out ones marked.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Calendar_View {

	public function register() {
		add_shortcode( 'bfes_calendar', array( __CLASS__, 'shortcode' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	public static function register_assets() {
		wp_register_script( 'bfes-calendar', plugins_url( 'assets/calendar.js', BFES_FILE ), array(), BFES_VERSION, true );
		wp_localize_script( 'bfes-calendar', 'BFES_CAL', array( 'api' => esc_url_raw( rest_url( BFES_Rest::NS . '/calendar' ) ) ) );
	}

	public static function routes() {
		register_rest_route( BFES_Rest::NS, '/calendar', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => static function ( WP_REST_Request $r ) {
				$res = new WP_REST_Response( array( 'html' => self::render( array( 'category' => (string) $r['category'], 'city' => (string) $r['city'] ), (string) $r['month'], false ) ) );
				$res->header( 'Cache-Control', 'public, max-age=300' );
				return $res;
			},
		) );
	}

	/** "YYYY-MM" when valid (years 2000–2100), else ''. */
	private static function month_param( $m ) {
		return preg_match( '/^(20\d\d|2100)-(0[1-9]|1[0-2])$/', (string) $m ) ? (string) $m : '';
	}

	public static function shortcode( $atts ) {
		$a     = shortcode_atts( array( 'category' => '', 'city' => '', 'month' => '' ), $atts, 'bfes_calendar' );
		$month = self::month_param( isset( $_GET['bfes_cal'] ) ? sanitize_text_field( wp_unslash( $_GET['bfes_cal'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification -- which month to show; read only.
		wp_enqueue_style( 'bfes' );
		wp_enqueue_script( 'bfes-calendar' );
		return self::render( $a, '' !== $month ? $month : self::month_param( $a['month'] ) );
	}

	/** Published events (every date) that touch [$from, $to). @return array[] BFES_Events::get() */
	public static function events_between( $from, $to, $category = '', $city = '' ) {
		$q = array(
			'post_type'      => BFES_Events::TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => 500,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => '_bfes_start', // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'meta_value_num',
			'order'          => 'ASC',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- one month of events.
				array( 'key' => '_bfes_start', 'value' => $to, 'compare' => '<', 'type' => 'NUMERIC' ),
				array( 'key' => '_bfes_end', 'value' => $from, 'compare' => '>=', 'type' => 'NUMERIC' ),
			),
		);
		if ( '' !== trim( $city ) ) {
			$q['meta_query'][] = array( 'key' => '_bfes_city', 'value' => sanitize_text_field( $city ) );
		}
		if ( '' !== trim( $category ) ) {
			$q['tax_query'] = array( array( 'taxonomy' => BFES_Events::TAXONOMY, 'field' => 'slug', 'terms' => array_map( 'sanitize_title', explode( ',', $category ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$out = array();
		foreach ( get_posts( $q ) as $id ) {
			if ( post_password_required( $id ) ) {
				continue;
			}
			$ev = BFES_Events::get( $id );
			if ( $ev && $ev['start'] ) {
				$out[] = $ev;
			}
		}
		return $out;
	}

	/**
	 * The calendar for a month.
	 *
	 * @param array  $a     { category, city }
	 * @param string $month YYYY-MM ('' = this month).
	 * @param bool   $wrap  The outer element (false: only the inside, for the arrows).
	 */
	public static function render( array $a, $month = '', $wrap = true ) {
		$tz    = wp_timezone();
		$month = '' !== self::month_param( $month ) ? $month : wp_date( 'Y-m' );
		$first = DateTimeImmutable::createFromFormat( '!Y-m-d', $month . '-01', $tz );
		$next  = $first->modify( '+1 month' );
		$prev  = $first->modify( '-1 month' );
		$start = (int) get_option( 'start_of_week', 1 );
		$lead  = ( (int) $first->format( 'w' ) - $start + 7 ) % 7;
		$grid0 = $first->modify( '-' . $lead . ' days' );
		$days  = (int) ceil( ( $lead + (int) $first->format( 't' ) ) / 7 ) * 7;
		$today = wp_date( 'Y-m-d' );

		// Events per day (Y-m-d in the site's time zone), each event on every day it runs.
		$by_day = array();
		foreach ( self::events_between( $grid0->getTimestamp(), $grid0->modify( '+' . $days . ' days' )->getTimestamp(), (string) $a['category'], (string) $a['city'] ) as $ev ) {
			$s    = $ev['start']->setTimezone( $tz );
			$e    = ( $ev['end'] && $ev['end'] > $ev['start'] ? $ev['end'] : $ev['start'] )->setTimezone( $tz );
			$last = $e->format( 'H:i' ) <= '06:00' && $e->format( 'Y-m-d' ) > $s->format( 'Y-m-d' ) ? $e->modify( '-1 day' ) : $e; // A night out ends on its start day.
			for ( $d = $s->setTime( 0, 0 ), $n = 0; $d->format( 'Y-m-d' ) <= $last->format( 'Y-m-d' ) && $n < 62; $d = $d->modify( '+1 day' ), $n++ ) {
				$by_day[ $d->format( 'Y-m-d' ) ][] = array( $ev, 0 === $n );
			}
		}

		$item = static function ( $ev, $first_day ) {
			$sold = '' !== self::sold_out( $ev['id'] );
			return '<li class="bfes-cal__ev' . ( $ev['past'] ? ' is-past' : '' ) . ( $sold ? ' is-sold' : '' ) . '"><a href="' . esc_url( $ev['url'] ) . '">'
				. ( $first_day ? '<time datetime="' . esc_attr( $ev['start']->format( 'c' ) ) . '">' . esc_html( $ev['start']->format( 'H:i' ) ) . '</time> ' : '' )
				. '<span>' . esc_html( $ev['title'] ) . '</span>' . ( $sold ? ' <small>' . esc_html__( 'Sold out', 'artistlab-event-tickets-check-in' ) . '</small>' : '' ) . '</a></li>';
		};

		$head = '';
		for ( $i = 0; $i < 7; $i++ ) {
			$d     = $grid0->modify( '+' . $i . ' days' );
			$head .= '<th scope="col"><abbr title="' . esc_attr( wp_date( 'l', $d->getTimestamp() + 12 * HOUR_IN_SECONDS, $tz ) ) . '">' . esc_html( wp_date( 'D', $d->getTimestamp() + 12 * HOUR_IN_SECONDS, $tz ) ) . '</abbr></th>';
		}
		$rows   = '';
		$agenda = '';
		for ( $i = 0; $i < $days; $i++ ) {
			$d   = $grid0->modify( '+' . $i . ' days' );
			$key = $d->format( 'Y-m-d' );
			$in  = $d->format( 'Y-m' ) === $month;
			$evs = $in ? ( $by_day[ $key ] ?? array() ) : array();
			$cls = array_filter( array( $in ? '' : 'is-out', $key === $today ? 'is-today' : '', $key < $today ? 'is-before' : '', $evs ? 'has-events' : '' ) );
			$li  = implode( '', array_map( static function ( $x ) use ( $item ) { return $item( $x[0], $x[1] ); }, $evs ) );
			$rows .= ( 0 === $i % 7 ? '<tr>' : '' ) . '<td' . ( $cls ? ' class="' . esc_attr( implode( ' ', $cls ) ) . '"' : '' ) . '><span class="bfes-cal__num">' . ( $in ? (int) $d->format( 'j' ) : '' ) . '</span>' . ( $li ? '<ul>' . $li . '</ul>' : '' ) . '</td>' . ( 6 === $i % 7 ? '</tr>' : '' );
			if ( $evs ) {
				$agenda .= '<li' . ( $key === $today ? ' class="is-today"' : '' ) . '><h3>' . esc_html( wp_date( 'l, j F', $d->getTimestamp() + 12 * HOUR_IN_SECONDS, $tz ) ) . '</h3><ul>' . $li . '</ul></li>';
			}
		}
		$label = wp_date( 'F Y', $first->getTimestamp() + 12 * HOUR_IN_SECONDS, $tz );
		$nav   = static function ( DateTimeImmutable $m, $text, $cls ) {
			return '<a class="bfes-cal__nav ' . $cls . '" href="' . esc_url( add_query_arg( 'bfes_cal', $m->format( 'Y-m' ) ) ) . '" data-cal-go="' . esc_attr( $m->format( 'Y-m' ) ) . '" rel="nofollow">' . $text . '</a>';
		};
		$inner = '<div class="bfes-cal__head">'
			. $nav( $prev, '<span aria-hidden="true">‹</span><span class="screen-reader-text">' . esc_html__( 'Previous month', 'artistlab-event-tickets-check-in' ) . '</span>', 'is-prev' )
			. '<h2 class="bfes-cal__title" aria-live="polite">' . esc_html( $label ) . '</h2>'
			. $nav( $next, '<span aria-hidden="true">›</span><span class="screen-reader-text">' . esc_html__( 'Next month', 'artistlab-event-tickets-check-in' ) . '</span>', 'is-next' )
			. ( wp_date( 'Y-m' ) !== $month ? $nav( new DateTimeImmutable( 'now', $tz ), esc_html__( 'Today', 'artistlab-event-tickets-check-in' ), 'is-today' ) : '' ) . '</div>'
			. '<table class="bfes-cal__grid"><caption class="screen-reader-text">' . esc_html( sprintf( /* translators: %s: month and year. */ __( 'Events in %s', 'artistlab-event-tickets-check-in' ), $label ) ) . '</caption><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table>'
			. '<ol class="bfes-cal__agenda">' . $agenda . '</ol>'
			. ( '' === $agenda ? '<p class="bfes-cal__none">' . esc_html( sprintf( /* translators: %s: month and year. */ __( 'No events in %s.', 'artistlab-event-tickets-check-in' ), $label ) ) . '</p>' : '' );
		if ( ! $wrap ) {
			return $inner;
		}
		return '<div class="bfes-cal" data-bfes-cal data-month="' . esc_attr( $month ) . '" data-category="' . esc_attr( (string) $a['category'] ) . '" data-city="' . esc_attr( (string) $a['city'] ) . '">' . $inner . '</div>';
	}

	/** "sold" when no ticket of an event on sale is left, else ''. */
	private static function sold_out( $event_id ) {
		$types = BFES_Ticket_Types::for_event( $event_id );
		if ( ! $types ) {
			return '';
		}
		foreach ( $types as $t ) {
			if ( null === $t->capacity || (int) $t->capacity > (int) $t->sold + (int) $t->held ) {
				return '';
			}
		}
		return 'sold';
	}
}
