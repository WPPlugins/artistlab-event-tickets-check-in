<?php
/**
 * Blocks (block editor) and Elementor widgets for placing events anywhere: an event list, the ticket box of an
 * event, a "Get tickets" button, speakers and organisers. They render the same HTML as the shortcodes, so they
 * look like the rest of ArtistLab Event Tickets; the editor shows a live preview. No build step: plain JavaScript.
 *
 *   event-suite/events     [bfes_events when city category limit]
 *   event-suite/tickets    [bfes_tickets id]
 *   event-suite/button     [bfes_button id label]
 *   event-suite/speakers   [bfes_speakers event role]
 *   event-suite/calendar   [bfes_calendar category city]
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Blocks {

	public function register() {
		add_action( 'init', array( __CLASS__, 'blocks' ) );
		add_shortcode( 'bfes_button', array( __CLASS__, 'button_shortcode' ) );
		add_filter( 'block_categories_all', array( __CLASS__, 'category' ) );
		add_action( 'elementor/elements/categories_registered', array( __CLASS__, 'elementor_category' ) );
		add_action( 'elementor/widgets/register', array( __CLASS__, 'elementor_widgets' ) );
	}

	public static function category( $cats ) {
		return array_merge( array( array( 'slug' => 'event-suite', 'title' => 'ArtistLab Event Tickets', 'icon' => null ) ), (array) $cats );
	}

	/** "Get tickets" as a button anywhere: [bfes_button id="12" label="Get tickets"]. */
	public static function button_shortcode( $atts ) {
		$a  = shortcode_atts( array( 'id' => 0, 'label' => '', 'align' => '' ), $atts, 'bfes_button' );
		$id = (int) $a['id'] ? (int) $a['id'] : (int) get_the_ID();
		if ( ! $id || BFES_Events::TYPE !== get_post_type( $id ) ) {
			return '';
		}
		wp_enqueue_style( 'bfes' );
		$ev    = BFES_Events::get( $id );
		$label = '' !== trim( (string) $a['label'] ) ? (string) $a['label'] : ( $ev && $ev['past'] ? __( 'See the event', 'artistlab-event-tickets-check-in' ) : __( 'Get tickets', 'artistlab-event-tickets-check-in' ) );
		$href  = $ev && $ev['past'] ? get_permalink( $id ) : BFES_Frontend::tickets_href( $id );
		$align = in_array( $a['align'], array( 'left', 'center', 'right' ), true ) ? ' style="text-align:' . $a['align'] . '"' : '';
		return '<p class="bfes-buy"' . $align . '><a class="bfes-btn bfes-buy__btn" href="' . esc_url( $href ) . '">' . esc_html( $label ) . '</a></p>';
	}

	/** Each block: its attributes and the shortcode it renders. */
	private static function defs() {
		return array(
			'events'   => array( 'shortcode' => 'bfes_events', 'attrs' => array( 'when' => array( 'type' => 'string', 'default' => 'upcoming' ), 'city' => array( 'type' => 'string', 'default' => '' ), 'category' => array( 'type' => 'string', 'default' => '' ), 'limit' => array( 'type' => 'number', 'default' => 12 ) ) ),
			'tickets'  => array( 'shortcode' => 'bfes_tickets', 'attrs' => array( 'id' => array( 'type' => 'number', 'default' => 0 ) ) ),
			'button'   => array( 'shortcode' => 'bfes_button', 'attrs' => array( 'id' => array( 'type' => 'number', 'default' => 0 ), 'label' => array( 'type' => 'string', 'default' => '' ), 'align' => array( 'type' => 'string', 'default' => '' ) ) ),
			'speakers' => array( 'shortcode' => 'bfes_speakers', 'attrs' => array( 'event' => array( 'type' => 'number', 'default' => 0 ), 'role' => array( 'type' => 'string', 'default' => 'speaker' ), 'category' => array( 'type' => 'string', 'default' => '' ) ) ),
			'calendar' => array( 'shortcode' => 'bfes_calendar', 'attrs' => array( 'category' => array( 'type' => 'string', 'default' => '' ), 'city' => array( 'type' => 'string', 'default' => '' ) ) ),
		);
	}

	/** The shortcode a block or widget stands for, with its settings. */
	public static function render( $name, array $attrs ) {
		$d = self::defs()[ $name ] ?? null;
		if ( ! $d ) {
			return '';
		}
		$parts = '';
		foreach ( $d['attrs'] as $k => $def ) {
			$v = $attrs[ $k ] ?? $def['default'];
			if ( '' === $v || null === $v || ( 'number' === $def['type'] && ! (int) $v && 'limit' !== $k ) ) {
				continue;
			}
			$parts .= ' ' . $k . '="' . esc_attr( 'number' === $def['type'] ? (int) $v : sanitize_text_field( (string) $v ) ) . '"';
		}
		return do_shortcode( '[' . $d['shortcode'] . $parts . ']' );
	}

	public static function blocks() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script( 'bfes-blocks', plugins_url( 'assets/blocks.js', BFES_FILE ), array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-api-fetch', 'wp-i18n' ), BFES_VERSION, true );
		wp_localize_script( 'bfes-blocks', 'BFES_BLOCKS', array(
			'events'      => __( 'Event list', 'artistlab-event-tickets-check-in' ),
			'eventsDesc'  => __( 'Upcoming or past events as cards, by city or category.', 'artistlab-event-tickets-check-in' ),
			'tickets'     => __( 'Ticket box', 'artistlab-event-tickets-check-in' ),
			'ticketsDesc' => __( 'Choose tickets and go to the checkout, for one event.', 'artistlab-event-tickets-check-in' ),
			'button'      => __( 'Get tickets button', 'artistlab-event-tickets-check-in' ),
			'buttonDesc'  => __( 'A button to an event\'s tickets.', 'artistlab-event-tickets-check-in' ),
			'speakers'    => __( 'Speakers and organisers', 'artistlab-event-tickets-check-in' ),
			'speakersDesc' => __( 'Profiles with photo and links.', 'artistlab-event-tickets-check-in' ),
			'calendar'    => __( 'Event calendar', 'artistlab-event-tickets-check-in' ),
			'calendarDesc' => __( 'A month of events as a calendar (a list on phones), with arrows to the next months.', 'artistlab-event-tickets-check-in' ),
			'event'       => __( 'Event', 'artistlab-event-tickets-check-in' ),
			'thisEvent'   => __( 'This event (on an event page)', 'artistlab-event-tickets-check-in' ),
			'allPeople'   => __( 'Everyone (not one event)', 'artistlab-event-tickets-check-in' ),
			'when'        => __( 'Which events', 'artistlab-event-tickets-check-in' ),
			'upcoming'    => __( 'Upcoming', 'artistlab-event-tickets-check-in' ),
			'past'        => __( 'Past', 'artistlab-event-tickets-check-in' ),
			'city'        => __( 'City (optional)', 'artistlab-event-tickets-check-in' ),
			'category'    => __( 'Category (optional)', 'artistlab-event-tickets-check-in' ),
			'all'         => __( 'All', 'artistlab-event-tickets-check-in' ),
			'limit'       => __( 'How many', 'artistlab-event-tickets-check-in' ),
			'label'       => __( 'Button text', 'artistlab-event-tickets-check-in' ),
			'labelPh'     => __( 'Get tickets', 'artistlab-event-tickets-check-in' ),
			'align'       => __( 'Alignment', 'artistlab-event-tickets-check-in' ),
			'left'        => __( 'Left', 'artistlab-event-tickets-check-in' ),
			'center'      => __( 'Centre', 'artistlab-event-tickets-check-in' ),
			'right'       => __( 'Right', 'artistlab-event-tickets-check-in' ),
			'role'        => __( 'Who', 'artistlab-event-tickets-check-in' ),
			'speaker'     => __( 'Speakers', 'artistlab-event-tickets-check-in' ),
			'organiser'   => __( 'Organisers', 'artistlab-event-tickets-check-in' ),
			'pickEvent'   => __( 'Choose an event in the block settings on the right.', 'artistlab-event-tickets-check-in' ),
			'empty'       => __( 'Nothing to show yet with these settings.', 'artistlab-event-tickets-check-in' ),
		) );
		if ( ! wp_style_is( 'bfes', 'registered' ) ) { // The editor needs the front styles for its previews.
			wp_register_style( 'bfes', plugins_url( 'assets/frontend.css', BFES_FILE ), array(), BFES_VERSION );
		}
		wp_register_style( 'bfes-blocks-editor', plugins_url( 'assets/blocks-editor.css', BFES_FILE ), array( 'bfes' ), BFES_VERSION );
		$titles = array(
			'events'   => array( __( 'Event list', 'artistlab-event-tickets-check-in' ), __( 'Upcoming or past events as cards, by city or category.', 'artistlab-event-tickets-check-in' ) ),
			'tickets'  => array( __( 'Ticket box', 'artistlab-event-tickets-check-in' ), __( 'Choose tickets and go to the checkout, for one event.', 'artistlab-event-tickets-check-in' ) ),
			'button'   => array( __( 'Get tickets button', 'artistlab-event-tickets-check-in' ), __( 'A button to an event\'s tickets.', 'artistlab-event-tickets-check-in' ) ),
			'speakers' => array( __( 'Speakers and organisers', 'artistlab-event-tickets-check-in' ), __( 'Profiles with photo and links.', 'artistlab-event-tickets-check-in' ) ),
			'calendar' => array( __( 'Event calendar', 'artistlab-event-tickets-check-in' ), __( 'A month of events as a calendar (a list on phones), with arrows to the next months.', 'artistlab-event-tickets-check-in' ) ),
		);
		foreach ( self::defs() as $name => $d ) {
			register_block_type( 'event-suite/' . $name, array(
				'api_version'     => 2,
				'title'           => $titles[ $name ][0],
				'description'     => $titles[ $name ][1],
				'category'        => 'event-suite',
				'keywords'        => array( 'event', 'tickets', 'artistlab' ),
				'supports'        => array( 'html' => false, 'align' => array( 'wide', 'full' ) ),
				'editor_script'   => 'bfes-blocks',
				'editor_style'    => 'bfes-blocks-editor',
				'style'           => 'bfes',
				'attributes'      => $d['attrs'] + array( 'className' => array( 'type' => 'string', 'default' => '' ) ),
				'render_callback' => static function ( $attrs ) use ( $name ) {
					$html = self::render( $name, (array) $attrs );
					if ( '' === trim( $html ) && defined( 'REST_REQUEST' ) && REST_REQUEST ) { // The editor's preview.
						return '<p class="bfes-block-empty">' . esc_html( 'tickets' === $name || 'button' === $name ? __( 'Choose an event in the block settings on the right.', 'artistlab-event-tickets-check-in' ) : __( 'Nothing to show yet with these settings.', 'artistlab-event-tickets-check-in' ) ) . '</p>';
					}
					return '' === trim( $html ) ? '' : '<div class="wp-block-event-suite-' . esc_attr( $name ) . ( ! empty( $attrs['className'] ) ? ' ' . esc_attr( $attrs['className'] ) : '' ) . '">' . $html . '</div>';
				},
			) );
		}
	}

	/* ------------------------------------------------------------------ Elementor */

	public static function elementor_category( $manager ) {
		$manager->add_category( 'event-suite', array( 'title' => 'ArtistLab Event Tickets', 'icon' => 'eicon-calendar' ) );
	}

	public static function elementor_widgets( $manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}
		require_once __DIR__ . '/elementor/class-bfes-elementor-widgets.php';
		foreach ( array( 'BFES_Elementor_Events', 'BFES_Elementor_Tickets', 'BFES_Elementor_Button', 'BFES_Elementor_Speakers', 'BFES_Elementor_Calendar' ) as $class ) {
			$manager->register( new $class() );
		}
	}

	/** Events for a picker: id => title (newest first). */
	public static function event_options( $with_current = true ) {
		$out = $with_current ? array( 0 => __( 'This event (on an event page)', 'artistlab-event-tickets-check-in' ) ) : array();
		foreach ( get_posts( array( 'post_type' => BFES_Events::TYPE, 'post_status' => array( 'publish', 'future', 'draft' ), 'numberposts' => 200, 'orderby' => 'date', 'order' => 'DESC' ) ) as $p ) {
			$out[ $p->ID ] = get_the_title( $p ) ?: '#' . $p->ID;
		}
		return $out;
	}
}
