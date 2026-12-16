<?php
/**
 * The event editor: an "Event details" box (start and end in the event's time zone, venue, address, city, online,
 * organiser) and a "Tickets" box (one row per ticket type: name, price, stock, sale window, limits, with sold and
 * reserved shown). The events list shows the date and tickets sold.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Event_Editor {

	const NONCE = 'bfes_event_editor';

	public function register() {
		add_action( 'add_meta_boxes_' . BFES_Events::TYPE, array( $this, 'boxes' ) );
		add_action( 'save_post_' . BFES_Events::TYPE, array( $this, 'save' ), 10, 2 );
		add_filter( 'manage_' . BFES_Events::TYPE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . BFES_Events::TYPE . '_posts_custom_column', array( $this, 'column' ), 10, 2 );
	}

	public function boxes() {
		add_meta_box( 'bfes-details', __( 'Event details', 'artistlab-event-tickets-check-in' ), array( $this, 'details_box' ), BFES_Events::TYPE, 'normal', 'high' );
		add_meta_box( 'bfes-tickets', __( 'Tickets', 'artistlab-event-tickets-check-in' ), array( $this, 'tickets_box' ), BFES_Events::TYPE, 'normal', 'high' );
	}

	public function details_box( WP_Post $post ) {
		wp_nonce_field( self::NONCE, '_bfes_nonce' );
		$tz    = BFES_Events::timezone( $post->ID );
		$start = (int) get_post_meta( $post->ID, '_bfes_start', true );
		$end   = (int) get_post_meta( $post->ID, '_bfes_end', true );
		$local = static function ( $ts ) use ( $tz ) { return $ts ? ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( 'Y-m-d\TH:i' ) : ''; };
		$val   = static function ( $key ) use ( $post ) { return esc_attr( (string) get_post_meta( $post->ID, $key, true ) ); };
		$zones = '';
		foreach ( array_unique( array_merge( array( $tz->getName(), wp_timezone_string() ), DateTimeZone::listIdentifiers( DateTimeZone::EUROPE ), DateTimeZone::listIdentifiers( DateTimeZone::ASIA ), DateTimeZone::listIdentifiers( DateTimeZone::AMERICA ) ) ) as $z ) {
			if ( false === strpos( $z, '/' ) && 'UTC' !== $z ) {
				continue;
			}
			$zones .= '<option value="' . esc_attr( $z ) . '"' . selected( $z, $tz->getName(), false ) . '>' . esc_html( $z ) . '</option>';
		}
		echo '<table class="form-table" role="presentation">'
			. '<tr><th><label for="bfes-start">' . esc_html__( 'Starts', 'artistlab-event-tickets-check-in' ) . '</label></th><td><input type="datetime-local" id="bfes-start" name="bfes[start]" value="' . esc_attr( $local( $start ) ) . '" required> '
			. '<label>' . esc_html__( 'Ends', 'artistlab-event-tickets-check-in' ) . ' <input type="datetime-local" name="bfes[end]" value="' . esc_attr( $local( $end ) ) . '"></label>'
			. '<p class="description">' . esc_html__( 'In the event\'s time zone. Without an end, the event counts as ending 4 hours after it starts.', 'artistlab-event-tickets-check-in' ) . '</p></td></tr>'
			. '<tr><th><label for="bfes-tz">' . esc_html__( 'Time zone', 'artistlab-event-tickets-check-in' ) . '</label></th><td><select id="bfes-tz" name="bfes[tz]">' . $zones . '</select></td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<tr><th><label for="bfes-venue">' . esc_html__( 'Venue', 'artistlab-event-tickets-check-in' ) . '</label></th><td><input id="bfes-venue" class="regular-text" name="bfes[venue]" value="' . $val( '_bfes_venue' ) . '" placeholder="Surprise Club &amp; Disco"></td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<tr><th><label for="bfes-address">' . esc_html__( 'Address', 'artistlab-event-tickets-check-in' ) . '</label></th><td><input id="bfes-address" class="large-text" name="bfes[address]" value="' . $val( '_bfes_address' ) . '" placeholder="Potsdamer Str. 151, 10783 Berlin"></td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<tr><th><label for="bfes-city">' . esc_html__( 'City', 'artistlab-event-tickets-check-in' ) . '</label></th><td><input id="bfes-city" class="regular-text" name="bfes[city]" value="' . $val( '_bfes_city' ) . '" placeholder="Berlin"><p class="description">' . esc_html__( 'Used by the city filter of event lists.', 'artistlab-event-tickets-check-in' ) . '</p></td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<tr><th>' . esc_html__( 'Online', 'artistlab-event-tickets-check-in' ) . '</th><td><label><input type="checkbox" name="bfes[online]" value="1"' . checked( (bool) get_post_meta( $post->ID, '_bfes_online', true ), true, false ) . '> ' . esc_html__( 'This is an online event', 'artistlab-event-tickets-check-in' ) . '</label></td></tr>'
			. '<tr><th><label for="bfes-org">' . esc_html__( 'Organiser', 'artistlab-event-tickets-check-in' ) . '</label></th><td><input id="bfes-org" class="regular-text" name="bfes[organiser]" value="' . $val( '_bfes_organiser' ) . '"></td></tr>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '</table>';
	}

	public function tickets_box( WP_Post $post ) {
		$tz    = BFES_Events::timezone( $post->ID );
		$rows  = BFES_Ticket_Types::for_event( $post->ID );
		$row   = static function ( $i, $r ) use ( $tz ) {
			$f = static function ( $name, $value, $attrs = '' ) use ( $i ) {
				return '<input name="bfes_tickets[' . esc_attr( $i ) . '][' . esc_attr( $name ) . ']" value="' . esc_attr( (string) $value ) . '" ' . $attrs . '>';
			};
			return '<tr class="bfes-ticket-row">'
				. '<td>' . ( $r ? $f( 'id', $r->id, 'type="hidden"' ) : '' ) . $f( 'name', $r ? $r->name : '', 'class="widefat" placeholder="' . esc_attr__( 'Early bird', 'artistlab-event-tickets-check-in' ) . '"' )
				. '<textarea name="bfes_tickets[' . esc_attr( $i ) . '][description]" class="widefat" rows="1" placeholder="' . esc_attr__( 'Short note (optional)', 'artistlab-event-tickets-check-in' ) . '">' . esc_textarea( $r ? (string) $r->description : '' ) . '</textarea></td>'
				. '<td>' . $f( 'price', $r ? number_format( $r->price_cents / 100, 2, '.', '' ) : '', 'type="number" min="0" step="0.01" style="width:90px"' ) . '</td>'
				. '<td>' . $f( 'capacity', $r && null !== $r->capacity ? (int) $r->capacity : '', 'type="number" min="0" step="1" style="width:80px" placeholder="∞"' ) . '</td>'
				. '<td>' . $f( 'sale_start', $r ? BFES_Ticket_Types::local( $r->sale_start, $tz ) : '', 'type="datetime-local"' ) . '<br>' . $f( 'sale_end', $r ? BFES_Ticket_Types::local( $r->sale_end, $tz ) : '', 'type="datetime-local"' ) . '</td>'
				. '<td>' . $f( 'min', $r ? (int) $r->min_per_order : 1, 'type="number" min="1" max="100" style="width:60px"' ) . ' – ' . $f( 'max', $r ? (int) $r->max_per_order : 10, 'type="number" min="1" max="100" style="width:60px"' ) . '</td>'
				. '<td>' . ( $r ? esc_html( sprintf( /* translators: 1: sold, 2: reserved */ __( '%1$d sold, %2$d reserved', 'artistlab-event-tickets-check-in' ), $r->sold, $r->held ) ) : '–' ) . '</td>'
				. '<td><button type="button" class="button-link bfes-remove" aria-label="' . esc_attr__( 'Remove this ticket type', 'artistlab-event-tickets-check-in' ) . '">×</button></td></tr>';
		};
		echo '<table class="widefat striped" id="bfes-ticket-table"><thead><tr><th>' . esc_html__( 'Ticket type', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Price (€)', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Stock', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'On sale from / until', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Per order', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Sales', 'artistlab-event-tickets-check-in' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $i => $r ) {
			echo $row( $i, $r ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		}
		if ( ! $rows ) {
			echo $row( 0, null ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table><p><button type="button" class="button" id="bfes-add">' . esc_html__( 'Add ticket type', 'artistlab-event-tickets-check-in' ) . '</button></p>'
			. '<p class="description">' . esc_html__( 'Empty stock = no limit. Price 0 = free. A ticket type that has sales is hidden instead of deleted, so its tickets stay valid. Stock can\'t go below what is sold and reserved.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<template id="bfes-row-template">' . $row( '__i__', null ) . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput
		bfes_inline_script(
			'ticket-table',
			'(function(){var t=document.getElementById("bfes-ticket-table");if(!t){return;}t=t.tBodies[0];var n=' . (int) max( count( $rows ), 1 ) . ';'
			. 'document.getElementById("bfes-add").addEventListener("click",function(){var h=document.getElementById("bfes-row-template").innerHTML.replace(/__i__/g,String(n++));t.insertAdjacentHTML("beforeend",h);});'
			. 't.addEventListener("click",function(e){if(e.target.classList.contains("bfes-remove")){e.target.closest("tr").remove();}});})();'
		);
	}

	public function save( $post_id, WP_Post $post ) {
		if ( BFES_Recurring::busy() ) {
			return; // A series writing its dates: they are not this form's.
		}
		// One check per line, each ending the save on its own: the nonce first, then the rest.
		if ( ! isset( $_POST['_bfes_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_bfes_nonce'] ) ), self::NONCE ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$in      = isset( $_POST['bfes'] ) && is_array( $_POST['bfes'] ) ? map_deep( wp_unslash( $_POST['bfes'] ), 'sanitize_textarea_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by map_deep().
		$tickets = isset( $_POST['bfes_tickets'] ) && is_array( $_POST['bfes_tickets'] ) ? map_deep( wp_unslash( $_POST['bfes_tickets'] ), 'sanitize_textarea_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by map_deep().
		self::save_fields( $post_id, $in, $tickets );
		do_action( 'bfes_event_saved', $post_id );
	}

	/**
	 * Saves an event's details and ticket types (used by this box and by the ArtistLab Event Tickets event screen).
	 *
	 * @param array $in      { start, end (local "Y-m-d H:i"), tz, venue, address, city, organiser, online }
	 * @param array $tickets Rows for BFES_Ticket_Types::save_for_event().
	 */
	public static function save_fields( $post_id, array $in, array $tickets ) {
		$tz_name = isset( $in['tz'] ) && in_array( $in['tz'], DateTimeZone::listIdentifiers(), true ) ? $in['tz'] : wp_timezone_string();
		try {
			$tz = new DateTimeZone( $tz_name );
		} catch ( Exception $e ) {
			$tz      = new DateTimeZone( 'UTC' );
			$tz_name = 'UTC';
		}
		$start = self::timestamp( $in['start'] ?? '', $tz );
		$end   = self::timestamp( $in['end'] ?? '', $tz );
		if ( $start && ( ! $end || $end < $start ) ) {
			$end = $start + 4 * HOUR_IN_SECONDS;
		}
		update_post_meta( $post_id, '_bfes_tz', $tz_name );
		update_post_meta( $post_id, '_bfes_start', $start );
		update_post_meta( $post_id, '_bfes_end', $end );
		foreach ( array( 'venue', 'address', 'city', 'organiser' ) as $k ) {
			update_post_meta( $post_id, '_bfes_' . $k, sanitize_text_field( (string) ( $in[ $k ] ?? '' ) ) );
		}
		update_post_meta( $post_id, '_bfes_online', ! empty( $in['online'] ) );
		BFES_Ticket_Types::save_for_event( $post_id, array_values( array_filter( $tickets, 'is_array' ) ), $tz );
	}

	public static function timestamp( $local, DateTimeZone $tz ) {
		$local = trim( str_replace( 'T', ' ', (string) $local ) );
		$d     = '' !== $local ? DateTimeImmutable::createFromFormat( 'Y-m-d H:i', substr( $local, 0, 16 ), $tz ) : false;
		return $d ? $d->getTimestamp() : 0;
	}

	public function columns( $cols ) {
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'title' === $k ) {
				$out['bfes_when']  = __( 'When', 'artistlab-event-tickets-check-in' );
				$out['bfes_sales'] = __( 'Tickets sold', 'artistlab-event-tickets-check-in' );
			}
		}
		return $out;
	}

	public function column( $col, $post_id ) {
		if ( 'bfes_when' === $col ) {
			$ev   = BFES_Events::get( $post_id );
			$when = $ev ? BFES_Events::when( $ev ) : array( 'date' => '', 'time' => '' );
			echo esc_html( trim( $when['date'] . ' ' . $when['time'] ) ) . ( $ev && $ev['past'] ? ' <em>(' . esc_html__( 'past', 'artistlab-event-tickets-check-in' ) . ')</em>' : '' );
		} elseif ( 'bfes_sales' === $col ) {
			$sold = 0;
			$cap  = 0;
			$open = false;
			foreach ( BFES_Ticket_Types::for_event( $post_id, true ) as $r ) {
				$sold += (int) $r->sold;
				if ( null === $r->capacity ) {
					$open = true;
				} else {
					$cap += (int) $r->capacity;
				}
			}
			echo esc_html( $open ? (string) $sold : $sold . ' / ' . $cap );
		}
	}
}
