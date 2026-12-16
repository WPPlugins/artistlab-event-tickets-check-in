<?php
/**
 * Checkout questions: an event can ask buyers a few things at checkout (dietary needs, T-shirt size, "how did you
 * hear about us?", "I am over 18").
 *
 * Each question (post meta _bfes_questions, JSON) is { id, label, type, options[], required, per, help }:
 *   type  text (one line), textarea (a few lines), choice (one of the options), multi (any of the options),
 *         check (a single tick box, e.g. "I am over 18").
 *   per   order (asked once) or guest (asked for every ticket).
 *
 * Answers are stored with the question's wording at the time, so they stay readable when the questions change:
 * [ { id, label, value } ]. Order answers go in the orders table (answers), each ticket's in the tickets table.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Questions {

	const META = '_bfes_questions';
	const MAX  = 20;

	/** @return array<string,string> type => label */
	public static function types() {
		return array(
			'text'     => __( 'Short answer', 'artistlab-event-tickets-check-in' ),
			'textarea' => __( 'Long answer', 'artistlab-event-tickets-check-in' ),
			'choice'   => __( 'One of several options', 'artistlab-event-tickets-check-in' ),
			'multi'    => __( 'Any of several options', 'artistlab-event-tickets-check-in' ),
			'check'    => __( 'Tick box', 'artistlab-event-tickets-check-in' ),
		);
	}

	/** An event's questions, cleaned. @return array[] */
	public static function for_event( $event_id ) {
		$raw = json_decode( (string) get_post_meta( (int) $event_id, self::META, true ), true );
		return is_array( $raw ) ? self::clean( $raw ) : array();
	}

	/** Questions asked once per order, or for every ticket ('guest'). @return array[] */
	public static function scope( array $questions, $per ) {
		return array_values( array_filter( $questions, static function ( $q ) use ( $per ) { return $per === $q['per']; } ) );
	}

	/**
	 * Cleans questions from the event form (or storage). Rows without a question are dropped; choice questions
	 * without options too.
	 *
	 * @return array[]
	 */
	public static function clean( array $rows ) {
		$out  = array();
		$seen = array();
		foreach ( $rows as $r ) {
			if ( ! is_array( $r ) || count( $out ) >= self::MAX ) {
				continue;
			}
			$label = mb_substr( trim( sanitize_text_field( (string) ( $r['label'] ?? '' ) ) ), 0, 200 );
			$type  = (string) ( $r['type'] ?? 'text' );
			$type  = isset( self::types()[ $type ] ) ? $type : 'text';
			$opts  = $r['options'] ?? array();
			$opts  = is_array( $opts ) ? $opts : preg_split( '/\r\n|\r|\n/', (string) $opts );
			$opts  = array_slice( array_values( array_unique( array_filter( array_map( static function ( $o ) { return mb_substr( trim( sanitize_text_field( (string) $o ) ), 0, 100 ); }, $opts ), 'strlen' ) ) ), 0, 30 );
			if ( '' === $label || ( in_array( $type, array( 'choice', 'multi' ), true ) && ! $opts ) ) {
				continue;
			}
			$id = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $r['id'] ?? '' ) ) );
			if ( '' === $id || strlen( $id ) > 16 || isset( $seen[ $id ] ) ) {
				$id = 'q' . bin2hex( random_bytes( 4 ) );
			}
			$seen[ $id ] = true;
			$out[]       = array(
				'id'       => $id,
				'label'    => $label,
				'type'     => $type,
				'options'  => in_array( $type, array( 'choice', 'multi' ), true ) ? $opts : array(),
				'required' => ! empty( $r['required'] ),
				'per'      => 'guest' === ( $r['per'] ?? '' ) ? 'guest' : 'order',
				'help'     => mb_substr( trim( sanitize_text_field( (string) ( $r['help'] ?? '' ) ) ), 0, 200 ),
			);
		}
		return $out;
	}

	/** Saves the questions from the event form. */
	public static function save( $event_id, $rows ) {
		$q = self::clean( is_array( $rows ) ? array_values( $rows ) : array() );
		if ( $q ) {
			update_post_meta( (int) $event_id, self::META, wp_slash( wp_json_encode( $q ) ) );
		} else {
			delete_post_meta( (int) $event_id, self::META );
		}
	}

	/**
	 * Checks what was answered.
	 *
	 * @param array[] $questions The questions in scope.
	 * @param mixed   $given     { question id: answer } (multi: a list; check: true/false).
	 * @param int     $guest     For every-ticket questions: the ticket's number (1, 2, …), for the error message.
	 * @return array[]|WP_Error [ { id, label, value } ] (unanswered optional questions are left out)
	 */
	public static function answers( array $questions, $given, $guest = 0 ) {
		$given = is_array( $given ) ? $given : array();
		$out   = array();
		foreach ( $questions as $q ) {
			$v = $given[ $q['id'] ] ?? '';
			switch ( $q['type'] ) {
				case 'textarea':
					$value = mb_substr( trim( sanitize_textarea_field( is_scalar( $v ) ? (string) $v : '' ) ), 0, 2000 );
					break;
				case 'choice':
					$value = is_scalar( $v ) && in_array( (string) $v, $q['options'], true ) ? (string) $v : '';
					break;
				case 'multi':
					$picked = array_map( 'strval', array_filter( is_array( $v ) ? $v : array( $v ), 'is_scalar' ) );
					$value  = implode( ', ', array_values( array_intersect( $q['options'], $picked ) ) );
					break;
				case 'check':
					$value = ( true === $v || 1 === $v || '1' === $v || 'true' === $v || 'on' === $v ) ? __( 'Yes', 'artistlab-event-tickets-check-in' ) : '';
					break;
				default:
					$value = mb_substr( trim( sanitize_text_field( is_scalar( $v ) ? (string) $v : '' ) ), 0, 300 );
			}
			if ( '' === $value ) {
				if ( $q['required'] ) {
					$msg = $guest
						/* translators: 1: the question, 2: ticket number. */
						? sprintf( __( 'Please answer "%1$s" for ticket %2$d.', 'artistlab-event-tickets-check-in' ), $q['label'], $guest )
						/* translators: %s: the question. */
						: sprintf( __( 'Please answer "%s".', 'artistlab-event-tickets-check-in' ), $q['label'] );
					return new WP_Error( 'bfes_question', $msg, array( 'status' => 400, 'field' => 'questions', 'question' => $q['id'], 'guest' => (int) $guest ) );
				}
				continue;
			}
			$out[] = array( 'id' => $q['id'], 'label' => $q['label'], 'value' => $value );
		}
		return $out;
	}

	/** Stored answers (JSON) as a list. @return array[] [ { id, label, value } ] */
	public static function decode( $json ) {
		$a = json_decode( (string) $json, true );
		if ( ! is_array( $a ) ) {
			return array();
		}
		return array_values( array_filter( array_map( static function ( $r ) {
			return is_array( $r ) && isset( $r['label'], $r['value'] ) ? array( 'id' => (string) ( $r['id'] ?? '' ), 'label' => (string) $r['label'], 'value' => (string) $r['value'] ) : null;
		}, $a ) ) );
	}

	/** "Question: answer · Question: answer". */
	public static function text( array $answers, $sep = ' · ' ) {
		return implode( $sep, array_map( static function ( $a ) { return $a['label'] . ': ' . $a['value']; }, $answers ) );
	}

	/** Answers as a small HTML list (escaped). */
	public static function html( array $answers ) {
		if ( ! $answers ) {
			return '';
		}
		$li = '';
		foreach ( $answers as $a ) {
			$li .= '<li><span>' . esc_html( $a['label'] ) . ':</span> ' . nl2br( esc_html( $a['value'] ) ) . '</li>';
		}
		return '<ul class="bfes-answers">' . $li . '</ul>';
	}

	/** For the checkout (no internal ids beyond the question ids). @return array[] */
	public static function to_public( $event_id ) {
		return array_map( static function ( $q ) { return array_intersect_key( $q, array_flip( array( 'id', 'label', 'type', 'options', 'required', 'per', 'help' ) ) ); }, self::for_event( $event_id ) );
	}

	/** The answers of an order and of its tickets, for the "new order" email. */
	public static function email_block( $order ) {
		$rows = '';
		foreach ( self::decode( $order->answers ?? '' ) as $a ) {
			$rows .= BFES_Emails::row( $a['label'], $a['value'] );
		}
		foreach ( BFES_Orders::tickets( (int) $order->id ) as $t ) {
			$ans = self::decode( $t->answers ?? '' );
			if ( $ans ) {
				$rows .= BFES_Emails::row( $t->holder_name . ' (' . $t->code . ')', self::text( $ans, "\n" ) );
			}
		}
		return '' === $rows ? '' : '<h3 style="margin:28px 0 8px;font-size:16px">' . esc_html__( 'Answers', 'artistlab-event-tickets-check-in' ) . '</h3><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:15px;white-space:pre-line">' . $rows . '</table>';
	}
}
