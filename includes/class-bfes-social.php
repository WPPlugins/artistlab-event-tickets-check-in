<?php
/**
 * Link previews and search results for event pages.
 *
 *   Open Graph and Twitter tags   picture, title, date and place when a link is shared on WhatsApp, Facebook,
 *                                 LinkedIn, X, iMessage … (left out when an SEO plugin writes its own; then only
 *                                 the event's picture and description are handed to it)
 *   schema.org Event (JSON-LD)    date, place, prices and availability for Google's event results
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Social {

	public function register() {
		add_action( 'wp_head', array( __CLASS__, 'head' ), 4 );
		// SEO plugins: give them the event's own description instead of the first lines of the text.
		add_filter( 'wpseo_opengraph_desc', array( __CLASS__, 'seo_desc' ) );
		add_filter( 'rank_math/opengraph/facebook/og_description', array( __CLASS__, 'seo_desc' ) );
	}

	/** Another plugin already writes Open Graph tags. */
	public static function seo_plugin() {
		$on = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' )
			|| ( class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && Jetpack::is_module_active( 'publicize' ) && apply_filters( 'jetpack_enable_open_graph', false ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Jetpack's own filter: no second set of link-preview tags.
		return (bool) apply_filters( 'bfes_seo_plugin', $on );
	}

	/** "Sat, 12 Sep 2027 · 19:30 · Stadthalle, Kassel". */
	public static function line( array $ev ) {
		$when  = BFES_Events::when( $ev );
		$where = 'online' === $ev['mode'] ? __( 'Online', 'artistlab-event-tickets-check-in' ) : implode( ', ', array_filter( array( $ev['venue'], $ev['city'] ) ) );
		return implode( ' · ', array_filter( array( $when['date'], $ev['start'] ? $ev['start']->format( 'H:i' ) : '', $where ) ) );
	}

	public static function description( array $ev ) {
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) get_the_excerpt( $ev['id'] ) ) ) );
		$text = mb_strlen( $text ) > 160 ? rtrim( mb_substr( $text, 0, 157 ), " ,.;:-" ) . '…' : $text;
		return trim( self::line( $ev ) . ( '' !== $text ? ' — ' . $text : '' ) );
	}

	public static function seo_desc( $desc ) {
		if ( is_singular( BFES_Events::TYPE ) ) {
			$ev = BFES_Events::get( get_queried_object_id() );
			return $ev ? self::description( $ev ) : $desc;
		}
		return $desc;
	}

	/** @return array { url, width, height } or null */
	private static function image( $event_id ) {
		$id = (int) get_post_thumbnail_id( $event_id );
		if ( ! $id ) {
			return null;
		}
		$img = wp_get_attachment_image_src( $id, 'large' );
		return $img ? array( 'url' => $img[0], 'width' => (int) $img[1], 'height' => (int) $img[2] ) : null;
	}

	public static function head() {
		if ( ! is_singular( BFES_Events::TYPE ) ) {
			return;
		}
		$ev = BFES_Events::get( get_queried_object_id() );
		if ( ! $ev ) {
			return;
		}
		$img  = self::image( $ev['id'] );
		$desc = self::description( $ev );
		if ( ! self::seo_plugin() ) {
			$tags = array(
				'og:type'        => 'website',
				'og:site_name'   => get_bloginfo( 'name' ),
				'og:title'       => $ev['title'],
				'og:description' => $desc,
				'og:url'         => BFES_Events::is_tickets_view() ? $ev['tickets_url'] : $ev['url'],
				'og:locale'      => str_replace( '-', '_', get_locale() ),
			);
			if ( $img ) {
				$tags += array( 'og:image' => $img['url'], 'og:image:width' => $img['width'], 'og:image:height' => $img['height'], 'og:image:alt' => $ev['title'] );
			}
			echo "\n<!-- ArtistLab Event Tickets: link preview -->\n";
			foreach ( $tags as $k => $v ) {
				echo '<meta property="' . esc_attr( $k ) . '" content="' . esc_attr( $v ) . "\">\n";
			}
			echo '<meta name="twitter:card" content="' . ( $img ? 'summary_large_image' : 'summary' ) . "\">\n";
			echo '<meta name="twitter:title" content="' . esc_attr( $ev['title'] ) . "\">\n";
			echo '<meta name="twitter:description" content="' . esc_attr( $desc ) . "\">\n";
			if ( $img ) {
				echo '<meta name="twitter:image" content="' . esc_url( $img['url'] ) . "\">\n";
			}
			echo '<meta name="description" content="' . esc_attr( $desc ) . "\">\n";
		}
		$data = self::schema( $ev, $img, $desc );
		if ( $data ) {
			wp_print_inline_script_tag( (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ), array( 'type' => 'application/ld+json' ) );
		}
		$faq = BFES_Events::faq( $ev['id'] );
		if ( $faq ) { // The questions and answers, for search engines and AI answers.
			$qa = array_map( static function ( $r ) { return array( '@type' => 'Question', 'name' => $r['q'], 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => wp_strip_all_tags( $r['a'] ) ) ); }, $faq );
			wp_print_inline_script_tag( (string) wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $qa ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ), array( 'type' => 'application/ld+json' ) );
		}
	}

	/** schema.org Event for search engines. */
	public static function schema( array $ev, $img = null, $desc = '' ) {
		if ( ! $ev['start'] ) {
			return null;
		}
		$mode  = array( 'venue' => 'OfflineEventAttendanceMode', 'online' => 'OnlineEventAttendanceMode', 'hybrid' => 'MixedEventAttendanceMode' );
		$place = array(
			'@type'   => 'Place',
			'name'    => '' !== $ev['venue'] ? $ev['venue'] : $ev['city'],
			'address' => array_filter( array( '@type' => 'PostalAddress', 'streetAddress' => $ev['address'], 'addressLocality' => $ev['city'] ) ),
		);
		$virtual = array( '@type' => 'VirtualLocation', 'url' => $ev['url'] );
		$loc     = 'online' === $ev['mode'] ? $virtual : ( 'hybrid' === $ev['mode'] ? array( $place, $virtual ) : $place );
		$offers  = array();
		foreach ( BFES_Ticket_Types::for_event( $ev['id'] ) as $tt ) {
			$state = BFES_Ticket_Types::state( $tt, $ev['end'] ? $ev['end']->getTimestamp() : null );
			if ( BFES_Ticket_Types::ENDED === $state ) {
				continue;
			}
			$offers[] = array_filter( array(
				'@type'         => 'Offer',
				'name'          => $tt->name,
				'price'         => number_format( (int) $tt->price_cents / 100, 2, '.', '' ),
				'priceCurrency' => $tt->currency,
				'availability'  => 'https://schema.org/' . ( BFES_Ticket_Types::SOLD_OUT === $state ? 'SoldOut' : ( BFES_Ticket_Types::NOT_STARTED === $state ? 'PreOrder' : 'InStock' ) ),
				'url'           => $ev['tickets_url'],
				'validFrom'     => $tt->sale_start ? gmdate( 'c', strtotime( $tt->sale_start . ' UTC' ) ) : null,
			) );
		}
		$organisers = array();
		foreach ( BFES_People::for_event( $ev['id'], 'organisers' ) as $p ) {
			$organisers[] = array_filter( array( '@type' => 'Organization', 'name' => $p['name'], 'url' => $p['url'] ) );
		}
		if ( ! $organisers && '' !== $ev['organiser'] ) {
			$organisers[] = array( '@type' => 'Organization', 'name' => $ev['organiser'] );
		}
		if ( ! $organisers ) {
			$organisers[] = array( '@type' => 'Organization', 'name' => get_bloginfo( 'name' ), 'url' => home_url( '/' ) );
		}
		$performers = array();
		foreach ( BFES_People::for_event( $ev['id'], 'speakers' ) as $p ) {
			$performers[] = array( '@type' => 'Person', 'name' => $p['name'] );
		}
		$out = array(
			'@context'            => 'https://schema.org',
			'@type'               => 'Event',
			'name'                => $ev['title'],
			'description'         => '' !== $desc ? $desc : null,
			'startDate'           => $ev['start']->format( 'c' ),
			'endDate'             => $ev['end'] ? $ev['end']->format( 'c' ) : null,
			'eventStatus'         => 'https://schema.org/EventScheduled',
			'eventAttendanceMode' => 'https://schema.org/' . ( $mode[ $ev['mode'] ] ?? 'OfflineEventAttendanceMode' ),
			'location'            => $loc,
			'image'               => $img ? array( $img['url'] ) : null,
			'url'                 => $ev['url'],
			'offers'              => $offers ? $offers : null,
			'organizer'           => count( $organisers ) === 1 ? $organisers[0] : $organisers,
			'performer'           => $performers ? $performers : null,
		);
		return apply_filters( 'bfes_event_schema', array_filter( $out, static function ( $v ) { return null !== $v; } ), $ev );
	}
}
