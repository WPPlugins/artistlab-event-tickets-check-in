<?php
/**
 * Dashboard → Help: three "Start here" guides and guides by topic, linking to the documentation on artist-lab.com.
 * A guide shows "Watch video" only when it has a video; videos can be added here or with the bfes_help_guides filter.
 *
 * @package ArtistLab_Event_Tickets
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_Help {

	const DOCS = 'https://artist-lab.com/docs/';

	/**
	 * The guides: 'start' (three steps) and 'topics' (columns of links). Each guide: title, doc (slug on artist-lab.com/docs/),
	 * video (a URL, or ''), and for the start steps a short text.
	 *
	 * @return array
	 */
	public static function guides() {
		$g = static function ( $title, $doc, $text = '', $video = '' ) {
			return array( 'title' => $title, 'doc' => $doc, 'text' => $text, 'video' => $video );
		};
		$guides = array(
			'start'  => array(
				$g( __( 'Create your first event', 'artistlab-event-tickets-check-in' ), 'first-event', __( 'Title, date, place and tickets on one screen, then publish. Your event page and checkout are ready straight away.', 'artistlab-event-tickets-check-in' ) ),
				$g( __( 'Set up Stripe', 'artistlab-event-tickets-check-in' ), 'stripe', __( 'Connect Stripe to sell paid tickets: cards, Apple Pay, Google Pay and more. Free events work without it.', 'artistlab-event-tickets-check-in' ) ),
				$g( __( 'Scan tickets at the door', 'artistlab-event-tickets-check-in' ), 'scanner', __( 'Check guests in with a phone camera, see who is still missing and give door staff their own login.', 'artistlab-event-tickets-check-in' ) ),
			),
			'topics' => array(
				array(
					'title'  => __( 'Tickets & guests', 'artistlab-event-tickets-check-in' ),
					'icon'   => 'ticket',
					'guides' => array(
						$g( __( 'Ticket types, stock and sale dates', 'artistlab-event-tickets-check-in' ), 'tickets' ),
						$g( __( 'QR tickets and the ticket page', 'artistlab-event-tickets-check-in' ), 'qr-tickets' ),
						$g( __( 'Waiting list for sold-out tickets', 'artistlab-event-tickets-check-in' ), 'waiting-list' ),
						$g( __( 'Refunds and cancellations', 'artistlab-event-tickets-check-in' ), 'refunds' ),
						$g( __( 'Attendee list and export', 'artistlab-event-tickets-check-in' ), 'attendees' ),
					),
				),
				array(
					'title'  => __( 'Event pages', 'artistlab-event-tickets-check-in' ),
					'icon'   => 'layout',
					'guides' => array(
						$g( __( 'The event editor', 'artistlab-event-tickets-check-in' ), 'event-editor' ),
						$g( __( 'Programme (running order)', 'artistlab-event-tickets-check-in' ), 'programme' ),
						$g( __( 'Photos, videos and venue photos', 'artistlab-event-tickets-check-in' ), 'photos-videos' ),
						$g( __( 'Blocks, Elementor widgets and shortcodes', 'artistlab-event-tickets-check-in' ), 'blocks-elementor' ),
						$g( __( 'Add to calendar and link previews', 'artistlab-event-tickets-check-in' ), 'calendar-previews' ),
					),
				),
				array(
					'title'  => __( 'Check-in & emails', 'artistlab-event-tickets-check-in' ),
					'icon'   => 'check',
					'guides' => array(
						$g( __( 'Door staff logins', 'artistlab-event-tickets-check-in' ), 'door-staff' ),
						$g( __( 'My tickets for buyers', 'artistlab-event-tickets-check-in' ), 'my-tickets' ),
						$g( __( 'Make sure emails arrive', 'artistlab-event-tickets-check-in' ), 'email-delivery' ),
						$g( __( 'Currency and VAT', 'artistlab-event-tickets-check-in' ), 'currency-vat' ),
						$g( __( 'Add speakers and organisers', 'artistlab-event-tickets-check-in' ), 'add-people' ),
					),
				),
				array(
					'title'  => __( 'Setup & troubleshooting', 'artistlab-event-tickets-check-in' ),
					'icon'   => 'tools',
					'guides' => array(
						$g( __( 'Settings overview', 'artistlab-event-tickets-check-in' ), 'settings-overview' ),
						$g( __( 'Move from Eventin', 'artistlab-event-tickets-check-in' ), 'import-eventin' ),
						$g( __( 'My event does not show up', 'artistlab-event-tickets-check-in' ), 'event-not-visible' ),
						$g( __( 'Times are wrong by one or two hours', 'artistlab-event-tickets-check-in' ), 'wrong-times' ),
						$g( __( 'Give your developer or support access safely', 'artistlab-event-tickets-check-in' ), 'support-access' ),
					),
				),
			),
		);
		/**
		 * Filters the Help guides on the dashboard (for example to add video links).
		 *
		 * @param array $guides 'start' and 'topics', see above.
		 */
		return apply_filters( 'bfes_help_guides', $guides );
	}

	/** Small line icons (inline SVG, no icon font needed). */
	private static function icon( $name ) {
		$paths = array(
			'book'     => '<path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5z"/><path d="M4 20.5A2.5 2.5 0 0 0 6.5 23H20v-5"/>',
			'play'     => '<circle cx="12" cy="12" r="9"/><path d="m10 8.5 5.5 3.5-5.5 3.5z" fill="currentColor"/>',
			'doc'      => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h6"/>',
			'ticket'   => '<path d="M3 8a2 2 0 0 0 0 4v0a2 2 0 0 1 0 4v2h18v-2a2 2 0 0 1 0-4 2 2 0 0 0 0-4V6H3z"/><path d="M14 6v12" stroke-dasharray="2 2"/>',
			'layout'   => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M9 9v11"/>',
			'check'    => '<circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.8 2.8L16.5 9.5"/>',
			'tools'    => '<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3.5 17.5a1.4 1.4 0 0 0 2 2l5.8-5.8a4 4 0 0 0 5.4-5.4l-2.4 2.4-2.1-.6-.6-2.1z"/>',
		);
		return '<svg class="bfes-help__ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . ( $paths[ $name ] ?? $paths['book'] ) . '</svg>';
	}

	private static function doc_url( array $g ) {
		return self::DOCS . rawurlencode( (string) $g['doc'] ) . '/';
	}

	private static function new_tab() {
		return '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'artistlab-event-tickets-check-in' ) . '</span>';
	}

	/** The tags the Help section uses (for wp_kses on the way out), the icons' SVG included. */
	private static function allowed() {
		$svg = array( 'class' => true, 'viewbox' => true, 'aria-hidden' => true, 'focusable' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true );
		$sh  = array( 'd' => true, 'fill' => true, 'stroke-dasharray' => true, 'cx' => true, 'cy' => true, 'r' => true, 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true );
		return array(
			'section' => array( 'class' => true, 'aria-labelledby' => true ),
			'div'     => array( 'class' => true ),
			'h2'      => array( 'id' => true ),
			'h3'      => array( 'class' => true ),
			'h4'      => array(),
			'p'       => array( 'class' => true ),
			'ol'      => array( 'class' => true ),
			'ul'      => array(),
			'li'      => array( 'class' => true ),
			'a'       => array( 'class' => true, 'href' => true, 'target' => true, 'rel' => true, 'title' => true ),
			'span'    => array( 'class' => true ),
			'svg'     => $svg,
			'path'    => $sh,
			'circle'  => $sh,
			'rect'    => $sh,
		);
	}

	public static function render() {
		$guides = self::guides();
		$h      = '<section class="bfes-help" aria-labelledby="bfes-help-title"><div class="bfes-help__head"><div><h2 id="bfes-help-title">' . esc_html__( 'Help', 'artistlab-event-tickets-check-in' ) . '</h2><p>' . esc_html__( 'Step-by-step guides for every part of ArtistLab Event Tickets.', 'artistlab-event-tickets-check-in' ) . '</p></div>'
			. '<a class="bfes-help__all" href="' . esc_url( self::DOCS ) . '" target="_blank" rel="noopener">' . self::icon( 'book' ) . esc_html__( 'All guides', 'artistlab-event-tickets-check-in' ) . self::new_tab() . '</a></div>';

		$h .= '<h3 class="bfes-help__sub">' . esc_html__( 'Start here', 'artistlab-event-tickets-check-in' ) . '</h3><ol class="bfes-help__start">';
		foreach ( array_slice( (array) $guides['start'], 0, 3 ) as $g ) {
			$h .= '<li class="bfes-help__step"><h4>' . esc_html( $g['title'] ) . '</h4><p>' . esc_html( $g['text'] ) . '</p><p class="bfes-help__acts">';
			if ( '' !== $g['video'] ) {
				$h .= '<a class="bfes-btn-ink" href="' . esc_url( $g['video'] ) . '" target="_blank" rel="noopener">' . self::icon( 'play' ) . esc_html__( 'Watch video', 'artistlab-event-tickets-check-in' ) . self::new_tab() . '</a>';
			}
			$h .= '<a class="' . esc_attr( '' !== $g['video'] ? 'bfes-help__read' : 'bfes-btn-line' ) . '" href="' . esc_url( self::doc_url( $g ) ) . '" target="_blank" rel="noopener">' . self::icon( 'doc' ) . esc_html__( 'Read guide', 'artistlab-event-tickets-check-in' ) . self::new_tab() . '</a></p></li>';
		}
		$h .= '</ol>';

		$h .= '<h3 class="bfes-help__sub">' . esc_html__( 'Guides by topic', 'artistlab-event-tickets-check-in' ) . '</h3><div class="bfes-help__topics">';
		foreach ( (array) $guides['topics'] as $t ) {
			$h .= '<div class="bfes-help__topic"><h4>' . self::icon( (string) ( $t['icon'] ?? 'book' ) ) . esc_html( $t['title'] ) . '</h4><ul>';
			foreach ( (array) $t['guides'] as $g ) {
				$h .= '<li><a href="' . esc_url( self::doc_url( $g ) ) . '" target="_blank" rel="noopener">' . esc_html( $g['title'] ) . self::new_tab() . '</a>';
				if ( '' !== $g['video'] ) {
					/* translators: %s: guide title. */
					$label = sprintf( __( 'Watch video: %s', 'artistlab-event-tickets-check-in' ), $g['title'] );
					$h    .= '<a class="bfes-help__play" href="' . esc_url( $g['video'] ) . '" target="_blank" rel="noopener" title="' . esc_attr__( 'Watch video', 'artistlab-event-tickets-check-in' ) . '">' . self::icon( 'play' ) . '<span class="screen-reader-text">' . esc_html( $label ) . '</span></a>';
				}
				$h .= '</li>';
			}
			$h .= '</ul></div>';
		}
		$h .= '</div></section>';
		echo wp_kses( $h, self::allowed() );
	}
}
