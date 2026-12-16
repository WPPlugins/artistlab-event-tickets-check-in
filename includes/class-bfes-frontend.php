<?php
/**
 * What visitors see.
 *
 * - On an event's own page: the date, time, venue (with a map link) and organiser above the description, and the
 *   ticket selector under it (unless the content places [bfes_tickets] itself).
 * - [bfes_tickets id="…"]: the ticket selector. The page stays cacheable: stock, prices and states load live from
 *   the API, and choosing tickets reserves them for 15 minutes.
 * - [bfes_events when="upcoming|past" city="Berlin" category="party" limit="12"]: event cards.
 *
 * Colours come from CSS variables (--bfes-accent, --bfes-ink, …) so themes can restyle it.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Frontend {

	private static $assets = false;

	public function register() {
		add_filter( 'the_content', array( __CLASS__, 'event_content' ), 20 );
		add_shortcode( 'bfes_tickets', array( __CLASS__, 'tickets_shortcode' ) );
		add_shortcode( 'bfes_events', array( __CLASS__, 'events_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	public static function register_assets() {
		wp_register_style( 'bfes', plugins_url( 'assets/frontend.css', BFES_FILE ), array(), BFES_VERSION );
		wp_register_script( 'bfes-tickets', plugins_url( 'assets/tickets.js', BFES_FILE ), array(), BFES_VERSION, true );
		wp_localize_script( 'bfes-tickets', 'BFES', array(
			'api'         => esc_url_raw( rest_url( BFES_Rest::NS . '/' ) ),
			'checkoutUrl' => esc_url_raw( (string) apply_filters( 'bfes_checkout_url', '' ) ),
			'money'       => array_map( array( 'BFES_Settings', 'currency_format' ), array_combine( array_keys( BFES_Settings::CURRENCIES ), array_keys( BFES_Settings::CURRENCIES ) ) ),
			'saleEnd'     => BFES_Settings::show( 'sale_end' ),
			'i18n'        => array(
				'soldOut'    => __( 'Sold out', 'artistlab-event-tickets-check-in' ),
				'onRequest'  => __( 'On request: the organiser confirms each booking, then your tickets are emailed.', 'artistlab-event-tickets-check-in' ),
				'ended'      => __( 'Sale ended', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: date. */
				'notStarted' => __( 'On sale from %s', 'artistlab-event-tickets-check-in' ),
				/* translators: %d: tickets left. */
				'left'       => __( 'Only %d left', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: date. */
				'saleEnds'   => __( 'Sale ends %s', 'artistlab-event-tickets-check-in' ),
				'total'      => __( 'Total', 'artistlab-event-tickets-check-in' ),
				'pick'       => __( 'Choose how many with + and −.', 'artistlab-event-tickets-check-in' ),
				'free'       => __( 'Free', 'artistlab-event-tickets-check-in' ),
				'continue'   => __( 'Continue', 'artistlab-event-tickets-check-in' ),
				'choose'     => __( 'Choose your tickets', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: time left, e.g. 9:59. */
				'reserved'   => __( 'Your tickets are reserved for %s.', 'artistlab-event-tickets-check-in' ),
				'cancel'     => __( 'Cancel', 'artistlab-event-tickets-check-in' ),
				'expired'    => __( 'Your reservation ran out. Please choose your tickets again.', 'artistlab-event-tickets-check-in' ),
				'none'       => __( 'No tickets are on sale for this event.', 'artistlab-event-tickets-check-in' ),
				'error'      => __( 'Sorry, something went wrong. Please try again.', 'artistlab-event-tickets-check-in' ),
				'less'       => __( 'One less', 'artistlab-event-tickets-check-in' ),
				'more'       => __( 'One more', 'artistlab-event-tickets-check-in' ),
				'checkoutSoon' => __( 'Checkout opens in the next version of the plugin.', 'artistlab-event-tickets-check-in' ),
				'toCheckout'   => __( 'Continue to checkout', 'artistlab-event-tickets-check-in' ),
				'wlJoin'       => __( 'Join the waiting list', 'artistlab-event-tickets-check-in' ),
				/* translators: %s: ticket. */
				'wlTitle'      => __( 'Waiting list: %s', 'artistlab-event-tickets-check-in' ),
				'wlHint'       => __( 'When places are free again, the first in line gets an email and the places are kept for them for a while.', 'artistlab-event-tickets-check-in' ),
				'wlName'       => __( 'Your name', 'artistlab-event-tickets-check-in' ),
				'wlEmail'      => __( 'Email', 'artistlab-event-tickets-check-in' ),
				'wlQty'        => __( 'How many', 'artistlab-event-tickets-check-in' ),
				'wlSend'       => __( 'Put me on the list', 'artistlab-event-tickets-check-in' ),
				'wlPrivacy'    => __( 'We use your email only for this waiting list. Every email has a link to leave it.', 'artistlab-event-tickets-check-in' ),
				/* translators: %d: position. */
				'wlPos'        => __( 'You are number %d in line.', 'artistlab-event-tickets-check-in' ),
			),
		) );
	}

	private static function enqueue() {
		if ( ! self::$assets ) {
			self::$assets = true;
			wp_enqueue_style( 'bfes' );
			wp_enqueue_script( 'bfes-tickets' );
		}
	}

	public static function event_content( $content ) {
		// Not while WordPress makes an excerpt from the text (link previews, search description): block themes on
		// WordPress 6.0–6.3 leave "in the loop" on after the page, so the excerpt in wp_head would be the whole page.
		if ( ! is_singular( BFES_Events::TYPE ) || ! in_the_loop() || ! is_main_query() || doing_filter( 'get_the_excerpt' ) ) {
			return $content;
		}
		$ev = BFES_Events::get( get_the_ID() );
		if ( ! $ev ) {
			return $content;
		}
		self::enqueue();
		if ( BFES_Events::is_tickets_view() ) {
			return BFES_Templates::render_tickets( $ev );
		}
		return BFES_Templates::render( $ev, $content ); // Blocks in the order and style of the event's page design.
	}

	public static function details_html( array $ev ) {
		$when = BFES_Events::when( $ev );
		$rows = array();
		$on   = array( 'BFES_Settings', 'show' );
		if ( '' !== $when['date'] && $on( 'date' ) ) {
			$rows[] = array( __( 'Date', 'artistlab-event-tickets-check-in' ), esc_html( $when['date'] ) );
		}
		if ( '' !== $when['time'] && $on( 'time' ) ) {
			$rows[] = array( __( 'Time', 'artistlab-event-tickets-check-in' ), esc_html( $when['time'] ) . ( $ev['tz'] !== wp_timezone_string() ? ' <small>(' . esc_html( $ev['tz'] ) . ')</small>' : '' ) );
		}
		if ( ! $on( 'location' ) ) {
			// Place hidden in Settings.
		} elseif ( $ev['online'] ) {
			$rows[] = array( __( 'Where', 'artistlab-event-tickets-check-in' ), esc_html__( 'Online', 'artistlab-event-tickets-check-in' ) . '<br><small>' . esc_html__( 'The link comes with your ticket.', 'artistlab-event-tickets-check-in' ) . '</small>' );
		} elseif ( '' !== $ev['venue'] || '' !== $ev['address'] ) {
			$q      = trim( $ev['venue'] . ', ' . $ev['address'], ', ' );
			$name   = esc_html( '' !== $ev['venue'] ? $ev['venue'] : $ev['address'] );
			$rows[] = array( __( 'Where', 'artistlab-event-tickets-check-in' ), ( $on( 'map' ) ? '<a href="' . esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $q ) ) . '" target="_blank" rel="noopener">' . $name . '</a>' : $name )
				. ( '' !== $ev['venue'] && '' !== $ev['address'] ? '<br><small>' . esc_html( $ev['address'] ) . '</small>' : '' ) );
		}
		if ( 'hybrid' === $ev['mode'] ) {
			$rows[] = array( __( 'Online', 'artistlab-event-tickets-check-in' ), esc_html__( 'Also streamed online: the link comes with your ticket.', 'artistlab-event-tickets-check-in' ) );
		}
		$orgs = $on( 'organiser' ) ? BFES_People::for_event( $ev['id'], 'organisers' ) : array();
		if ( $orgs ) {
			$rows[] = array( _n( 'Organiser', 'Organisers', count( $orgs ), 'artistlab-event-tickets-check-in' ), implode( ', ', array_map( static function ( $p ) { return $p['url'] ? '<a href="' . esc_url( $p['url'] ) . '">' . esc_html( $p['name'] ) . '</a>' : esc_html( $p['name'] ); }, $orgs ) ) );
		} elseif ( '' !== $ev['organiser'] && $on( 'organiser' ) ) {
			$rows[] = array( __( 'Organiser', 'artistlab-event-tickets-check-in' ), esc_html( $ev['organiser'] ) );
		}
		if ( ! $rows ) {
			return '';
		}
		$out = '<dl class="bfes-details">';
		foreach ( $rows as $r ) {
			$out .= '<div><dt>' . esc_html( $r[0] ) . '</dt><dd>' . $r[1] . '</dd></div>'; // phpcs:ignore -- escaped above.
		}
		$cal = $on( 'date' ) && apply_filters( 'bfes_show_calendar_button', true, $ev ) ? BFES_Calendar::button( $ev ) : '';
		return $out . '</dl>' . $cal . self::map_html( $ev );
	}

	/** What Google Maps searches for: venue and address, or '' for online events and events without a place. */
	public static function map_query( $ev ) {
		if ( ! $ev || ! empty( $ev['online'] ) ) {
			return '';
		}
		return trim( (string) $ev['venue'] . ', ' . (string) $ev['address'], ', ' );
	}

	/** Route planning to the venue in Google Maps (a plain link: nothing is loaded until it is opened), or ''. */
	public static function directions_url( $ev ) {
		$q = self::map_query( $ev );
		return '' !== $q && BFES_Settings::show( 'map' ) ? 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( $q ) : '';
	}

	/**
	 * A map of the venue under the details. Like the videos it loads only on a click, so no request goes to Google
	 * before the visitor asks for it. Uses Google's embed without an API key.
	 */
	public static function map_html( array $ev ) {
		$q = self::map_query( $ev );
		if ( '' === $q || ! BFES_Settings::show( 'location' ) || ! BFES_Settings::show( 'map_embed' ) || ! apply_filters( 'bfes_show_map', true, $ev ) ) {
			return '';
		}
		$embed = 'https://www.google.com/maps?q=' . rawurlencode( $q ) . '&output=embed';
		/* translators: %s: venue. */
		$title = sprintf( __( 'Map: %s', 'artistlab-event-tickets-check-in' ), '' !== $ev['venue'] ? $ev['venue'] : $ev['address'] );
		$dir   = self::directions_url( $ev );
		return '<div class="bfes-map"><figure class="bfes-map__box" data-embed="' . esc_url( $embed ) . '" data-title="' . esc_attr( $title ) . '">'
			. '<svg class="bfes-map__pin" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 22s7-6.2 7-12a7 7 0 1 0-14 0c0 5.8 7 12 7 12z"/><circle cx="12" cy="10" r="2.6"/></svg>'
			. '<button type="button" class="bfes-map__show">' . esc_html__( 'Show map', 'artistlab-event-tickets-check-in' ) . '</button>'
			. '<small class="bfes-map__note">' . esc_html__( 'Loads from Google Maps.', 'artistlab-event-tickets-check-in' ) . '</small></figure>'
			. ( $dir ? '<p class="bfes-map__links"><a href="' . esc_url( $dir ) . '" target="_blank" rel="noopener">' . esc_html__( 'Directions', 'artistlab-event-tickets-check-in' ) . ' ↗</a></p>' : '' )
			. '</div>';
	}

	/**
	 * The event video: an uploaded file (made smaller by BFES_Media), or a YouTube / Vimeo link that only loads
	 * after a click (no requests to Google or Vimeo before the visitor agrees by pressing play).
	 */
	public static function video_html( array $ev ) {
		if ( $ev['video'] && ( $src = wp_get_attachment_url( $ev['video'] ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
			$poster = (int) get_post_meta( $ev['video'], '_bfes_video_poster', true );
			$poster = $poster ? wp_get_attachment_image_url( $poster, 'large' ) : ( has_post_thumbnail( $ev['id'] ) ? get_the_post_thumbnail_url( $ev['id'], 'large' ) : '' );
			return '<figure class="bfes-video"><video controls playsinline preload="none"' . ( $poster ? ' poster="' . esc_url( $poster ) . '"' : '' ) . '><source src="' . esc_url( $src ) . '" type="' . esc_attr( (string) get_post_mime_type( $ev['video'] ) ) . '"></video></figure>';
		}
		$embed = self::embed_url( $ev['video_url'] );
		if ( ! $embed ) {
			return '' !== $ev['video_url'] ? '<p class="bfes-video-link"><a href="' . esc_url( $ev['video_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Watch the video', 'artistlab-event-tickets-check-in' ) . '</a></p>' : '';
		}
		$poster = has_post_thumbnail( $ev['id'] ) ? get_the_post_thumbnail_url( $ev['id'], 'large' ) : '';
		/* translators: %s: YouTube or Vimeo. */
		$label = sprintf( __( 'Play the video (loads from %s)', 'artistlab-event-tickets-check-in' ), $embed[1] );
		return '<figure class="bfes-video bfes-video--embed" data-embed="' . esc_url( $embed[0] ) . '"' . ( $poster ? ' style="background-image:url(' . esc_url( $poster ) . ')"' : '' ) . '><button type="button" class="bfes-video__play"><span aria-hidden="true">▶</span> ' . esc_html( $label ) . '</button></figure>';
	}

	/** [ embed address, provider ] for YouTube and Vimeo links, else null. */
	public static function embed_url( $url ) {
		$url = (string) $url;
		if ( preg_match( '~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m ) ) {
			return array( 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?autoplay=1&rel=0', 'YouTube' );
		}
		if ( preg_match( '~vimeo\.com/(?:video/)?(\d{6,12})~', $url, $m ) ) {
			return array( 'https://player.vimeo.com/video/' . $m[1] . '?autoplay=1&dnt=1', 'Vimeo' );
		}
		return null;
	}

	/** A photo grid; a click opens the photo large (with next / previous). */
	public static function photos_html( array $ids, $title, $class = '' ) {
		$items = '';
		foreach ( $ids as $id ) {
			$full = wp_get_attachment_image_url( $id, 'large' );
			if ( ! $full ) {
				continue;
			}
			$alt    = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
			$items .= '<li><a href="' . esc_url( $full ) . '" data-bfes-photo>' . wp_get_attachment_image( $id, 'medium_large', false, array( 'loading' => 'lazy', 'decoding' => 'async', 'alt' => $alt, 'sizes' => '(max-width: 600px) 50vw, 300px' ) ) . '</a></li>';
		}
		if ( '' === $items ) {
			return '';
		}
		return '<section class="bfes-photos ' . esc_attr( $class ) . '"><h2 class="bfes-photos__title">' . esc_html( $title ) . '</h2><ul class="bfes-gallery">' . $items . '</ul></section>';
	}

	/** The venue: name, address with map link, photos. */
	public static function venue_html( array $ev ) {
		if ( ! $ev['venue_photos'] || 'online' === $ev['mode'] ) {
			return '';
		}
		$q   = trim( $ev['venue'] . ', ' . $ev['address'], ', ' );
		$out = self::photos_html( $ev['venue_photos'], '' !== $ev['venue'] ? $ev['venue'] : __( 'The venue', 'artistlab-event-tickets-check-in' ), 'bfes-gallery--venue' );
		if ( '' !== $q && BFES_Settings::show( 'location' ) ) {
			$where = esc_html( '' !== $ev['address'] ? $ev['address'] : $ev['venue'] );
			$out   = str_replace( '</h2>', '</h2><p class="bfes-photos__where">' . ( BFES_Settings::show( 'map' ) ? '<a href="' . esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $q ) ) . '" target="_blank" rel="noopener">' . $where . '</a>' : $where ) . '</p>', $out );
		}
		return $out;
	}

	/** The organiser's terms, folded away under the tickets. */
	public static function terms_html( array $ev ) {
		$t = BFES_Events::terms( $ev['id'] );
		if ( '' === $t['html'] || ! BFES_Settings::show( 'terms' ) ) {
			return '';
		}
		return '<details class="bfes-terms"><summary>' . esc_html__( 'Terms and conditions', 'artistlab-event-tickets-check-in' ) . '</summary><div class="bfes-terms__text">' . wp_kses_post( wpautop( $t['html'] ) ) . '</div></details>';
	}

	/** The programme: times and what happens. */
	public static function programme_html( array $ev ) {
		if ( ! $ev['programme'] || ! BFES_Settings::show( 'programme' ) ) {
			return '';
		}
		$out = '<section class="bfes-programme"><h2 class="bfes-programme__title">' . esc_html__( 'Programme', 'artistlab-event-tickets-check-in' ) . '</h2><ol>';
		foreach ( $ev['programme'] as $p ) {
			$out .= '<li><span class="bfes-programme__time">' . esc_html( (string) ( $p['time'] ?? '' ) ) . '</span><div><strong>' . esc_html( (string) ( $p['title'] ?? '' ) ) . '</strong>'
				. ( ! empty( $p['who'] ) ? ' <span class="bfes-programme__who">' . esc_html( $p['who'] ) . '</span>' : '' )
				. ( ! empty( $p['note'] ) ? '<p>' . esc_html( $p['note'] ) . '</p>' : '' ) . '</div></li>';
		}
		return $out . '</ol></section>';
	}

	/** The event's questions and answers, folded (one opens at a time is not forced). */
	public static function faq_html( array $ev ) {
		$faq = BFES_Events::faq( $ev['id'] );
		if ( ! $faq ) {
			return '';
		}
		$out = '<section class="bfes-faq"><h2 class="bfes-faq__title">' . esc_html__( 'Questions and answers', 'artistlab-event-tickets-check-in' ) . '</h2>';
		foreach ( $faq as $r ) {
			$out .= '<details class="bfes-faq__item"><summary>' . esc_html( $r['q'] ) . '</summary><div class="bfes-faq__a">' . wp_kses_post( wpautop( $r['a'] ) ) . '</div></details>';
		}
		return $out . '</section>';
	}

	/** Where "Get tickets" goes: the tickets page, or the ticket box on the same page. */
	public static function tickets_href( $event_id ) {
		if ( ! BFES_Settings::ticket_page() || has_shortcode( (string) get_post_field( 'post_content', $event_id ), 'bfes_tickets' ) ) {
			return ( is_singular( BFES_Events::TYPE ) && get_queried_object_id() === (int) $event_id ? '' : get_permalink( $event_id ) ) . '#tickets';
		}
		return BFES_Events::tickets_url( $event_id );
	}

	public static function tickets_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'bfes_tickets' );
		$id   = (int) $atts['id'] ? (int) $atts['id'] : (int) get_the_ID();
		if ( ! $id || BFES_Events::TYPE !== get_post_type( $id ) ) {
			return '';
		}
		self::enqueue();
		return self::tickets_html( $id );
	}

	public static function tickets_html( $event_id ) {
		return '<section class="bfes-tickets" id="tickets" data-event="' . (int) $event_id . '" aria-live="polite">'
			. '<h2 class="bfes-tickets__title">' . esc_html__( 'Tickets', 'artistlab-event-tickets-check-in' ) . '</h2>'
			. '<div class="bfes-tickets__body"><p class="bfes-muted">' . esc_html__( 'Loading tickets…', 'artistlab-event-tickets-check-in' ) . '</p></div>'
			. '<noscript><p>' . esc_html__( 'Please switch on JavaScript to buy tickets.', 'artistlab-event-tickets-check-in' ) . '</p></noscript></section>';
	}

	/** "+ 5 more dates" under a repeating event in a list. */
	private static function more_dates_line( $id ) {
		$n = count( BFES_Recurring::upcoming( $id ) ) - 1;
		return $n > 0 ? '<p class="bfes-card__more">' . esc_html( sprintf( /* translators: %d: number of dates. */ _n( '+ %d more date', '+ %d more dates', $n, 'artistlab-event-tickets-check-in' ), $n ) ) . '</p>' : '';
	}

	/**
	 * The other coming dates of a repeating event, as links to their pages (or their tickets pages).
	 *
	 * @param bool $tickets Link to the tickets pages (on a tickets page), with this date marked.
	 */
	public static function dates_html( array $ev, $tickets = false ) {
		$ids = BFES_Recurring::upcoming( $ev['id'] );
		if ( count( $ids ) < 2 ) {
			return '';
		}
		$items = '';
		foreach ( array_slice( $ids, 0, 60 ) as $i => $id ) {
			$d     = BFES_Events::get( $id );
			$when  = BFES_Events::when( $d );
			$left  = self::places_left( $id );
			$state = 0 === $left ? '<small>' . esc_html__( 'Sold out', 'artistlab-event-tickets-check-in' ) . '</small>' : '';
			$here  = $id === (int) $ev['id'];
			$items .= '<li' . ( $i >= 8 ? ' data-more hidden' : '' ) . '><a href="' . esc_url( $tickets ? $d['tickets_url'] : $d['url'] ) . '"' . ( $here ? ' aria-current="page" class="is-here"' : '' ) . '>'
				. '<span>' . esc_html( $when['date'] ) . '</span><b>' . esc_html( $when['time'] ) . '</b>' . $state . '</a></li>';
		}
		$more = count( $ids ) > 8 ? '<button type="button" class="bfes-dates__all" data-dates-all>' . esc_html( sprintf( /* translators: %d: number of dates. */ __( 'Show all %d dates', 'artistlab-event-tickets-check-in' ), min( 60, count( $ids ) ) ) ) . '</button>' : '';
		return '<section class="bfes-dates" aria-label="' . esc_attr__( 'Dates', 'artistlab-event-tickets-check-in' ) . '"><h2 class="bfes-dates__title">' . esc_html( $tickets ? __( 'Choose a date', 'artistlab-event-tickets-check-in' ) : __( 'Dates', 'artistlab-event-tickets-check-in' ) ) . '</h2>'
			. '<ul class="bfes-dates__list">' . $items . '</ul>' . $more . '</section>';
	}

	/** Places left for a date over all its ticket types (null: no limit). */
	private static function places_left( $id ) {
		$left = 0;
		$any  = false;
		foreach ( BFES_Ticket_Types::for_event( $id ) as $t ) {
			$any = true;
			if ( null === $t->capacity ) {
				return null;
			}
			$left += max( 0, (int) $t->capacity - (int) $t->sold - (int) $t->held );
		}
		return $any ? $left : null;
	}

	public static function events_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'when' => 'upcoming', 'city' => '', 'category' => '', 'limit' => 12, 'dates' => 'next', 'empty' => __( 'No events right now. New dates are announced soon.', 'artistlab-event-tickets-check-in' ) ), $atts, 'bfes_events' );
		$ids  = BFES_Events::query( $atts );
		wp_enqueue_style( 'bfes' );
		if ( ! $ids ) {
			return '' === $atts['empty'] ? '' : '<p class="bfes-empty">' . esc_html( $atts['empty'] ) . '</p>';
		}
		$past = 'past' === $atts['when'];
		$out  = '<div class="bfes-cards' . ( $past ? ' is-past' : '' ) . '">';
		foreach ( $ids as $id ) {
			$ev    = BFES_Events::get( $id );
			$when  = BFES_Events::when( $ev );
			$img   = get_the_post_thumbnail( $id, 'medium_large', array( 'class' => 'bfes-card__img', 'loading' => 'lazy', 'alt' => '' ) );
			$where = implode( ', ', array_filter( array( $ev['venue'], $ev['city'] ) ) );
			$out  .= '<article class="bfes-card">'
				. ( $img ? '<a class="bfes-card__poster" href="' . esc_url( $ev['url'] ) . '" tabindex="-1" aria-hidden="true">' . $img . '</a>' : '' )
				. '<div class="bfes-card__body"><p class="bfes-card__when">' . esc_html( trim( $when['date'] . ' · ' . $when['time'], ' ·' ) ) . '</p>'
				. '<h2 class="bfes-card__title"><a href="' . esc_url( $ev['url'] ) . '">' . esc_html( $ev['title'] ) . '</a></h2>'
				. ( '' !== $where ? '<p class="bfes-card__where">' . esc_html( $where ) . '</p>' : '' )
				. ( ! $past && 'all' !== $atts['dates'] ? self::more_dates_line( $id ) : '' )
				. '<a class="bfes-btn" href="' . esc_url( $past ? $ev['url'] : self::tickets_href( $id ) ) . '">' . esc_html( $past ? __( 'View event', 'artistlab-event-tickets-check-in' ) : __( 'Get tickets', 'artistlab-event-tickets-check-in' ) ) . '</a>'
				. '</div></article>';
		}
		return $out . '</div>';
	}
}
