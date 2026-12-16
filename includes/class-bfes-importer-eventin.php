<?php
/**
 * Importer from Eventin (Themewinter): events, ticket variations, attendees and orders, categories, pictures.
 * Reads Eventin's data straight from the database, so it works with Eventin switched off. Nothing is sent to buyers.
 *
 *   events      post type "etn": title, text, excerpt, picture, status, categories (etn_category), date and time
 *               (etn_start_date / etn_start_time, etn_end_date / etn_end_time, etn_event_timezone), place
 *               (etn_event_location: text or { address }), ticket variations (etn_ticket_variations)
 *   attendees   post type "etn-attendee": etn_name, etn_email, etn_phone, etn_event_id, eventin_order_id,
 *               ticket_name, etn_status (success = paid), etn_attendeee_ticket_status (used = checked in)
 *   orders      attendees with the same eventin_order_id become one order; the buyer comes from the Eventin order
 *               (post type "etn-order": customer_email, customer_fname, customer_lname) or the first attendee
 *
 * Every imported event remembers where it came from (_bfes_eventin_id), so running it again adds only what is new.
 * Old event addresses can send visitors to the new pages (301).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Importer_Eventin {

	const FROM     = '_bfes_eventin_id';
	const REDIRECT = 'bfes_eventin_redirects';

	public function register() {
		add_action( 'template_redirect', array( __CLASS__, 'redirect_old' ), 0 );
	}

	/** Eventin events in the database (published, drafts, scheduled, private). @return int[] */
	public static function source_ids() {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','draft','future','private','pending') ORDER BY ID ASC", 'etn' ) ) ); // phpcs:ignore WordPress.DB
	}

	public static function available() {
		return (bool) self::source_ids();
	}

	/** The ArtistLab Event Tickets event made from an Eventin event (0 = not yet). */
	public static function imported_as( $etn_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::FROM, (string) (int) $etn_id ) ); // phpcs:ignore WordPress.DB
	}

	/** Attendees of an Eventin event. @return object[] { id, name, email, phone, order, ticket, paid, used } */
	public static function attendees( $etn_id ) {
		global $wpdb;
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'etn_event_id' WHERE p.post_type = 'etn-attendee' AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_value = %s ORDER BY p.ID ASC", (string) (int) $etn_id ) ); // phpcs:ignore WordPress.DB
		$out = array();
		foreach ( $ids as $id ) {
			$m      = static function ( $k ) use ( $id ) { return (string) get_post_meta( (int) $id, $k, true ); };
			$status = strtolower( $m( 'etn_status' ) );
			$out[]  = (object) array(
				'id'     => (int) $id,
				'name'   => '' !== $m( 'etn_name' ) ? $m( 'etn_name' ) : get_the_title( (int) $id ),
				'email'  => sanitize_email( $m( 'etn_email' ) ),
				'phone'  => $m( 'etn_phone' ),
				'order'  => '' !== $m( 'eventin_order_id' ) ? $m( 'eventin_order_id' ) : $m( 'etn_attendee_order_id' ),
				'ticket' => $m( 'ticket_name' ),
				'price'  => $m( 'etn_ticket_price' ),
				'paid'   => in_array( $status, array( 'success', 'completed', 'paid', '' ), true ),
				'used'   => 'used' === strtolower( $m( 'etn_attendeee_ticket_status' ) ),
			);
		}
		return $out;
	}

	/** Eventin's local date + time ("23:00", "11:00 PM") as a "Y-m-d H:i" string ('' when unknown). */
	public static function local( $date, $time ) {
		$date = trim( (string) $date );
		if ( '' === $date ) {
			return '';
		}
		$ts = strtotime( $date . ' ' . ( '' !== trim( (string) $time ) ? $time : '00:00' ) . ' UTC' );
		return $ts ? gmdate( 'Y-m-d H:i', $ts ) : '';
	}

	/** "Venue, Street 1, 10115 City, Country" → { venue, address, city }. */
	public static function place( $loc ) {
		if ( is_array( $loc ) ) {
			$loc = (string) ( $loc['address'] ?? ( $loc['name'] ?? '' ) );
		}
		$parts = array_values( array_filter( array_map( 'trim', explode( ',', wp_strip_all_tags( (string) $loc ) ) ) ) );
		if ( ! $parts ) {
			return array( 'venue' => '', 'address' => '', 'city' => '' );
		}
		$countries = array( 'germany', 'deutschland', 'austria', 'österreich', 'switzerland', 'schweiz', 'india', 'united kingdom', 'uk', 'usa', 'united states', 'france', 'netherlands', 'spain', 'italy' );
		if ( count( $parts ) > 1 && in_array( mb_strtolower( end( $parts ) ), $countries, true ) ) {
			array_pop( $parts );
		}
		$venue = array_shift( $parts );
		$city  = $parts ? trim( preg_replace( '/^\d{4,6}\s+/', '', end( $parts ) ) ) : '';
		return array( 'venue' => $venue, 'address' => implode( ', ', $parts ), 'city' => $city );
	}

	/** What an import would bring in. @return array { events: [ … ], totals } */
	public static function scan() {
		$events = array();
		$tot    = array( 'events' => 0, 'new' => 0, 'tickets' => 0, 'attendees' => 0, 'orders' => 0 );
		foreach ( self::source_ids() as $id ) {
			$vars  = (array) get_post_meta( $id, 'etn_ticket_variations', true );
			$att   = array_filter( self::attendees( $id ), static function ( $a ) { return $a->paid; } );
			$ords  = array_unique( array_map( static function ( $a ) { return '' !== $a->order ? $a->order : 'a' . $a->id; }, $att ) );
			$start = self::local( get_post_meta( $id, 'etn_start_date', true ), get_post_meta( $id, 'etn_start_time', true ) );
			$done  = self::imported_as( $id );
			$events[] = array(
				'id'        => $id,
				'title'     => get_the_title( $id ),
				'status'    => get_post_status( $id ),
				'start'     => $start,
				'tickets'   => count( array_filter( $vars, 'is_array' ) ),
				'attendees' => count( $att ),
				'orders'    => count( $ords ),
				'imported'  => $done,
				'warning'   => '' === $start ? __( 'No date: imported as a draft.', 'artistlab-event-tickets-check-in' ) : '',
			);
			$tot['events']++;
			$tot['new']       += $done ? 0 : 1;
			$tot['tickets']   += $done ? 0 : count( array_filter( $vars, 'is_array' ) );
			$tot['attendees'] += $done ? 0 : count( $att );
			$tot['orders']    += $done ? 0 : count( $ords );
		}
		return array( 'events' => $events, 'totals' => $tot );
	}

	/**
	 * Imports one Eventin event with its tickets and buyers.
	 *
	 * @return array|WP_Error { event, tickets, orders, attendees, skipped }
	 */
	public static function import_event( $etn_id, $with_orders = true ) {
		global $wpdb;
		$src = get_post( (int) $etn_id );
		if ( ! $src || 'etn' !== $src->post_type ) {
			return new WP_Error( 'bfes_import_missing', __( 'This Eventin event does not exist.', 'artistlab-event-tickets-check-in' ) );
		}
		if ( self::imported_as( $etn_id ) ) {
			return array( 'event' => self::imported_as( $etn_id ), 'tickets' => 0, 'orders' => 0, 'attendees' => 0, 'skipped' => true );
		}
		$m     = static function ( $k ) use ( $etn_id ) { return get_post_meta( (int) $etn_id, $k, true ); };
		$tz    = (string) $m( 'etn_event_timezone' );
		$tz    = in_array( $tz, DateTimeZone::listIdentifiers(), true ) ? $tz : wp_timezone_string();
		$start = self::local( $m( 'etn_start_date' ), $m( 'etn_start_time' ) );
		$end   = self::local( '' !== (string) $m( 'etn_end_date' ) ? $m( 'etn_end_date' ) : $m( 'etn_start_date' ), $m( 'etn_end_time' ) );
		if ( $end && $start && $end < $start ) { // A party past midnight with only a start date.
			$end = gmdate( 'Y-m-d H:i', strtotime( $end . ' UTC' ) + DAY_IN_SECONDS );
		}
		$status = in_array( $src->post_status, array( 'publish', 'future', 'private' ), true ) && '' !== $start ? $src->post_status : 'draft';
		$id     = wp_insert_post( wp_slash( array(
			'post_type'    => BFES_Events::TYPE,
			'post_status'  => 'future' === $status ? 'publish' : $status,
			'post_title'   => $src->post_title,
			'post_content' => $src->post_content,
			'post_excerpt' => $src->post_excerpt,
			'post_name'    => $src->post_name,
			'post_author'  => (int) $src->post_author,
			'post_date'    => $src->post_date,
		) ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, self::FROM, (string) (int) $etn_id );
		$thumb = (int) get_post_thumbnail_id( $etn_id );
		if ( $thumb ) {
			set_post_thumbnail( $id, $thumb );
		}
		// Categories: the same names in ArtistLab Event Tickets's categories.
		$terms = wp_get_object_terms( $etn_id, 'etn_category', array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $terms ) && $terms ) {
			wp_set_object_terms( $id, array_map( 'strval', $terms ), BFES_Events::TAXONOMY );
		} elseif ( ! taxonomy_exists( 'etn_category' ) ) {
			$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT t.name FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id JOIN {$wpdb->term_relationships} r ON r.term_taxonomy_id = tt.term_taxonomy_id WHERE tt.taxonomy = 'etn_category' AND r.object_id = %d", (int) $etn_id ) ); // phpcs:ignore WordPress.DB
			if ( $names ) {
				wp_set_object_terms( $id, $names, BFES_Events::TAXONOMY );
			}
		}
		$place = self::place( $m( 'etn_event_location' ) );
		$rows  = array();
		foreach ( (array) $m( 'etn_ticket_variations' ) as $v ) {
			if ( ! is_array( $v ) || '' === trim( (string) ( $v['etn_ticket_name'] ?? '' ) ) ) {
				continue;
			}
			$unlimited = ! empty( $v['etn_unlimited_tickets'] ) && 'off' !== $v['etn_unlimited_tickets'];
			$rows[]    = array(
				'name'       => (string) $v['etn_ticket_name'],
				'description' => (string) ( $v['etn_ticket_description'] ?? '' ),
				'price'      => (string) ( $v['etn_ticket_price'] ?? 0 ),
				'capacity'   => $unlimited || '' === (string) ( $v['etn_avaiilable_tickets'] ?? '' ) ? '' : (string) (int) $v['etn_avaiilable_tickets'],
				'sale_start' => self::local( $v['start_date'] ?? '', $v['start_time'] ?? '' ),
				'sale_end'   => self::local( $v['end_date'] ?? '', $v['end_time'] ?? '23:59' ),
				'min'        => (int) ( $v['etn_min_ticket'] ?? 1 ) ?: 1,
				'max'        => (int) ( $v['etn_max_ticket'] ?? 10 ) ?: 10,
				'_sold'      => (int) ( $v['etn_sold_tickets'] ?? 0 ),
			);
		}
		BFES_Event_Editor::save_fields( $id, array( 'start' => str_replace( ' ', 'T', $start ), 'end' => str_replace( ' ', 'T', $end ), 'tz' => $tz, 'venue' => $place['venue'], 'address' => $place['address'], 'city' => $place['city'], 'online' => '' ), $rows );
		$types = BFES_Ticket_Types::for_event( $id, true );
		$by    = array();
		foreach ( $types as $i => $tt ) {
			$by[ mb_strtolower( $tt->name ) ] = $tt;
		}
		$res = array( 'event' => $id, 'tickets' => count( $types ), 'orders' => 0, 'attendees' => 0, 'skipped' => false );
		$sold = array();
		if ( $with_orders && $types ) {
			$groups = array();
			foreach ( self::attendees( $etn_id ) as $a ) {
				if ( $a->paid ) {
					$groups[ '' !== $a->order ? $a->order : 'a' . $a->id ][] = $a;
				}
			}
			$o_t  = BFES_Install::table( 'orders' );
			$oi_t = BFES_Install::table( 'order_items' );
			$tk_t = BFES_Install::table( 'tickets' );
			foreach ( $groups as $key => $list ) {
				$order_post = ctype_digit( (string) $key ) ? get_post( (int) $key ) : null;
				$om         = static function ( $k ) use ( $order_post ) { return $order_post ? (string) get_post_meta( $order_post->ID, $k, true ) : ''; };
				$email      = sanitize_email( $om( 'customer_email' ) ) ?: $list[0]->email;
				$name       = trim( $om( 'customer_fname' ) . ' ' . $om( 'customer_lname' ) ) ?: $list[0]->name;
				$items      = array();
				$total      = 0;
				foreach ( $list as $a ) {
					$tt = $by[ mb_strtolower( $a->ticket ) ] ?? reset( $types );
					$items[ (int) $tt->id ] = ( $items[ (int) $tt->id ] ?? 0 ) + 1;
					$total += (int) $tt->price_cents;
				}
				$when = $order_post ? $order_post->post_date_gmt : get_post_field( 'post_date_gmt', $list[0]->id );
				$when = $when && '0000-00-00 00:00:00' !== $when ? $when : gmdate( 'Y-m-d H:i:s' );
				$wpdb->insert( $o_t, array( // phpcs:ignore WordPress.DB
					'event_id'    => $id,
					'status'      => 'completed',
					'buyer_name'  => mb_substr( $name, 0, 190 ),
					'buyer_email' => $email,
					'buyer_phone' => mb_substr( (string) $list[0]->phone, 0, 32 ),
					'total_cents' => $total,
					'currency'    => (string) reset( $types )->currency,
					'access_key'  => bin2hex( random_bytes( 20 ) ),
					'attendees'   => wp_json_encode( array() ),
					'gateway'     => 'eventin',
					'gateway_ref' => 'Eventin #' . $key,
					'locale'      => get_locale(),
					'paid_at'     => $when,
					'created_at'  => $when,
					'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
				) );
				$oid = (int) $wpdb->insert_id;
				if ( ! $oid ) {
					continue;
				}
				foreach ( $items as $tid => $qty ) {
					$tt = BFES_Ticket_Types::get( $tid );
					$wpdb->insert( $oi_t, array( 'order_id' => $oid, 'ticket_type_id' => $tid, 'name' => $tt->name, 'qty' => $qty, 'price_cents' => (int) $tt->price_cents ) ); // phpcs:ignore WordPress.DB
					$sold[ $tid ] = ( $sold[ $tid ] ?? 0 ) + $qty;
				}
				foreach ( $list as $a ) {
					$tt = $by[ mb_strtolower( $a->ticket ) ] ?? reset( $types );
					$wpdb->insert( $tk_t, array( // phpcs:ignore WordPress.DB
						'order_id'       => $oid,
						'event_id'       => $id,
						'ticket_type_id' => (int) $tt->id,
						'holder_name'    => mb_substr( (string) $a->name, 0, 190 ),
						'holder_email'   => (string) $a->email,
						'holder_phone'   => mb_substr( (string) $a->phone, 0, 32 ),
						'code'           => BFES_Orders::new_code(),
						'secret'         => bin2hex( random_bytes( 20 ) ),
						'status'         => 'valid',
						'checked_in_at'  => $a->used ? $when : null,
						'created_at'     => $when,
					) );
					$res['attendees']++;
				}
				$res['orders']++;
			}
		}
		// Sold counts: the imported tickets, or Eventin's own count when it knew of more (sold elsewhere).
		foreach ( $types as $i => $tt ) {
			$n   = max( (int) ( $sold[ (int) $tt->id ] ?? 0 ), (int) ( $rows[ $i ]['_sold'] ?? 0 ) );
			$cap = null === $tt->capacity ? null : max( (int) $tt->capacity, $n );
			$wpdb->update( BFES_Install::table( 'ticket_types' ), array( 'sold' => $n, 'capacity' => $cap ), array( 'id' => (int) $tt->id ) ); // phpcs:ignore WordPress.DB
		}
		// The old address sends visitors to the new page.
		// With Eventin off its post type is unknown, so also Eventin's default address /etn/<slug>/.
		$map   = (array) get_option( self::REDIRECT, array() );
		$home  = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$paths = array( $home . '/etn/' . $src->post_name );
		$old   = post_type_exists( 'etn' ) ? get_permalink( $etn_id ) : '';
		if ( $old && false === strpos( $old, '?' ) ) {
			$paths[] = untrailingslashit( (string) wp_parse_url( $old, PHP_URL_PATH ) );
		}
		foreach ( array_unique( array_filter( $paths ) ) as $path ) {
			$map[ $path ] = $id;
		}
		update_option( self::REDIRECT, $map, false );
		do_action( 'bfes_imported_eventin', $id, (int) $etn_id, $res );
		return $res;
	}

	/** Old Eventin addresses (when Eventin is off, they would be "not found"). */
	public static function redirect_old() {
		if ( ! is_404() || ! get_option( 'bfes_eventin_redirect', 1 ) ) {
			return;
		}
		$map = (array) get_option( self::REDIRECT, array() );
		if ( ! $map ) {
			return;
		}
		$path = untrailingslashit( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH ) );
		if ( isset( $map[ $path ] ) && 'publish' === get_post_status( (int) $map[ $path ] ) ) {
			wp_safe_redirect( get_permalink( (int) $map[ $path ] ), 301 );
			exit;
		}
	}
}
