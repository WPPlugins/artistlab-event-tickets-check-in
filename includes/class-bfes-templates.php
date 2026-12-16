<?php
/**
 * Event page templates: how an event's page looks.
 *
 *   A template = a design (preset) + its blocks in order (each on/off, some with settings) + a style (colours,
 *   fonts, corners, width). Saved templates live in the option bfes_templates; one is the default
 *   (bfes_default_template), an event may use another (_bfes_template).
 *   Blocks:  hero, countdown, details, description, tickets, video, gallery, programme, speakers, organisers, venue,
 *            terms, text (your own heading and text; any number)
 *   Designs: Ticket (the classic look), Poster, Minimal, Night, Garden, Conference: each a starting point, all
 *            changeable.
 *   Preview: the template editor stores the unsaved template for the current user (5 minutes) and the event page
 *            shows it to that user only (?bfes_tpl_preview=key).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Templates {

	const OPTION  = 'bfes_templates';
	const DEFAULT = 'bfes_default_template';
	const META    = '_bfes_template';

	private static $current = null;

	public function register() {
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'head_style' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'document_title_parts', array( __CLASS__, 'tickets_title' ) );
		add_filter( 'wp_robots', static function ( $r ) {
			if ( BFES_Events::is_tickets_view() ) {
				$r['noindex'] = true; // The event page is the one for search engines.
				$r['follow']  = true;
			}
			return $r;
		} );
	}

	/** "Tickets: Summer Night" in the browser tab of the tickets page. */
	public static function tickets_title( $parts ) {
		if ( BFES_Events::is_tickets_view() && isset( $parts['title'] ) ) {
			/* translators: %s: event name. */
			$parts['title'] = sprintf( __( 'Tickets: %s', 'artistlab-event-tickets-check-in' ), $parts['title'] );
		}
		return $parts;
	}

	/* ------------------------------------------------------------------ vocabulary */

	public static function block_types() {
		return array(
			'hero'        => array( __( 'Hero', 'artistlab-event-tickets-check-in' ), __( 'Big title with date, place, price and a "Get tickets" button, on the poster image.', 'artistlab-event-tickets-check-in' ) ),
			'countdown'   => array( __( 'Countdown', 'artistlab-event-tickets-check-in' ), __( '"Starts in 3 days 4 h" until the event begins.', 'artistlab-event-tickets-check-in' ) ),
			'details'     => array( __( 'Details', 'artistlab-event-tickets-check-in' ), __( 'Date, time, place, organiser.', 'artistlab-event-tickets-check-in' ) ),
			'description' => array( __( 'Description', 'artistlab-event-tickets-check-in' ), __( 'The text you wrote in the event editor.', 'artistlab-event-tickets-check-in' ) ),
			'tickets'     => array( __( 'Tickets', 'artistlab-event-tickets-check-in' ), __( 'The ticket box.', 'artistlab-event-tickets-check-in' ) ),
			'video'       => array( __( 'Video', 'artistlab-event-tickets-check-in' ), __( 'Uploaded video or YouTube / Vimeo.', 'artistlab-event-tickets-check-in' ) ),
			'gallery'     => array( __( 'Photos', 'artistlab-event-tickets-check-in' ), __( 'The photo gallery.', 'artistlab-event-tickets-check-in' ) ),
			'programme'   => array( __( 'Programme', 'artistlab-event-tickets-check-in' ), __( 'The running order.', 'artistlab-event-tickets-check-in' ) ),
			'faq'         => array( __( 'FAQ', 'artistlab-event-tickets-check-in' ), __( 'The event\'s questions and answers.', 'artistlab-event-tickets-check-in' ) ),
			'speakers'    => array( __( 'Speakers', 'artistlab-event-tickets-check-in' ), __( 'Speaker cards.', 'artistlab-event-tickets-check-in' ) ),
			'organisers'  => array( __( 'Organisers', 'artistlab-event-tickets-check-in' ), __( 'Organiser cards.', 'artistlab-event-tickets-check-in' ) ),
			'venue'       => array( __( 'Venue', 'artistlab-event-tickets-check-in' ), __( 'Venue photos with address and map link.', 'artistlab-event-tickets-check-in' ) ),
			'terms'       => array( __( 'Terms', 'artistlab-event-tickets-check-in' ), __( 'The organiser\'s terms, folded away.', 'artistlab-event-tickets-check-in' ) ),
			'text'        => array( __( 'Your text', 'artistlab-event-tickets-check-in' ), __( 'A heading and text of your own, for example "Getting there" or "Dress code".', 'artistlab-event-tickets-check-in' ) ),
		);
	}

	public static function fonts() {
		return array(
			'serif'   => array( __( 'Classic serif', 'artistlab-event-tickets-check-in' ), '"Iowan Old Style", "Palatino Linotype", Palatino, "Book Antiqua", Georgia, serif' ),
			'sans'    => array( __( 'Clean sans', 'artistlab-event-tickets-check-in' ), 'system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif' ),
			'display' => array( __( 'Bold condensed', 'artistlab-event-tickets-check-in' ), '"Arial Narrow", "Roboto Condensed", "Helvetica Neue", Arial, sans-serif' ),
			'mono'    => array( __( 'Typewriter', 'artistlab-event-tickets-check-in' ), 'ui-monospace, "SF Mono", Menlo, Consolas, monospace' ),
			'theme'   => array( __( 'Your theme\'s font', 'artistlab-event-tickets-check-in' ), 'inherit' ),
		);
	}

	/** The ready-made designs. */
	public static function presets() {
		$all   = self::ALL_BLOCKS;
		$order = array( __CLASS__, 'preset_blocks' );
		// ArtistLab Event Tickets Pro adds more designs (key => name, desc, blocks, style).
		return (array) apply_filters( 'bfes_template_presets', array(
			'studio'     => array(
				'name'   => __( 'Studio', 'artistlab-event-tickets-check-in' ),
				'desc'   => __( 'Calm and bright: a big headline, the event photo like a product shot, soft grey sections and one blue button.', 'artistlab-event-tickets-check-in' ),
				'blocks' => $order( array( 'hero', 'details', 'description', 'video', 'programme', 'speakers', 'gallery', 'tickets', 'venue', 'organisers', 'terms' ) ),
				'style'  => array( 'ink' => '#1d1d1f', 'accent' => '#0071e3', 'paper' => '#f5f5f7', 'text' => '#1d1d1f', 'muted' => '#6e6e73', 'line' => '#d2d2d7', 'bg' => '#ffffff', 'heading' => 'sans', 'body' => 'sans', 'radius' => 18, 'width' => 'wide', 'hero' => 'stage' ),
			),
			'ticket'     => array(
				'name'   => __( 'Ticket', 'artistlab-event-tickets-check-in' ),
				'desc'   => __( 'The classic look: ink, gold and cream, serif headings, ticket-stub edges.', 'artistlab-event-tickets-check-in' ),
				'blocks' => $order( $all ),
				'style'  => array( 'ink' => '#1b1214', 'accent' => '#c8a46a', 'paper' => '#ffffff', 'text' => '#1b1214', 'muted' => '#6f5a52', 'line' => '#e7dac6', 'bg' => '', 'heading' => 'serif', 'body' => 'theme', 'radius' => 0, 'width' => 'theme', 'hero' => 'split' ),
			),
			'minimal'    => array(
				'name'   => __( 'Minimal', 'artistlab-event-tickets-check-in' ),
				'desc'   => __( 'Lots of white space, thin lines, quiet typography.', 'artistlab-event-tickets-check-in' ),
				'blocks' => $order( array( 'hero', 'description', 'details', 'tickets', 'programme', 'speakers', 'gallery', 'video', 'venue', 'organisers', 'terms' ) ),
				'style'  => array( 'ink' => '#222222', 'accent' => '#222222', 'paper' => '#ffffff', 'text' => '#222222', 'muted' => '#777777', 'line' => '#eeeeee', 'bg' => '', 'heading' => 'sans', 'body' => 'sans', 'radius' => 4, 'width' => 'theme', 'hero' => 'minimal' ),
			),
			'night'      => array(
				'name'   => __( 'Night', 'artistlab-event-tickets-check-in' ),
				'desc'   => __( 'Dark page for clubs and concerts, glowing accent, countdown under the title.', 'artistlab-event-tickets-check-in' ),
				'blocks' => $order( array( 'hero', 'countdown', 'tickets', 'details', 'description', 'programme', 'speakers', 'video', 'gallery', 'venue', 'organisers', 'terms' ) ),
				'style'  => array( 'ink' => '#0d0b14', 'accent' => '#b8f34a', 'paper' => '#191524', 'text' => '#f1eefb', 'muted' => '#a49cbc', 'line' => '#2e2840', 'bg' => '#0d0b14', 'heading' => 'display', 'body' => 'sans', 'radius' => 12, 'width' => 'wide', 'hero' => 'full' ),
			),
		) );
	}

	const ALL_BLOCKS = array( 'details', 'description', 'video', 'gallery', 'programme', 'faq', 'speakers', 'venue', 'tickets', 'organisers', 'terms' );

	/** The blocks of a design: $keys shown in this order, then the others (hidden). The FAQ comes after the programme. */
	public static function preset_blocks( array $keys ) {
		$keys = self::with_faq( $keys );
		$blocks = array();
		foreach ( array_merge( $keys, array_diff( array_merge( array( 'hero', 'countdown' ), self::ALL_BLOCKS ), $keys ) ) as $k ) {
			$blocks[] = array( 'type' => $k, 'on' => in_array( $k, $keys, true ) );
		}
		return $blocks;
	}

	/** Designs made before the FAQ existed show it after the programme (or before the terms). */
	private static function with_faq( array $keys ) {
		if ( in_array( 'faq', $keys, true ) ) {
			return $keys;
		}
		$at = array_search( 'programme', $keys, true );
		$at = false !== $at ? $at + 1 : ( false !== array_search( 'terms', $keys, true ) ? array_search( 'terms', $keys, true ) : count( $keys ) );
		array_splice( $keys, $at, 0, array( 'faq' ) );
		return $keys;
	}

	/* ------------------------------------------------------------------ storage */

	/** A template from a preset (not saved). */
	public static function from_preset( $key, $name = '' ) {
		$p = self::presets()[ $key ] ?? self::presets()['studio'];
		return array( 'id' => '', 'name' => '' !== $name ? $name : $p['name'], 'preset' => isset( self::presets()[ $key ] ) ? $key : 'studio', 'blocks' => $p['blocks'], 'style' => $p['style'] );
	}

	/** @return array[] Saved templates by id; at least the classic one. */
	public static function all() {
		$saved = get_option( self::OPTION, null );
		if ( ! is_array( $saved ) || ! $saved ) {
			$t       = self::from_preset( 'studio' );
			$t['id'] = 'classic';
			return array( 'classic' => $t );
		}
		return $saved;
	}

	public static function get( $id ) {
		$all = self::all();
		return $all[ $id ] ?? null;
	}

	public static function default_id() {
		$id = (string) get_option( self::DEFAULT, 'classic' );
		return isset( self::all()[ $id ] ) ? $id : (string) array_key_first( self::all() );
	}

	public static function save( array $t ) {
		$all = self::all();
		if ( empty( $t['id'] ) || ! isset( $all[ $t['id'] ] ) ) {
			$t['id'] = 't' . substr( md5( uniqid( '', true ) ), 0, 8 );
		}
		$all[ $t['id'] ] = $t;
		update_option( self::OPTION, $all, true );
		return $t['id'];
	}

	public static function delete( $id ) {
		$all = self::all();
		if ( count( $all ) <= 1 ) {
			return false; // Always keep one.
		}
		unset( $all[ $id ] );
		update_option( self::OPTION, $all, true );
		if ( self::default_id() === $id || ! isset( $all[ (string) get_option( self::DEFAULT ) ] ) ) {
			update_option( self::DEFAULT, (string) array_key_first( $all ) );
		}
		return true;
	}

	/** Cleans a template from the editor. */
	public static function sanitize( array $in ) {
		$types = self::block_types();
		$base  = self::from_preset( (string) ( $in['preset'] ?? 'studio' ) );
		$out   = array(
			'id'     => preg_replace( '/[^a-z0-9]/', '', (string) ( $in['id'] ?? '' ) ),
			'name'   => mb_substr( trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) ), 0, 80 ) ?: $base['name'],
			'preset' => $base['preset'],
			'blocks' => array(),
			'style'  => array(),
		);
		$seen = array();
		foreach ( (array) ( $in['blocks'] ?? array() ) as $b ) {
			$type = (string) ( $b['type'] ?? '' );
			if ( ! isset( $types[ $type ] ) || ( 'text' !== $type && isset( $seen[ $type ] ) ) || count( $out['blocks'] ) >= 40 ) {
				continue;
			}
			$seen[ $type ] = true;
			$block         = array( 'type' => $type, 'on' => ! empty( $b['on'] ) );
			if ( 'text' === $type ) {
				$block['title'] = mb_substr( trim( sanitize_text_field( (string) ( $b['title'] ?? '' ) ) ), 0, 120 );
				$block['body']  = mb_substr( wp_kses_post( (string) ( $b['body'] ?? '' ) ), 0, 4000 );
			}
			if ( 'gallery' === $type ) {
				$block['cols'] = max( 2, min( 5, (int) ( $b['cols'] ?? 3 ) ) );
			}
			$out['blocks'][] = $block;
		}
		foreach ( array_keys( $types ) as $k ) { // Blocks a template lacks are added switched off.
			if ( 'text' !== $k && ! isset( $seen[ $k ] ) ) {
				$out['blocks'][] = array( 'type' => $k, 'on' => false );
			}
		}
		$s     = (array) ( $in['style'] ?? array() );
		$color = static function ( $v, $d ) { $v = sanitize_hex_color( (string) $v ); return $v ? $v : $d; };
		foreach ( array( 'ink', 'accent', 'paper', 'text', 'muted', 'line' ) as $k ) {
			$out['style'][ $k ] = $color( $s[ $k ] ?? '', $base['style'][ $k ] );
		}
		$out['style']['bg']      = sanitize_hex_color( (string) ( $s['bg'] ?? '' ) ) ?: '';
		$out['style']['heading'] = isset( self::fonts()[ $s['heading'] ?? '' ] ) ? $s['heading'] : $base['style']['heading'];
		$out['style']['body']    = isset( self::fonts()[ $s['body'] ?? '' ] ) ? $s['body'] : $base['style']['body'];
		$out['style']['radius']  = max( 0, min( 28, (int) ( $s['radius'] ?? $base['style']['radius'] ) ) );
		$out['style']['width']   = in_array( $s['width'] ?? '', array( 'theme', 'wide' ), true ) ? $s['width'] : $base['style']['width'];
		$out['style']['hero']    = in_array( $s['hero'] ?? '', array( 'stage', 'split', 'full', 'minimal' ), true ) ? $s['hero'] : $base['style']['hero'];
		return $out;
	}

	/** The template an event uses (with a preview for the editor's user). */
	public static function for_event( $event_id ) {
		$key = isset( $_GET['bfes_tpl_preview'] ) ? preg_replace( '/[^a-z0-9]/', '', sanitize_key( wp_unslash( $_GET['bfes_tpl_preview'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- read-only: shows an editor their own unsaved design (capability and per-user draft below); the key is reduced to a-z0-9.
		if ( '' !== $key && current_user_can( 'edit_others_posts' ) ) {
			$draft = get_transient( 'bfes_tpl_pv_' . get_current_user_id() . '_' . $key );
			if ( is_array( $draft ) ) {
				return $draft;
			}
		}
		$own = (string) get_post_meta( (int) $event_id, self::META, true );
		$t   = '' !== $own ? self::get( $own ) : null;
		return $t ? $t : self::get( self::default_id() );
	}

	/* ------------------------------------------------------------------ front end */

	private static function current() {
		if ( null === self::$current && is_singular( BFES_Events::TYPE ) ) {
			self::$current = self::for_event( get_queried_object_id() );
		}
		return self::$current;
	}

	private static function has_on( array $t, $type ) {
		foreach ( $t['blocks'] as $b ) {
			if ( $b['type'] === $type && $b['on'] ) {
				return true;
			}
		}
		return false;
	}

	public static function body_class( $c ) {
		$t = self::current();
		if ( $t ) {
			$c[] = 'bfes-tpl-' . sanitize_html_class( $t['preset'] );
			if ( self::has_on( $t, 'hero' ) ) {
				$c[] = 'bfes-has-hero'; // The hero has the title: the theme's title and featured image are hidden.
			}
			if ( '' !== $t['style']['bg'] ) {
				$c[] = 'bfes-tpl-bg';
			}
			$id = get_queried_object_id();
			if ( BFES_Events::is_tickets_view() ) {
				$c[] = 'bfes-tickets-view'; // The tickets page has its own heading.
			} elseif ( self::float_wanted( $id, $t ) && ( $ev = BFES_Events::get( $id ) ) && ! $ev['past'] ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
				$c[] = 'bfes-has-float'; // Other floating things (contact card, video) keep clear of the button.
			}
		}
		return $c;
	}

	/** The page background (dark designs) needs to reach outside the content: a small style added after the theme's. */
	public static function head_style() {
		$t = self::current();
		if ( $t && '' !== $t['style']['bg'] ) {
			$bg   = self::css_value( $t['style']['bg'] );
			$text = self::css_value( $t['style']['text'] );
			wp_register_style( 'bfes-tpl-bg', false, array(), BFES_VERSION );
			wp_enqueue_style( 'bfes-tpl-bg' );
			wp_add_inline_style( 'bfes-tpl-bg', 'body.bfes-tpl-bg{background:' . $bg . ';color:' . $text . '}body.bfes-tpl-bg .wp-site-blocks,body.bfes-tpl-bg .site{background:transparent}body.bfes-tpl-bg .has-base-background-color:not(.has-text-color){color:var(--wp--preset--color--contrast,#111)}' );
		}
	}

	/** A colour for CSS: a hex value, or nothing. */
	private static function css_value( $c ) {
		$c = sanitize_hex_color( (string) $c );
		return $c ? $c : 'inherit';
	}

	private static function vars( array $s ) {
		$f = self::fonts();
		$v = array(
			'--bfes-ink'       => $s['text'], // Text and lines of the blocks.
			'--bfes-strong'    => $s['ink'],
			'--bfes-accent'    => $s['accent'],
			'--bfes-accent-ink' => self::readable_on( $s['accent'] ),
			'--bfes-card'      => $s['paper'],
			'--bfes-text'      => $s['text'],
			'--bfes-muted'     => $s['muted'],
			'--bfes-line'      => $s['line'],
			'--bfes-radius'    => (int) $s['radius'] . 'px',
			'--bfes-font-head' => $f[ $s['heading'] ][1],
			'--bfes-font-body' => $f[ $s['body'] ][1],
		);
		$out = '';
		foreach ( $v as $k => $val ) {
			$out .= $k . ':' . $val . ';';
		}
		return $out;
	}

	/** Black or white text on a colour (by its brightness). */
	private static function readable_on( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 6 !== strlen( $hex ) ) {
			return '#1b1214';
		}
		list( $r, $g, $b ) = array_map( 'hexdec', str_split( $hex, 2 ) );
		return ( 0.299 * $r + 0.587 * $g + 0.114 * $b ) > 150 ? '#141414' : '#ffffff';
	}

	/** The event page's content in the template's order. */
	/**
	 * The event page: the hero on top, then (when there is room) the content on the left and the tickets on the
	 * right, staying in view while visitors scroll. On phones the tickets come right after the hero.
	 */
	public static function render( array $ev, $content ) {
		$t    = self::for_event( $ev['id'] );
		if ( ! in_array( 'faq', wp_list_pluck( $t['blocks'], 'type' ), true ) ) { // Saved before the FAQ existed.
			$types = wp_list_pluck( $t['blocks'], 'type' );
			$at    = array_search( 'programme', $types, true );
			array_splice( $t['blocks'], false !== $at ? $at + 1 : count( $t['blocks'] ), 0, array( array( 'type' => 'faq', 'on' => true ) ) );
		}
		$on   = array();
		foreach ( $t['blocks'] as $b ) {
			if ( $b['on'] ) {
				$on[ $b['type'] ][] = $b;
			}
		}
		$hero  = isset( $on['hero'] );
		$top   = '';
		$main  = '';
		$aside = '';
		$count = isset( $on['countdown'] ) ? self::countdown( $ev ) : '';
		foreach ( $t['blocks'] as $b ) {
			if ( ! $b['on'] ) {
				continue;
			}
			if ( 'hero' === $b['type'] ) {
				$top .= self::hero( $ev, $t, $count );
			} elseif ( 'countdown' === $b['type'] ) {
				continue; // In the hero, or on top of the tickets.
			} elseif ( 'tickets' === $b['type'] ) {
				if ( ! self::float_wanted( $ev['id'], $t ) ) {
					$aside .= self::block( $b, $ev, $content, $t );
				}
			} else {
				$main .= self::block( $b, $ev, $content, $t );
			}
		}
		if ( ! $hero && '' !== $count ) {
			if ( '' !== $aside ) {
				$aside = $count . $aside;
			} else {
				$main = $count . $main;
			}
		}
		$s    = $t['style'];
		$body = '' !== $aside
			? '<div class="bfes-tpl__body"><aside class="bfes-tpl__aside"><div class="bfes-tpl__sticky">' . $aside . '</div></aside><div class="bfes-tpl__main">' . $main . '</div></div>'
			: '<div class="bfes-tpl__body is-single"><div class="bfes-tpl__main">' . $main . '</div></div>';
		return '<div class="bfes-tpl bfes-tpl--' . esc_attr( $t['preset'] ) . ( 'wide' === $s['width'] ? ' bfes-tpl--wide' : '' ) . ' bfes-hero--' . esc_attr( $s['hero'] ) . '" style="' . esc_attr( self::vars( $s ) ) . '">' . $top . $body . '</div>'
			. ( self::float_wanted( $ev['id'], $t ) && ! $ev['past'] ? self::float( $ev, $t ) : '' );
	}

	/** Tickets on their own page: the event page shows a floating button instead of the ticket box. */
	private static function float_wanted( $event_id, array $t ) {
		return BFES_Settings::ticket_page() && self::has_on( $t, 'tickets' ) && ! has_shortcode( (string) get_post_field( 'post_content', $event_id ), 'bfes_tickets' );
	}

	/** The floating "Get tickets" button with the lowest and highest price. */
	private static function float( array $ev, array $t ) {
		$range = self::price_range( $ev['id'] );
		if ( '' === $range ) {
			return '';
		}
		return '<div class="bfes-float bfes-tpl--' . esc_attr( $t['preset'] ) . '" style="' . esc_attr( self::vars( $t['style'] ) ) . '"><a class="bfes-float__btn" href="' . esc_url( BFES_Events::tickets_url( $ev['id'] ) ) . '">'
			. '<span class="bfes-float__price">' . esc_html( $range ) . '</span><span class="bfes-float__label">' . esc_html__( 'Get tickets', 'artistlab-event-tickets-check-in' ) . ' <span aria-hidden="true">→</span></span></a></div>';
	}

	/** "19,00 € – 49,00 €", "Free – 49,00 €", "19,00 €" or "Free"; '' when the event has no tickets. */
	private static function price_range( $event_id ) {
		$min = null;
		$max = null;
		$cur = 'EUR';
		foreach ( BFES_Ticket_Types::for_event( $event_id ) as $tt ) {
			$p   = (int) $tt->price_cents;
			$min = null === $min ? $p : min( $min, $p );
			$max = null === $max ? $p : max( $max, $p );
			if ( $p ) {
				$cur = $tt->currency;
			}
		}
		if ( null === $min ) {
			return '';
		}
		$fmt = static function ( $c ) use ( $cur ) { return $c ? BFES_Ticket_Types::money( $c, $cur ) : __( 'Free', 'artistlab-event-tickets-check-in' ); };
		return $min === $max ? $fmt( $min ) : $fmt( $min ) . ' – ' . $fmt( $max );
	}

	/** The tickets page: what, when and where in short, then the ticket box. */
	public static function render_tickets( array $ev ) {
		$t     = self::for_event( $ev['id'] );
		$s     = $t['style'];
		$when  = BFES_Events::when( $ev );
		$img   = get_the_post_thumbnail_url( $ev['id'], 'medium_large' );
		$where = $ev['online'] ? __( 'Online', 'artistlab-event-tickets-check-in' ) : trim( $ev['venue'] . ( '' !== $ev['city'] ? ', ' . $ev['city'] : '' ), ', ' );
		$day   = trim( $when['date'] . ( '' !== $when['time'] ? ', ' . $when['time'] : '' ), ', ' );
		$meta  = array_filter( array( $day, $where ) );
		$head  = '<header class="bfes-tix__head">' . ( $img ? '<img class="bfes-tix__img" src="' . esc_url( $img ) . '" alt="" decoding="async">' : '' )
			. '<div class="bfes-tix__text"><h1 class="bfes-tix__title">' . esc_html( $ev['title'] ) . '</h1>'
			. ( $meta ? '<p class="bfes-tix__meta"><span>' . implode( '</span><span>', array_map( 'esc_html', $meta ) ) . '</span></p>' : '' ) . '</div></header>';
		return '<div class="bfes-tpl bfes-tix bfes-tpl--' . esc_attr( $t['preset'] ) . '" style="' . esc_attr( self::vars( $s ) ) . '">'
			. '<p class="bfes-tix__back"><a href="' . esc_url( $ev['url'] ) . '"><span aria-hidden="true">←</span> ' . esc_html__( 'Event details', 'artistlab-event-tickets-check-in' ) . '</a></p>'
			. $head . BFES_Frontend::dates_html( $ev, true ) . BFES_Frontend::tickets_html( $ev['id'] ) . BFES_Frontend::terms_html( $ev ) . '</div>';
	}

	private static function countdown( array $ev ) {
		if ( ! $ev['start'] || $ev['start']->getTimestamp() < time() ) {
			return '';
		}
		return '<p class="bfes-countdown" data-countdown="' . (int) $ev['start']->getTimestamp() . '" aria-live="off"><span class="bfes-countdown__label">' . esc_html__( 'Starts in', 'artistlab-event-tickets-check-in' ) . '</span> <strong data-countdown-text>' . esc_html( human_time_diff( time(), $ev['start']->getTimestamp() ) ) . '</strong></p>';
	}

	private static function block( array $b, array $ev, $content, array $t ) {
		switch ( $b['type'] ) {
			case 'hero':
				return self::hero( $ev, $t );
			case 'countdown':
				return self::countdown( $ev );
			case 'details':
				return BFES_Frontend::details_html( $ev ) . BFES_Frontend::dates_html( $ev );
			case 'description':
				return '' !== trim( $content ) ? '<div class="bfes-description">' . $content . '</div>' : '';
			case 'tickets':
				return has_shortcode( (string) get_post_field( 'post_content', $ev['id'] ), 'bfes_tickets' ) ? '' : BFES_Frontend::tickets_html( $ev['id'] );
			case 'video':
				return BFES_Frontend::video_html( $ev );
			case 'gallery':
				$g = BFES_Frontend::photos_html( $ev['gallery'], __( 'Photos', 'artistlab-event-tickets-check-in' ), 'bfes-gallery--event' );
				return '' !== $g && ! empty( $b['cols'] ) ? str_replace( 'class="bfes-photos', 'style="--bfes-cols:' . (int) $b['cols'] . '" class="bfes-photos', $g ) : $g;
			case 'programme':
				return BFES_Frontend::programme_html( $ev );
			case 'faq':
				return BFES_Frontend::faq_html( $ev );
			case 'speakers':
			case 'organisers':
				return BFES_Settings::show( 'speakers' ) ? BFES_People::event_section( $ev['id'], $b['type'] ) : '';
			case 'venue':
				return BFES_Frontend::venue_html( $ev );
			case 'terms':
				return BFES_Frontend::terms_html( $ev );
			case 'text':
				return '' === trim( ( $b['title'] ?? '' ) . wp_strip_all_tags( $b['body'] ?? '' ) ) ? '' : '<section class="bfes-text">' . ( '' !== ( $b['title'] ?? '' ) ? '<h2 class="bfes-text__title">' . esc_html( $b['title'] ) . '</h2>' : '' ) . wp_kses_post( wpautop( $b['body'] ?? '' ) ) . '</section>';
		}
		return '';
	}

	/** "from 12,00 €", "Free", "Free, or from 19,00 €", or '' when nothing is on sale. */
	private static function price_from( $event_id ) {
		$free = false;
		$paid = null;
		$cur  = 'EUR';
		foreach ( BFES_Ticket_Types::for_event( $event_id ) as $tt ) {
			if ( 0 === (int) $tt->price_cents ) {
				$free = true;
			} elseif ( null === $paid || (int) $tt->price_cents < $paid ) {
				$paid = (int) $tt->price_cents;
				$cur  = $tt->currency;
			}
		}
		if ( null === $paid ) {
			return $free ? __( 'Free', 'artistlab-event-tickets-check-in' ) : '';
		}
		$from = BFES_Ticket_Types::money( $paid, $cur );
		/* translators: %s: lowest price. */
		return $free ? sprintf( __( 'Free, or from %s', 'artistlab-event-tickets-check-in' ), $from ) : sprintf( __( 'from %s', 'artistlab-event-tickets-check-in' ), $from );
	}

	private static function hero( array $ev, array $t, $countdown = '' ) {
		$when  = BFES_Events::when( $ev );
		$img   = get_the_post_thumbnail_url( $ev['id'], 'full' );
		$where = $ev['online'] ? __( 'Online', 'artistlab-event-tickets-check-in' ) : trim( $ev['venue'] . ( '' !== $ev['city'] ? ', ' . $ev['city'] : '' ), ', ' );
		$price = self::price_from( $ev['id'] );
		$day   = trim( $when['date'] . ( '' !== $when['time'] ? ', ' . $when['time'] : '' ), ', ' );
		$meta  = array_filter( array( $day, $where ) );
		$cta   = $ev['past'] ? '<span class="bfes-hero__over">' . esc_html__( 'This event is over', 'artistlab-event-tickets-check-in' ) . '</span>' : '<a class="bfes-btn bfes-hero__cta" href="' . esc_url( BFES_Frontend::tickets_href( $ev['id'] ) ) . '">' . esc_html__( 'Get tickets', 'artistlab-event-tickets-check-in' ) . '</a>';
		$text  = '<div class="bfes-hero__text"><h1 class="bfes-hero__title">' . esc_html( $ev['title'] ) . '</h1>'
			. ( $meta ? '<p class="bfes-hero__meta"><span>' . implode( '</span><span>', array_map( 'esc_html', $meta ) ) . '</span></p>' : '' )
			. '<p class="bfes-hero__actions">' . $cta . ( '' !== $price && ! $ev['past'] ? '<span class="bfes-hero__price">' . esc_html( $price ) . '</span>' : '' ) . '</p>'
			. $countdown . '</div>';
		$style = 'full' === $t['style']['hero'] && $img ? ' style="background-image:url(' . esc_url( $img ) . ')"' : '';
		$media = in_array( $t['style']['hero'], array( 'split', 'stage' ), true ) && $img ? '<div class="bfes-hero__media"><img src="' . esc_url( $img ) . '" alt="" loading="eager" decoding="async" fetchpriority="high"></div>' : '';
		return '<header class="bfes-hero' . ( $img ? ' has-image' : '' ) . '"' . $style . '>' . $text . $media . '</header>';
	}

	/* ------------------------------------------------------------------ preview (template editor) */

	public static function routes() {
		register_rest_route( BFES_Rest::NS, '/templates/preview', array(
			'methods'             => 'POST',
			'permission_callback' => static function () { return current_user_can( 'manage_options' ); },
			'callback'            => static function ( WP_REST_Request $r ) {
				$t   = self::sanitize( (array) $r->get_json_params() );
				$key = substr( md5( wp_json_encode( $t ) . get_current_user_id() ), 0, 12 );
				set_transient( 'bfes_tpl_pv_' . get_current_user_id() . '_' . $key, $t, 5 * MINUTE_IN_SECONDS );
				$event = (int) $r['event'];
				$url   = $event ? get_permalink( $event ) : '';
				return array( 'key' => $key, 'url' => $url ? add_query_arg( array( 'bfes_tpl_preview' => $key ), $url ) : '' );
			},
		) );
	}
}
