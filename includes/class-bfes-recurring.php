<?php
/**
 * Recurring events: an event that repeats (every day, every week on chosen days, every month) becomes a series.
 *
 * The event the organiser edits is the series and its first date. Every further date is an event of its own
 * (post meta _bfes_series = the first date's id), so it has its own tickets and stock, orders, attendee list,
 * check-in and page (/event/<name>-2027-03-14/). Saving the first date updates every future date: texts, pictures,
 * place, ticket types (each date keeps its own stock and sales), checkout questions. Dates in the past are never
 * changed. A date that is edited on its own keeps its own details (only the series' dates are managed for it).
 * Dates that drop out of the rule are deleted while nobody has booked them; dates with bookings are kept.
 *
 * The rule (post meta _bfes_repeat, JSON):
 *   freq    daily | weekly | monthly
 *   every   1–30 (every 2 weeks, …)
 *   days    weekly: ISO weekdays 1 (Mon) – 7 (Sun); empty = the first date's weekday
 *   monthly date (the 14th) | weekday (the 2nd Friday; a 5th one counts as the last)
 *   ends    never (dates are made a year ahead, topped up daily) | until (a date) | count (2–100 dates in all)
 * At most 100 dates to come exist at a time.
 *   skip    dates left out, Y-m-d
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Recurring {

	const RULE   = '_bfes_repeat';
	const SERIES = '_bfes_series';
	const OWN    = '_bfes_own';
	const MAX    = 100;
	const CRON   = 'bfes_recurring_extend';

	/** What a date copies from the first one (besides title, texts, picture, categories and the ticket types). */
	const COPY = array( '_bfes_tz', '_bfes_venue', '_bfes_address', '_bfes_city', '_bfes_online', '_bfes_organiser', '_thumbnail_id', '_bfes_mode', '_bfes_online_url', '_bfes_contact', '_bfes_programme', '_bfes_faq', '_bfes_questions', '_bfes_gallery', '_bfes_venue_photos', '_bfes_video', '_bfes_video_url', '_bfes_terms', '_bfes_terms_versions', '_bfes_speakers', '_bfes_organisers', '_bfes_template', '_bfes_meta_pixel', '_bfes_gtag_ids', '_bfes_hall' );

	/** True while dates are being written (their own save hooks must not start another round). */
	private static $busy = false;

	public function register() {
		add_action( 'bfes_event_form_save', array( __CLASS__, 'form_save' ), 5, 2 );
		add_action( 'bfes_event_saved', array( __CLASS__, 'sync' ), 20 );
		add_action( self::CRON, array( __CLASS__, 'extend_all' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_trash' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'on_untrash' ) );
	}

	public static function busy() {
		return self::$busy;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/* ------------------------------------------------------------------ the rule */

	/** @return array|null The cleaned rule, or null when the event doesn't repeat. */
	public static function rule( $event_id ) {
		$r = json_decode( (string) get_post_meta( (int) $event_id, self::RULE, true ), true );
		return is_array( $r ) ? self::clean( $r ) : null;
	}

	/** @return array|null */
	public static function clean( array $in ) {
		$freq = (string) ( $in['freq'] ?? '' );
		if ( ! in_array( $freq, array( 'daily', 'weekly', 'monthly' ), true ) ) {
			return null;
		}
		$days = array_values( array_unique( array_filter( array_map( 'intval', (array) ( $in['days'] ?? array() ) ), static function ( $d ) { return $d >= 1 && $d <= 7; } ) ) );
		sort( $days );
		$ends  = in_array( $in['ends'] ?? '', array( 'never', 'until', 'count' ), true ) ? $in['ends'] : 'never';
		$until = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $in['until'] ?? '' ) ) ? (string) $in['until'] : '';
		if ( 'until' === $ends && '' === $until ) {
			$ends = 'never';
		}
		$skip = $in['skip'] ?? array();
		$skip = is_array( $skip ) ? $skip : preg_split( '/[\s,;]+/', (string) $skip );
		$skip = array_slice( array_values( array_unique( array_filter( array_map( 'strval', $skip ), static function ( $d ) { return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ); } ) ) ), 0, 200 );
		sort( $skip );
		return array(
			'freq'    => $freq,
			'every'   => max( 1, min( 30, (int) ( $in['every'] ?? 1 ) ) ),
			'days'    => 'weekly' === $freq ? $days : array(),
			'monthly' => 'monthly' === $freq && 'weekday' === ( $in['monthly'] ?? '' ) ? 'weekday' : 'date',
			'ends'    => $ends,
			'until'   => 'until' === $ends ? $until : '',
			'count'   => 'count' === $ends ? max( 2, min( self::MAX, (int) ( $in['count'] ?? 10 ) ) ) : 0,
			'skip'    => $skip,
		);
	}

	/**
	 * The start of every date the rule makes, the first one included, in the event's time zone.
	 *
	 * @param DateTimeImmutable $first The first date's start (in the event's time zone).
	 * @param int|null          $horizon For rules without an end: no dates after this Unix time (default: a year ahead).
	 * @return DateTimeImmutable[]
	 */
	public static function dates( DateTimeImmutable $first, array $rule, $horizon = null ) {
		$horizon = $horizon ?? max( time(), $first->getTimestamp() ) + YEAR_IN_SECONDS;
		$until   = 'until' === $rule['ends'] ? DateTimeImmutable::createFromFormat( '!Y-m-d', $rule['until'], $first->getTimezone() ) : null;
		$skip    = array_flip( $rule['skip'] );
		$time    = array( (int) $first->format( 'G' ), (int) $first->format( 'i' ) );
		$out     = array( $first );
		$made    = 1; // Dates the rule made, skipped ones included (as calendar apps count them).
		$now     = time();
		$ahead   = $first->getTimestamp() >= $now ? 1 : 0; // Dates still to come: at most MAX of them.
		$at      = static function ( DateTimeImmutable $day ) use ( $time ) { return $day->setTime( $time[0], $time[1] ); };
		for ( $step = 1; $step < 5000 && $ahead < self::MAX; $step++ ) {
			$batch = array();
			if ( 'daily' === $rule['freq'] ) {
				$batch[] = $at( $first->modify( '+' . ( $step * $rule['every'] ) . ' days' ) );
			} elseif ( 'weekly' === $rule['freq'] ) {
				// The week's Monday, $step weeks on (the first week is done separately below).
				$monday = $first->modify( '-' . ( (int) $first->format( 'N' ) - 1 ) . ' days' );
				foreach ( 1 === $step ? array( 0, $rule['every'] ) : array( $step * $rule['every'] ) as $w ) {
					foreach ( $rule['days'] ? $rule['days'] : array( (int) $first->format( 'N' ) ) as $d ) {
						$batch[] = $at( $monday->modify( '+' . ( $w * 7 + $d - 1 ) . ' days' ) );
					}
				}
			} else {
				$month = $first->modify( 'first day of this month' )->modify( '+' . ( $step * $rule['every'] ) . ' months' );
				if ( 'weekday' === $rule['monthly'] ) {
					$nth  = (int) ceil( (int) $first->format( 'j' ) / 7 );
					$name = $first->format( 'l' );
					$day  = $nth >= 5 ? $month->modify( 'last ' . $name . ' of this month' ) : $month->modify( ( array( 1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth' )[ $nth ] ) . ' ' . $name . ' of this month' );
				} else {
					$day = (int) $first->format( 'j' ) <= (int) $month->format( 't' ) ? $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), (int) $first->format( 'j' ) ) : null; // No 31 February: that month is left out.
				}
				if ( $day ) {
					$batch[] = $at( $day );
				}
			}
			foreach ( $batch as $d ) {
				if ( $d <= $first ) {
					continue;
				}
				if ( ( $until && $d->format( 'Y-m-d' ) > $until->format( 'Y-m-d' ) ) || ( $rule['count'] && $made >= $rule['count'] ) || ( 'never' === $rule['ends'] && $d->getTimestamp() > $horizon ) ) {
					break 2;
				}
				++$made;
				if ( ! isset( $skip[ $d->format( 'Y-m-d' ) ] ) ) {
					$out[]  = $d;
					$ahead += $d->getTimestamp() >= $now ? 1 : 0;
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ series */

	/** The first date (the series) of an event: itself when it starts a series, 0 when it isn't part of one. */
	public static function series_of( $event_id ) {
		$s = (int) get_post_meta( (int) $event_id, self::SERIES, true );
		if ( $s && get_post( $s ) ) {
			return $s;
		}
		return self::rule( $event_id ) ? (int) $event_id : 0;
	}

	/** Every date of a series, the first one included, soonest first. @return int[] */
	public static function series_dates( $series, array $statuses = array( 'publish' ) ) {
		$ids   = get_posts( array( 'post_type' => BFES_Events::TYPE, 'post_status' => $statuses, 'numberposts' => 500, 'fields' => 'ids', 'meta_key' => self::SERIES, 'meta_value' => (int) $series ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- one series, at most a few hundred dates.
		$ids[] = (int) $series;
		$ids   = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $id ) use ( $statuses ) { return in_array( get_post_status( $id ), $statuses, true ); } ) ) );
		usort( $ids, static function ( $a, $b ) { return (int) get_post_meta( $a, '_bfes_start', true ) <=> (int) get_post_meta( $b, '_bfes_start', true ); } );
		return $ids;
	}

	/** The coming dates of the series an event belongs to (none when it isn't part of one). @return int[] */
	public static function upcoming( $event_id ) {
		$s = self::series_of( $event_id );
		if ( ! $s ) {
			return array();
		}
		$now = time();
		return array_values( array_filter( self::series_dates( $s ), static function ( $id ) use ( $now ) {
			$end = (int) get_post_meta( $id, '_bfes_end', true ) ?: (int) get_post_meta( $id, '_bfes_start', true );
			return $end >= $now;
		} ) );
	}

	/** Has anybody booked (or is booking) this date? */
	public static function has_bookings( $event_id ) {
		global $wpdb;
		$o = BFES_Install::table( 'orders' );
		if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$o} WHERE event_id = %d", (int) $event_id ) ) ) { // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are $wpdb->prefix + a fixed name; values go through prepare().
			return true;
		}
		foreach ( BFES_Ticket_Types::for_event( (int) $event_id, true ) as $t ) {
			if ( (int) $t->sold + (int) $t->held > 0 ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ saving */

	/** The editor's "Repeats" fields (on the first date), or: a date saved on its own keeps its own details. */
	public static function form_save( $id, array $in ) {
		if ( self::$busy ) {
			return;
		}
		if ( (int) get_post_meta( $id, self::SERIES, true ) ) {
			update_post_meta( $id, self::OWN, 1 );
			return;
		}
		if ( ! isset( $in['repeat'] ) || ! is_array( $in['repeat'] ) ) {
			return;
		}
		$rule = self::clean( $in['repeat'] );
		if ( $rule ) {
			update_post_meta( $id, self::RULE, wp_slash( wp_json_encode( $rule ) ) );
		} else {
			delete_post_meta( $id, self::RULE );
		}
	}

	/**
	 * Brings a series' dates in line with its first date and rule.
	 *
	 * @return array { made: int, updated: int, removed: int, kept: int } kept = dates that dropped out of the rule
	 *               but have bookings.
	 */
	public static function sync( $series ) {
		$series = (int) $series;
		$done   = array( 'made' => 0, 'updated' => 0, 'removed' => 0, 'kept' => 0 );
		if ( self::$busy || (int) get_post_meta( $series, self::SERIES, true ) ) {
			return $done;
		}
		$rule  = self::rule( $series );
		$ev    = BFES_Events::get( $series );
		$dates = self::series_dates( $series, array( 'publish', 'draft', 'future', 'pending', 'private' ) );
		$dates = array_values( array_diff( $dates, array( $series ) ) );
		if ( ! $ev || ( ! $rule && ! $dates ) ) {
			delete_post_meta( $series, '_bfes_series_end' );
			return $done;
		}
		self::$busy = true;
		$now        = time();
		$have       = array();
		foreach ( $dates as $id ) {
			$start = (int) get_post_meta( $id, '_bfes_start', true );
			$key   = $start ? ( new DateTimeImmutable( '@' . $start ) )->setTimezone( BFES_Events::timezone( $id ) )->format( 'Y-m-d' ) : 'none-' . $id;
			$have[ $key ] = $id;
		}
		$want = array();
		if ( $rule && $ev['start'] && 'trash' !== get_post_status( $series ) ) {
			foreach ( array_slice( self::dates( $ev['start'], $rule ), 1 ) as $d ) {
				$want[ $d->format( 'Y-m-d' ) ] = $d;
			}
		}
		foreach ( $want as $key => $d ) {
			if ( $d->getTimestamp() < $now && ! isset( $have[ $key ] ) ) {
				continue; // Never make dates in the past.
			}
			if ( isset( $have[ $key ] ) ) {
				$id = $have[ $key ];
				$s  = (int) get_post_meta( $id, '_bfes_start', true );
				if ( $s >= $now ) {
					self::copy( $series, $id, $d );
					++$done['updated'];
				}
				unset( $have[ $key ] );
			} else {
				self::copy( $series, 0, $d );
				++$done['made'];
			}
		}
		foreach ( $have as $id ) { // Dates the rule no longer makes.
			if ( (int) get_post_meta( $id, '_bfes_start', true ) < $now ) {
				continue;
			}
			if ( self::has_bookings( $id ) ) {
				++$done['kept'];
				continue;
			}
			self::remove( $id );
			++$done['removed'];
		}
		self::$busy = false;
		update_post_meta( $series, '_bfes_series_sync', $done );
		// The last date's end: the series counts as upcoming until then (admin list).
		$last = 0;
		foreach ( self::series_dates( $series, array( 'publish', 'draft', 'future', 'pending', 'private' ) ) as $id ) {
			$last = max( $last, (int) get_post_meta( $id, '_bfes_end', true ), (int) get_post_meta( $id, '_bfes_start', true ) );
		}
		if ( count( self::series_dates( $series, array( 'publish', 'draft', 'future', 'pending', 'private' ) ) ) > 1 ) {
			update_post_meta( $series, '_bfes_series_end', $last );
		} else {
			delete_post_meta( $series, '_bfes_series_end' );
		}
		return $done;
	}

	/** Writes one date from the first one: a new date ($id 0) or an existing one. @return int The date's id. */
	private static function copy( $series, $id, DateTimeImmutable $start ) {
		$main  = get_post( $series );
		$own   = $id && get_post_meta( $id, self::OWN, true );
		$tz    = BFES_Events::timezone( $series );
		$s0    = (int) get_post_meta( $series, '_bfes_start', true );
		$e0    = (int) get_post_meta( $series, '_bfes_end', true );
		$first = ( new DateTimeImmutable( '@' . $s0 ) )->setTimezone( $tz );
		$end   = null;
		if ( $e0 && $e0 !== $s0 ) { // Same end time, the same number of days later (stays right across summer time).
			$last = ( new DateTimeImmutable( '@' . $e0 ) )->setTimezone( $tz );
			$days = (int) $first->setTime( 0, 0 )->diff( $last->setTime( 0, 0 ) )->days;
			$end  = $start->modify( '+' . $days . ' days' )->setTime( (int) $last->format( 'G' ), (int) $last->format( 'i' ) );
		}
		$status = in_array( $main->post_status, array( 'publish', 'draft', 'pending', 'private' ), true ) ? $main->post_status : 'draft';
		$post   = array(
			'post_type'   => BFES_Events::TYPE,
			'post_status' => $status,
			'post_parent' => (int) $series,
			'post_author' => (int) $main->post_author,
		);
		if ( ! $own ) {
			$post['post_title']   = $main->post_title;
			$post['post_content'] = $main->post_content;
			$post['post_excerpt'] = $main->post_excerpt;
		}
		if ( ! $id ) {
			$post['post_name'] = $main->post_name . '-' . $start->format( 'Y-m-d' );
			$id                = (int) wp_insert_post( wp_slash( $post ), false );
			if ( ! $id ) {
				return 0;
			}
			update_post_meta( $id, self::SERIES, (int) $series );
		} else {
			$post['ID'] = $id;
			wp_update_post( wp_slash( $post ) );
		}
		update_post_meta( $id, '_bfes_start', $start->getTimestamp() );
		update_post_meta( $id, '_bfes_end', $end ? $end->getTimestamp() : $start->getTimestamp() );
		if ( $own ) {
			return $id;
		}
		foreach ( self::COPY as $k ) {
			$v = get_post_meta( $series, $k, true );
			if ( '' === $v || false === $v ) {
				delete_post_meta( $id, $k );
			} else {
				update_post_meta( $id, $k, wp_slash( $v ) ); // As stored (update_post_meta() unslashes).
			}
		}
		wp_set_object_terms( $id, wp_get_object_terms( $series, BFES_Events::TAXONOMY, array( 'fields' => 'ids' ) ), BFES_Events::TAXONOMY );

		// Ticket types: the first date's, matched by position; each date has its own stock and sales. Sale periods
		// move with the date ("until the doors open").
		$shift = $start->getTimestamp() - $s0;
		$mine  = BFES_Ticket_Types::for_event( $id );
		$rows  = array();
		$map   = array();
		foreach ( BFES_Ticket_Types::for_event( $series ) as $i => $r ) {
			$at     = static function ( $utc ) use ( $shift, $tz ) { return $utc ? ( new DateTimeImmutable( '@' . ( strtotime( $utc . ' UTC' ) + $shift ) ) )->setTimezone( $tz )->format( 'Y-m-d\TH:i' ) : ''; };
			$rows[] = array(
				'id'          => isset( $mine[ $i ] ) ? (int) $mine[ $i ]->id : 0,
				'name'        => $r->name,
				'description' => $r->description,
				'price'       => number_format( $r->price_cents / 100, 2, '.', '' ),
				'capacity'    => null === $r->capacity ? '' : (int) $r->capacity,
				'sale_start'  => $at( $r->sale_start ),
				'sale_end'    => $at( $r->sale_end ),
				'min'         => $r->min_per_order,
				'max'         => $r->max_per_order,
				'approval'    => ! empty( $r->approval ),
			);
			$map[ (int) $r->id ] = $i;
		}
		BFES_Ticket_Types::save_for_event( $id, $rows, $tz );
		// ArtistLab Event Tickets Pro's seating plan: its zones point at ticket types, so they point at this date's own.
		$zones = json_decode( (string) get_post_meta( $series, '_bfes_hall_zones', true ), true );
		if ( is_array( $zones ) ) {
			$now_types = BFES_Ticket_Types::for_event( $id );
			$own_zones = array();
			foreach ( $zones as $zone => $type ) {
				if ( isset( $map[ (int) $type ], $now_types[ $map[ (int) $type ] ] ) ) {
					$own_zones[ $zone ] = (int) $now_types[ $map[ (int) $type ] ]->id;
				}
			}
			update_post_meta( $id, '_bfes_hall_zones', wp_json_encode( $own_zones ) );
		} else {
			delete_post_meta( $id, '_bfes_hall_zones' );
		}
		do_action( 'bfes_event_saved', $id ); // Pro tells the date's ticket holders what changed.
		return $id;
	}

	/** Deletes a date nobody booked, with its ticket types. */
	private static function remove( $id ) {
		global $wpdb;
		$wpdb->delete( BFES_Install::table( 'ticket_types' ), array( 'event_id' => (int) $id ) ); // phpcs:ignore WordPress.DB
		wp_delete_post( (int) $id, true );
	}

	/** The first date goes to the trash: its future dates nobody booked go too; booked ones stay (with their tickets). */
	public static function on_trash( $post_id ) {
		if ( self::$busy || BFES_Events::TYPE !== get_post_type( $post_id ) || (int) get_post_meta( $post_id, self::SERIES, true ) ) {
			return;
		}
		self::$busy = true;
		foreach ( array_diff( self::series_dates( $post_id, array( 'publish', 'draft', 'future', 'pending', 'private' ) ), array( (int) $post_id ) ) as $id ) {
			if ( (int) get_post_meta( $id, '_bfes_start', true ) >= time() && ! self::has_bookings( $id ) ) {
				wp_trash_post( $id );
			}
		}
		self::$busy = false;
	}

	/** Back from the trash: the series makes its dates again. */
	public static function on_untrash( $post_id ) {
		if ( BFES_Events::TYPE === get_post_type( $post_id ) && self::rule( $post_id ) ) {
			foreach ( get_posts( array( 'post_type' => BFES_Events::TYPE, 'post_status' => 'trash', 'numberposts' => 500, 'fields' => 'ids', 'meta_key' => self::SERIES, 'meta_value' => (int) $post_id ) ) as $id ) { // phpcs:ignore WordPress.DB.SlowDBQuery -- one series.
				self::remove( $id );
			}
			self::sync( $post_id );
		}
	}

	/** Daily: series without an end get their dates a year ahead. */
	public static function extend_all() {
		$ids = get_posts( array( 'post_type' => BFES_Events::TYPE, 'post_status' => array( 'publish', 'draft', 'private' ), 'numberposts' => 200, 'fields' => 'ids', 'meta_key' => self::RULE, 'meta_compare' => 'EXISTS' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- series only.
		foreach ( $ids as $id ) {
			$rule = self::rule( $id );
			if ( $rule && 'never' === $rule['ends'] ) {
				self::sync( $id );
			}
		}
	}

	/* ------------------------------------------------------------------ words */

	/** "Every week on Monday and Thursday", "Every 2 months on the 2nd Friday", … */
	public static function describe( array $rule, DateTimeImmutable $first ) {
		$n = $rule['every'];
		if ( 'daily' === $rule['freq'] ) {
			/* translators: %d: number of days. */
			$s = 1 === $n ? __( 'Every day', 'artistlab-event-tickets-check-in' ) : sprintf( _n( 'Every %d day', 'Every %d days', $n, 'artistlab-event-tickets-check-in' ), $n );
		} elseif ( 'weekly' === $rule['freq'] ) {
			$names = array_map( static function ( $d ) { return wp_date( 'l', strtotime( 'monday this week 12:00 +' . ( $d - 1 ) . ' days' ) ); }, $rule['days'] ? $rule['days'] : array( (int) $first->format( 'N' ) ) );
			$list  = wp_sprintf_l( '%l', $names );
			/* translators: 1: weekdays, e.g. "Monday and Thursday". */
			$s = 1 === $n ? sprintf( __( 'Every week on %s', 'artistlab-event-tickets-check-in' ), $list ) : sprintf( /* translators: 1: number of weeks, 2: weekdays. */ _n( 'Every %1$d week on %2$s', 'Every %1$d weeks on %2$s', $n, 'artistlab-event-tickets-check-in' ), $n, $list );
		} else {
			if ( 'weekday' === $rule['monthly'] ) {
				$nth = (int) ceil( (int) $first->format( 'j' ) / 7 );
				$ord = array( 1 => __( 'first', 'artistlab-event-tickets-check-in' ), 2 => __( 'second', 'artistlab-event-tickets-check-in' ), 3 => __( 'third', 'artistlab-event-tickets-check-in' ), 4 => __( 'fourth', 'artistlab-event-tickets-check-in' ), 5 => __( 'last', 'artistlab-event-tickets-check-in' ) )[ $nth ];
				/* translators: 1: first/second/…/last, 2: weekday. */
				$on = sprintf( __( 'on the %1$s %2$s', 'artistlab-event-tickets-check-in' ), $ord, wp_date( 'l', $first->getTimestamp(), $first->getTimezone() ) );
			} else {
				/* translators: %d: day of the month. */
				$on = sprintf( __( 'on day %d', 'artistlab-event-tickets-check-in' ), (int) $first->format( 'j' ) );
			}
			/* translators: %s: "on day 14" or "on the second Friday". */
			$s = 1 === $n ? sprintf( __( 'Every month %s', 'artistlab-event-tickets-check-in' ), $on ) : sprintf( /* translators: 1: number of months, 2: "on day 14" or "on the second Friday". */ _n( 'Every %1$d month %2$s', 'Every %1$d months %2$s', $n, 'artistlab-event-tickets-check-in' ), $n, $on );
		}
		return $s;
	}
}
