<?php
/**
 * Ticket types of an event (table bfes_ticket_types): name, price in cents, stock (`capacity`, empty = no limit),
 * sale window (UTC), limits per order, order on the page, and active or hidden. `sold` and `held` are never written
 * here: only BFES_Inventory changes them, atomically.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Ticket_Types {

	const ON_SALE     = 'on_sale';
	const SOLD_OUT    = 'sold_out';
	const NOT_STARTED = 'not_started';
	const ENDED       = 'ended';

	/** @return object[] */
	public static function for_event( $event_id, $include_hidden = false ) {
		global $wpdb;
		$t = BFES_Install::table( 'ticket_types' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE event_id = %d ORDER BY sort_order ASC, id ASC", $event_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		return array_values( array_filter( (array) $rows, static function ( $r ) use ( $include_hidden ) {
			return $include_hidden || 'active' === $r->status;
		} ) );
	}

	/** @return object|null */
	public static function get( $id ) {
		global $wpdb;
		$t = BFES_Install::table( 'ticket_types' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		return $row ? $row : null;
	}

	/**
	 * Saves an event's ticket types from the editor. Rows with an id are updated (name, price, stock, window,
	 * limits, order); rows without one are added. A type left out is deleted when nobody bought or reserved it,
	 * and otherwise hidden (its tickets must stay valid). Stock can't be set below what is sold and reserved.
	 *
	 * @param array[] $rows { id?, name, description?, price (euro, "12,50" or 12.5), capacity ('' = no limit),
	 *                        sale_start?, sale_end? (local "Y-m-d H:i" in $tz), min?, max? }
	 * @return int[] The ids kept, in order.
	 */
	public static function save_for_event( $event_id, array $rows, DateTimeZone $tz ) {
		global $wpdb;
		$t        = BFES_Install::table( 'ticket_types' );
		$existing = array();
		foreach ( self::for_event( $event_id, true ) as $r ) {
			$existing[ (int) $r->id ] = $r;
		}
		$now      = gmdate( 'Y-m-d H:i:s' );
		$kept     = array();
		$currency = $existing ? reset( $existing )->currency : BFES_Settings::currency(); // One currency per event.
		$sort = 0;
		foreach ( $rows as $row ) {
			$name = trim( sanitize_text_field( (string) ( $row['name'] ?? '' ) ) );
			if ( '' === $name ) {
				continue;
			}
			$id    = isset( $row['id'] ) ? (int) $row['id'] : 0;
			$old   = ( $id && isset( $existing[ $id ] ) ) ? $existing[ $id ] : null;
			$cap   = isset( $row['capacity'] ) && '' !== trim( (string) $row['capacity'] ) ? max( 0, (int) $row['capacity'] ) : null;
			if ( $old && null !== $cap ) {
				$cap = max( $cap, (int) $old->sold + (int) $old->held );
			}
			$min  = max( 1, min( 100, (int) ( $row['min'] ?? 1 ) ) );
			$data = array(
				'event_id'      => (int) $event_id,
				'name'          => substr( $name, 0, 190 ),
				'description'   => sanitize_textarea_field( (string) ( $row['description'] ?? '' ) ),
				'price_cents'   => self::cents( $row['price'] ?? 0 ),
				'currency'      => $old ? $old->currency : $currency,
				'capacity'      => $cap,
				'sale_start'    => self::utc( $row['sale_start'] ?? '', $tz ),
				'sale_end'      => self::utc( $row['sale_end'] ?? '', $tz ),
				'min_per_order' => $min,
				'max_per_order' => max( $min, min( 100, (int) ( $row['max'] ?? 10 ) ) ),
				'approval'      => 0 === self::cents( $row['price'] ?? 0 ) && ! empty( $row['approval'] ) ? 1 : 0, // Free tickets only.
				'sort_order'    => $sort++,
				'status'        => 'active',
				'updated_at'    => $now,
			);
			if ( $old ) {
				$wpdb->update( $t, $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
				$kept[] = $id;
			} else {
				$data['created_at'] = $now;
				$wpdb->insert( $t, $data ); // phpcs:ignore WordPress.DB
				$kept[] = (int) $wpdb->insert_id;
			}
		}
		foreach ( $existing as $id => $r ) {
			if ( in_array( $id, $kept, true ) || BFES_Guest_List::STATUS === $r->status ) { // The guest list is not edited here.
				continue;
			}
			if ( 0 === (int) $r->sold && 0 === (int) $r->held ) {
				$wpdb->delete( $t, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
			} else {
				$wpdb->update( $t, array( 'status' => 'hidden', 'updated_at' => $now ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
			}
		}
		return $kept;
	}

	/** Euro amount as typed ("12,50", "12.5", "1.234,50") to cents. */
	public static function cents( $amount ) {
		$s = preg_replace( '/[^\d,.\-]/', '', (string) $amount );
		if ( false !== strpos( $s, ',' ) ) {
			$s = str_replace( array( '.', ',' ), array( '', '.' ), $s ); // German style: dots group, comma for cents.
		}
		return max( 0, (int) round( (float) $s * 100 ) );
	}

	/** Local "Y-m-d H:i" (or "Y-m-d\TH:i" from a date-time field) in $tz, as UTC "Y-m-d H:i:s"; '' for none. */
	public static function utc( $local, DateTimeZone $tz ) {
		$local = trim( str_replace( 'T', ' ', (string) $local ) );
		if ( '' === $local ) {
			return null;
		}
		$d = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', substr( $local, 0, 16 ), $tz );
		return $d ? $d->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : null;
	}

	/** UTC "Y-m-d H:i:s" to local "Y-m-d\TH:i" for a date-time field. */
	public static function local( $utc, DateTimeZone $tz ) {
		if ( ! $utc ) {
			return '';
		}
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz )->format( 'Y-m-d\TH:i' );
	}

	/** Left to sell (null = no limit). */
	public static function available( $row ) {
		return null === $row->capacity ? null : max( 0, (int) $row->capacity - (int) $row->sold - (int) $row->held );
	}

	/**
	 * Whether it can be bought now.
	 *
	 * @param object   $row        Ticket type.
	 * @param int|null $event_ends Unix time the event ends.
	 */
	public static function state( $row, $event_ends = null, $now = null ) {
		$now = null === $now ? time() : $now;
		if ( ( $event_ends && $event_ends < $now ) || ( $row->sale_end && strtotime( $row->sale_end . ' UTC' ) < $now ) ) {
			return self::ENDED;
		}
		if ( $row->sale_start && strtotime( $row->sale_start . ' UTC' ) > $now ) {
			return self::NOT_STARTED;
		}
		$left = self::available( $row );
		return ( null !== $left && $left < (int) $row->min_per_order ) ? self::SOLD_OUT : self::ON_SALE;
	}

	/** What the public sees (no sold counts unless low). */
	public static function to_public( $row, $event_ends = null ) {
		$left  = self::available( $row );
		$state = self::state( $row, $event_ends );
		return array(
			'id'          => (int) $row->id,
			'name'        => $row->name,
			'description' => (string) $row->description,
			'price_cents' => (int) $row->price_cents,
			'price'       => self::money( (int) $row->price_cents, $row->currency ),
			'currency'    => $row->currency,
			'state'       => $state,
			'left'        => ( self::ON_SALE === $state && null !== $left && $left <= (int) apply_filters( 'bfes_show_left_below', 15 ) ) ? $left : null,
			'min'         => (int) $row->min_per_order,
			'max'         => null === $left ? (int) $row->max_per_order : max( 0, min( (int) $row->max_per_order, $left ) ),
			'sale_start'  => $row->sale_start ? gmdate( 'c', strtotime( $row->sale_start . ' UTC' ) ) : null,
			'sale_end'    => $row->sale_end ? gmdate( 'c', strtotime( $row->sale_end . ' UTC' ) ) : null,
			'approval'    => ! empty( $row->approval ),
		);
	}

	/** "12,50 €" / "£12.50" in the currency's own style; "Free" for 0. Without a currency: the one in Settings. */
	public static function money( $cents, $currency = null ) {
		if ( 0 === (int) $cents ) {
			return __( 'Free', 'artistlab-event-tickets-check-in' );
		}
		return self::amount( $cents, $currency );
	}

	/** Like money(), also for 0 ("0,00 €"). */
	public static function amount( $cents, $currency = null ) {
		$f = BFES_Settings::currency_format( $currency ?: BFES_Settings::currency() );
		$s = number_format( abs( $cents ) / 100, 2, $f['decimal'], $f['thousands'] );
		$s = $f['before'] ? $f['symbol'] . ( ctype_alpha( $f['symbol'] ) ? ' ' : '' ) . $s : $s . ' ' . $f['symbol'];
		return ( $cents < 0 ? '-' : '' ) . $s;
	}

	/** The currency of an event's ticket types (the first one's), else the one in Settings. */
	public static function event_currency( $event_id ) {
		global $wpdb;
		$t = BFES_Install::table( 'ticket_types' );
		$c = $wpdb->get_var( $wpdb->prepare( "SELECT currency FROM {$t} WHERE event_id = %d ORDER BY id LIMIT 1", (int) $event_id ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
		return $c ? (string) $c : BFES_Settings::currency();
	}
}
