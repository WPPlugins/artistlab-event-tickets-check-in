<?php
/**
 * "Add to calendar": a Google Calendar link and a calendar file (.ics, for Apple Calendar, Outlook and others).
 *
 *   /?bfes_ics=<event id>   the event's calendar file (published events only; the online link is never in it,
 *                           it comes with the ticket)
 *   event page              an "Add to calendar" button under the details
 *   confirmation, emails    the same links; the ticket email has the .ics attached, so mail apps offer it directly
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Calendar {

	public function register() {
		add_filter( 'query_vars', static function ( $vars ) { $vars[] = 'bfes_ics'; return $vars; } );
		add_action( 'template_redirect', array( __CLASS__, 'serve' ), 1 );
	}

	/** @return array { google, ics } or array() for events without a start or already over. */
	public static function links( $ev ) {
		if ( ! $ev || ! $ev['start'] || $ev['past'] ) {
			return array();
		}
		$fmt  = static function ( $d ) { return $d->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' ); };
		$end  = $ev['end'] && $ev['end'] > $ev['start'] ? $ev['end'] : $ev['start']->modify( '+2 hours' );
		$args = array(
			'action'   => 'TEMPLATE',
			'text'     => $ev['title'],
			'dates'    => $fmt( $ev['start'] ) . '/' . $fmt( $end ),
			'details'  => $ev['url'],
			'location' => self::where( $ev ),
			'ctz'      => $ev['tz'],
		);
		return array(
			'google' => 'https://calendar.google.com/calendar/render?' . http_build_query( array_filter( $args ), '', '&', PHP_QUERY_RFC3986 ),
			'ics'    => add_query_arg( 'bfes_ics', (int) $ev['id'], home_url( '/' ) ),
		);
	}

	private static function where( $ev ) {
		if ( 'online' === $ev['mode'] ) {
			return __( 'Online', 'artistlab-event-tickets-check-in' );
		}
		return implode( ', ', array_filter( array( $ev['venue'], $ev['address'], $ev['address'] && false !== stripos( $ev['address'], $ev['city'] ) ? '' : $ev['city'] ) ) );
	}

	/** The calendar file (RFC 5545). */
	public static function ics( $ev ) {
		$esc  = static function ( $s ) { return preg_replace( "/\r\n|\r|\n/", '\\n', addcslashes( (string) $s, ',;\\' ) ); };
		$fold = static function ( $line ) { // Lines of at most 75 bytes, continued with a space.
			$out = '';
			while ( strlen( $line ) > 75 ) {
				$cut = 75;
				while ( $cut > 0 && ( ord( $line[ $cut ] ) & 0xC0 ) === 0x80 ) { // Never inside a UTF-8 character.
					$cut--;
				}
				$out .= substr( $line, 0, $cut ) . "\r\n ";
				$line = substr( $line, $cut );
			}
			return $out . $line . "\r\n";
		};
		$utc   = static function ( $d ) { return $d->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' ); };
		$end   = $ev['end'] && $ev['end'] > $ev['start'] ? $ev['end'] : $ev['start']->modify( '+2 hours' );
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$desc  = trim( wp_strip_all_tags( (string) get_the_excerpt( $ev['id'] ) ) );
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//ArtistLab Event Tickets//' . $esc( get_bloginfo( 'name' ) ) . '//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:event-' . (int) $ev['id'] . '@' . $host,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . $utc( $ev['start'] ),
			'DTEND:' . $utc( $end ),
			'SUMMARY:' . $esc( $ev['title'] ),
			'DESCRIPTION:' . $esc( trim( $desc . "\n\n" . $ev['url'] ) ),
			'LOCATION:' . $esc( self::where( $ev ) ),
			'URL:' . $ev['url'],
			'STATUS:CONFIRMED',
			'END:VEVENT',
			'END:VCALENDAR',
		);
		return implode( '', array_map( $fold, $lines ) );
	}

	/** ?bfes_ics=ID: the .ics file of a published event (public, like the event page; not for password-protected events). */
	public static function serve() {
		$id = absint( get_query_var( 'bfes_ics' ) );
		if ( ! $id ) {
			return;
		}
		$ev = BFES_Events::get( $id );
		if ( ! $ev || 'publish' !== get_post_status( $id ) || post_password_required( $id ) || ! $ev['start'] ) {
			status_header( 404 );
			exit;
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . ( sanitize_title( $ev['title'] ) ?: 'event' ) . '.ics"' );
		echo self::ics( $ev ); // phpcs:ignore WordPress.Security.EscapeOutput -- a calendar file, escaped for its own format.
		exit;
	}

	/** A temporary .ics file for an email attachment ('' when there is none). Delete it after sending. */
	public static function temp_file( $ev ) {
		if ( ! $ev || ! $ev['start'] || $ev['past'] ) {
			return '';
		}
		$dir  = trailingslashit( get_temp_dir() ) . 'bfes-ics-' . wp_generate_password( 12, false );
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		$file = $dir . '/' . ( sanitize_title( $ev['title'] ) ?: 'event' ) . '.ics';
		return false !== file_put_contents( $file, self::ics( $ev ) ) ? $file : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public static function remove_temp( $file ) {
		if ( $file && false !== strpos( $file, 'bfes-ics-' ) && is_file( $file ) ) {
			wp_delete_file( $file );
			@rmdir( dirname( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
	}

	/** The button on the event page. */
	public static function button( $ev ) {
		$l = self::links( $ev );
		if ( ! $l ) {
			return '';
		}
		return '<details class="bfes-cal"><summary class="bfes-cal__btn"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15" rx="3" fill="none" stroke="currentColor" stroke-width="1.7"/><path d="M3.5 10h17M8 3v4M16 3v4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>' . esc_html__( 'Add to calendar', 'artistlab-event-tickets-check-in' ) . '</summary>'
			. '<div class="bfes-cal__menu"><a href="' . esc_url( $l['google'] ) . '" target="_blank" rel="noopener">Google Calendar</a><a href="' . esc_url( $l['ics'] ) . '">' . esc_html__( 'Apple Calendar, Outlook (.ics)', 'artistlab-event-tickets-check-in' ) . '</a></div></details>';
	}
}
