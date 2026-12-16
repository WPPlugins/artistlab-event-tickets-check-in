<?php
/**
 * Event Tickets → Add event / Edit event: one screen with a live preview.
 *
 *   Left    the sections (Event, When & where, Tickets, Programme, Settings) with a "ready to publish" checklist,
 *           Publish / Save draft (or Update / Unpublish), view the event
 *   Middle  the form, all sections one below the other
 *   Right   a live preview of the event card and of a ticket, updated as you type
 *
 * Saved with a normal form post (admin-post.php, nonce) through BFES_Event_Editor::save_fields(), so every ticket
 * rule still applies (stock not below sales, types with sales hidden instead of deleted). No build step.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_Event_Form {

	const NONCE = 'bfes_event_form';

	public function register() {
		add_action( 'admin_post_bfes_save_event', array( $this, 'save' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
	}

	/** The editor uses the whole width (the WordPress menu is folded away on it). */
	public static function body_class( $classes ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return 'bfes-event' === $page ? $classes . ' bfes-editor-screen' : $classes;
	}

	private static function sections() {
		return array(
			'event'     => __( 'Event', 'artistlab-event-tickets-check-in' ),
			'design'    => __( 'Design', 'artistlab-event-tickets-check-in' ),
			'when'      => __( 'When & where', 'artistlab-event-tickets-check-in' ),
			'tickets'   => __( 'Tickets', 'artistlab-event-tickets-check-in' ),
			'questions' => __( 'Questions', 'artistlab-event-tickets-check-in' ),
			'programme' => __( 'Programme', 'artistlab-event-tickets-check-in' ),
			'faq'       => __( 'FAQ', 'artistlab-event-tickets-check-in' ),
			'people'    => __( 'People', 'artistlab-event-tickets-check-in' ),
			'settings'  => __( 'Settings', 'artistlab-event-tickets-check-in' ),
		);
	}

	public static function page() {
		$id   = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$post = $id ? get_post( $id ) : null;
		if ( $id && ( ! $post || BFES_Events::TYPE !== $post->post_type ) ) {
			echo '<div class="wrap"><p>' . esc_html__( 'This event does not exist (any more).', 'artistlab-event-tickets-check-in' ) . ' <a href="' . esc_url( BFES_Admin::url( 'bfes-events' ) ) . '">' . esc_html__( 'All events', 'artistlab-event-tickets-check-in' ) . '</a></p></div>';
			return;
		}
		if ( ! current_user_can( 'edit_others_posts' ) || ( $post && ! current_user_can( 'edit_post', $post->ID ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to edit this event.', 'artistlab-event-tickets-check-in' ) );
		}
		$tz      = $post ? BFES_Events::timezone( $post->ID ) : wp_timezone();
		$meta    = static function ( $k ) use ( $post ) { return $post ? (string) get_post_meta( $post->ID, $k, true ) : ''; };
		$v       = static function ( $k ) use ( $meta ) { return esc_attr( $meta( $k ) ); };
		$start   = (int) $meta( '_bfes_start' );
		$end     = (int) $meta( '_bfes_end' );
		$local   = static function ( $ts, $fmt ) use ( $tz ) { return $ts ? ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( $fmt ) : ''; };
		$mode    = $meta( '_bfes_mode' );
		$mode    = in_array( $mode, array( 'venue', 'online', 'hybrid' ), true ) ? $mode : ( $meta( '_bfes_online' ) ? 'online' : 'venue' );
		$thumb   = $post ? (int) get_post_thumbnail_id( $post ) : 0;
		$types   = $post ? BFES_Ticket_Types::for_event( $post->ID ) : array();
		$status  = $post ? $post->post_status : 'draft';
		$is_live = in_array( $status, array( 'publish', 'future', 'private' ), true );
		$terms   = get_terms( array( 'taxonomy' => BFES_Events::TAXONOMY, 'hide_empty' => false ) );
		$mine    = $post ? wp_get_object_terms( $post->ID, BFES_Events::TAXONOMY, array( 'fields' => 'ids' ) ) : array();
		$prog    = $post ? BFES_Events::programme( $post->ID ) : array();
		$title   = $post && __( 'New event', 'artistlab-event-tickets-check-in' ) !== $post->post_title ? $post->post_title : '';

		echo '<div class="bfes-admin bfes-ed"><hr class="wp-header-end">';
		if ( $post && isset( $_GET['ai'] ) && get_post_meta( $post->ID, '_bfes_ai', true ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-info bfes-ai-made"><p>✦ ' . esc_html__( 'Drafted with AI. Check the texts, date, place and tickets, add a photo, then publish.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="bfes-event-form" novalidate>';
		echo '<input type="hidden" name="action" value="bfes_save_event"><input type="hidden" name="id" value="' . (int) $id . '">';
		wp_nonce_field( self::NONCE );

		// Left: sections, checklist, actions.
		echo '<aside class="bfes-ed-rail"><a class="bfes-ed-back" href="' . esc_url( BFES_Admin::url( 'bfes-events' ) ) . '">← ' . esc_html__( 'All events', 'artistlab-event-tickets-check-in' ) . '</a>'
			. '<p class="bfes-ed-kicker">' . esc_html( $post ? __( 'Editing', 'artistlab-event-tickets-check-in' ) : __( 'New event', 'artistlab-event-tickets-check-in' ) ) . '</p>'
			. '<h1 class="bfes-ed-h1" data-live-title>' . esc_html( '' !== $title ? $title : __( 'Untitled event', 'artistlab-event-tickets-check-in' ) ) . '</h1>'
			. '<p class="bfes-ed-state"><span class="bfes-stamp is-' . esc_attr( $is_live ? 'live' : 'draft' ) . '">' . esc_html( $is_live ? __( 'On sale', 'artistlab-event-tickets-check-in' ) : __( 'Draft', 'artistlab-event-tickets-check-in' ) ) . '</span></p>'
			. '<nav class="bfes-ed-nav" aria-label="' . esc_attr__( 'Sections', 'artistlab-event-tickets-check-in' ) . '"><ol>';
		foreach ( self::sections() as $k => $label ) {
			echo '<li><a href="#bfes-sec-' . esc_attr( $k ) . '" data-nav="' . esc_attr( $k ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo '</ol></nav><div class="bfes-ed-check"><p>' . esc_html__( 'Ready to publish?', 'artistlab-event-tickets-check-in' ) . '</p><ul>'
			. '<li data-check="title">' . esc_html__( 'A name', 'artistlab-event-tickets-check-in' ) . '</li>'
			. '<li data-check="date">' . esc_html__( 'A date and start time', 'artistlab-event-tickets-check-in' ) . '</li>'
			. '<li data-check="place">' . esc_html__( 'A place or online link', 'artistlab-event-tickets-check-in' ) . '</li>'
			. '<li data-check="tickets">' . esc_html__( 'At least one ticket', 'artistlab-event-tickets-check-in' ) . '</li></ul></div><div class="bfes-ed-actions">';
		if ( $is_live ) {
			echo '<button type="submit" name="do" value="publish" class="bfes-btn-ink">' . esc_html__( 'Update', 'artistlab-event-tickets-check-in' ) . '</button>'
				. '<a class="bfes-btn-line" href="' . esc_url( get_permalink( $post ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View event', 'artistlab-event-tickets-check-in' ) . ' ↗</a>'
				. '<button type="submit" name="do" value="draft" class="bfes-btn-text">' . esc_html__( 'Unpublish (back to draft)', 'artistlab-event-tickets-check-in' ) . '</button>';
		} else {
			echo '<button type="submit" name="do" value="publish" class="bfes-btn-ink">' . esc_html__( 'Publish', 'artistlab-event-tickets-check-in' ) . '</button>'
				. '<button type="submit" name="do" value="draft" class="bfes-btn-line">' . esc_html__( 'Save draft', 'artistlab-event-tickets-check-in' ) . '</button>';
		}
		echo '</div></aside>';

		// Middle: the form.
		echo '<div class="bfes-ed-main">';
		$msg  = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msgs = array(
			'saved'     => array( 'ok', __( 'Saved.', 'artistlab-event-tickets-check-in' ) ),
			'published' => array( 'ok', __( 'Published. The event is on sale.', 'artistlab-event-tickets-check-in' ) ),
			'nodate'    => array( 'warn', __( 'Saved as a draft: it needs a name and a date before it can be published.', 'artistlab-event-tickets-check-in' ) ),
			'notickets' => array( 'warn', __( 'Published, but there are no tickets yet, so nobody can book. Add one under Tickets.', 'artistlab-event-tickets-check-in' ) ),
		);
		if ( isset( $msgs[ $msg ] ) ) {
			echo '<div class="bfes-ed-msg is-' . esc_attr( $msgs[ $msg ][0] ) . '" role="status">' . esc_html( $msgs[ $msg ][1] ) . ( 'publish' === $status && 'nodate' !== $msg ? ' <a href="' . esc_url( get_permalink( $post ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View event', 'artistlab-event-tickets-check-in' ) . '</a>' : '' ) . '</div>';
		}

		// Event.
		echo self::open( 'event', __( 'Event', 'artistlab-event-tickets-check-in' ), __( 'What it is, how it looks.', 'artistlab-event-tickets-check-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p class="bfes-f"><label for="bfes-title">' . esc_html__( 'Name', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-title" name="title" class="bfes-in bfes-in--title" maxlength="200" value="' . esc_attr( $title ) . '" placeholder="' . esc_attr__( 'Bollywood Night Berlin', 'artistlab-event-tickets-check-in' ) . '" autocomplete="off"></p>';
		echo '<div class="bfes-f"><span class="bfes-lbl">' . esc_html__( 'Poster', 'artistlab-event-tickets-check-in' ) . '</span><div class="bfes-drop' . ( $thumb ? ' has-image' : '' ) . '" data-poster tabindex="0" role="button" aria-label="' . esc_attr__( 'Choose or drop the event poster', 'artistlab-event-tickets-check-in' ) . '"><input type="hidden" name="thumbnail" value="' . (int) $thumb . '">'
			. '<div class="bfes-drop__img">' . ( $thumb ? wp_get_attachment_image( $thumb, 'medium_large', false, array( 'alt' => '' ) ) : '' ) . '</div>'
			. '<p class="bfes-drop__empty"><strong>' . esc_html__( 'Drop the poster here', 'artistlab-event-tickets-check-in' ) . '</strong><span>' . esc_html__( 'or click to choose from the media library · wide images work best (1200 × 630)', 'artistlab-event-tickets-check-in' ) . '</span></p>'
			. '<p class="bfes-drop__busy" hidden>' . esc_html__( 'Uploading…', 'artistlab-event-tickets-check-in' ) . '</p></div>'
			. '<button type="button" class="bfes-btn-text bfes-danger" data-poster-remove' . ( $thumb ? '' : ' hidden' ) . '>' . esc_html__( 'Remove poster', 'artistlab-event-tickets-check-in' ) . '</button></div>';
		echo self::gallery( 'gallery', $post ? BFES_Events::ids( $post->ID, '_bfes_gallery' ) : array(), __( 'Photos', 'artistlab-event-tickets-check-in' ), __( 'Impressions of the night: shown as a gallery on the event page. Choose or drop several at once; drag to change the order.', 'artistlab-event-tickets-check-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::video( $post ? (int) get_post_meta( $post->ID, '_bfes_video', true ) : 0, $meta( '_bfes_video_url' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="bfes-f"><label for="bfescontent">' . esc_html__( 'Description', 'artistlab-event-tickets-check-in' ) . '</label>';
		wp_editor( $post ? $post->post_content : '', 'bfescontent', array( 'textarea_name' => 'content', 'textarea_rows' => 8, 'media_buttons' => true, 'quicktags' => true ) );
		echo '</div><p class="bfes-f"><label for="bfes-excerpt">' . esc_html__( 'One-line teaser', 'artistlab-event-tickets-check-in' ) . ' <em>' . esc_html__( 'optional', 'artistlab-event-tickets-check-in' ) . '</em></label><input id="bfes-excerpt" name="excerpt" class="bfes-in" maxlength="300" value="' . esc_attr( $post ? $post->post_excerpt : '' ) . '" placeholder="' . esc_attr__( 'Shown in event lists and when the link is shared', 'artistlab-event-tickets-check-in' ) . '"></p>';
		echo '<div class="bfes-f"><span class="bfes-lbl">' . esc_html__( 'Categories', 'artistlab-event-tickets-check-in' ) . '</span><div class="bfes-tags">';
		foreach ( is_array( $terms ) ? $terms : array() as $t ) {
			echo '<label class="bfes-tag"><input type="checkbox" name="categories[]" value="' . (int) $t->term_id . '"' . checked( in_array( (int) $t->term_id, $mine, true ), true, false ) . '><span>' . esc_html( $t->name ) . '</span></label>';
		}
		echo '<input class="bfes-in bfes-in--tag" name="new_category" maxlength="60" placeholder="' . esc_attr__( '+ new', 'artistlab-event-tickets-check-in' ) . '" aria-label="' . esc_attr__( 'New category', 'artistlab-event-tickets-check-in' ) . '"></div></div>';
		echo '<p class="bfes-f"><label for="bfes-org">' . esc_html__( 'Organiser', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-org" name="organiser" class="bfes-in" value="' . $v( '_bfes_organiser' ) . '" placeholder="' . esc_attr( get_bloginfo( 'name' ) ) . '"></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</section>';

		// Design: how the event page looks (pictures of the designs to choose from).
		echo self::open( 'design', __( 'Design', 'artistlab-event-tickets-check-in' ), __( 'How the event page looks. Pick one of your designs or a ready-made one; change it any time.', 'artistlab-event-tickets-check-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo BFES_Admin_Templates::event_picker( $post ? $post->ID : 0 ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.

		// When & where.
		echo self::open( 'when', __( 'When & where', 'artistlab-event-tickets-check-in' ), __( 'In the event\'s own time zone.', 'artistlab-event-tickets-check-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="bfes-row">'
			. '<p class="bfes-f"><label for="bfes-sd">' . esc_html__( 'Date', 'artistlab-event-tickets-check-in' ) . '</label><input type="date" id="bfes-sd" name="start_date" class="bfes-in" value="' . esc_attr( $local( $start, 'Y-m-d' ) ) . '"></p>'
			. '<p class="bfes-f"><label for="bfes-st">' . esc_html__( 'Doors / start', 'artistlab-event-tickets-check-in' ) . '</label><input type="time" id="bfes-st" name="start_time" class="bfes-in" value="' . esc_attr( $local( $start, 'H:i' ) ) . '"></p>'
			. '<p class="bfes-f"><label for="bfes-et">' . esc_html__( 'Ends', 'artistlab-event-tickets-check-in' ) . '</label><input type="time" id="bfes-et" name="end_time" class="bfes-in" value="' . esc_attr( $end && $end !== $start ? $local( $end, 'H:i' ) : '' ) . '"></p></div>'
			. '<p class="bfes-note">' . esc_html__( 'Ends after midnight? Just enter the end time: 03:00 after a 21:00 start means the next morning.', 'artistlab-event-tickets-check-in' ) . '</p>';
		$multi = $end && $end !== $start && ( $local( $end, 'Y-m-d' ) !== $local( $start, 'Y-m-d' ) ) && ( $end - $start > DAY_IN_SECONDS );
		echo '<details class="bfes-more"' . ( $multi ? ' open' : '' ) . '><summary>' . esc_html__( 'Runs over several days, or another time zone?', 'artistlab-event-tickets-check-in' ) . '</summary><div class="bfes-row">'
			. '<p class="bfes-f"><label for="bfes-ed">' . esc_html__( 'Last day', 'artistlab-event-tickets-check-in' ) . '</label><input type="date" id="bfes-ed" name="end_date" class="bfes-in" value="' . esc_attr( $multi ? $local( $end, 'Y-m-d' ) : '' ) . '"></p>';
		$zones = '';
		foreach ( array_unique( array_merge( array( $tz->getName(), wp_timezone_string() ), DateTimeZone::listIdentifiers() ) ) as $z ) {
			if ( false === strpos( $z, '/' ) && 'UTC' !== $z ) {
				continue;
			}
			$zones .= '<option value="' . esc_attr( $z ) . '"' . selected( $z, $tz->getName(), false ) . '>' . esc_html( str_replace( '_', ' ', $z ) ) . '</option>';
		}
		echo '<p class="bfes-f bfes-f--wide"><label for="bfes-tz">' . esc_html__( 'Time zone', 'artistlab-event-tickets-check-in' ) . '</label><select id="bfes-tz" name="tz" class="bfes-in">' . $zones . '</select></p></div></details>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::repeat_block( $post, $tz ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		$modes = array(
			'venue'  => __( 'At a venue', 'artistlab-event-tickets-check-in' ),
			'online' => __( 'Online', 'artistlab-event-tickets-check-in' ),
			'hybrid' => __( 'Both', 'artistlab-event-tickets-check-in' ),
		);
		echo '<fieldset class="bfes-f"><legend class="bfes-lbl">' . esc_html__( 'Where', 'artistlab-event-tickets-check-in' ) . '</legend><div class="bfes-pick">';
		foreach ( $modes as $k => $label ) {
			echo '<label><input type="radio" name="mode" value="' . esc_attr( $k ) . '"' . checked( $mode, $k, false ) . '><span>' . esc_html( $label ) . '</span></label>';
		}
		echo '</div></fieldset><div data-show="venue hybrid"' . ( 'online' === $mode ? ' hidden' : '' ) . '>'
			. '<p class="bfes-f"><label for="bfes-venue">' . esc_html__( 'Venue', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-venue" name="venue" class="bfes-in" value="' . $v( '_bfes_venue' ) . '" placeholder="' . esc_attr__( 'Surprise Club', 'artistlab-event-tickets-check-in' ) . '"></p>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<div class="bfes-row bfes-row--2"><p class="bfes-f"><label for="bfes-address">' . esc_html__( 'Address', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-address" name="address" class="bfes-in" value="' . $v( '_bfes_address' ) . '" placeholder="' . esc_attr__( 'Street 1, 10115 Berlin', 'artistlab-event-tickets-check-in' ) . '"></p>' // phpcs:ignore WordPress.Security.EscapeOutput
			. '<p class="bfes-f"><label for="bfes-city">' . esc_html__( 'City', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-city" name="city" class="bfes-in" value="' . $v( '_bfes_city' ) . '" placeholder="Berlin"></p></div>' // phpcs:ignore WordPress.Security.EscapeOutput
			. self::gallery( 'venue_photos', $post ? BFES_Events::ids( $post->ID, '_bfes_venue_photos' ) : array(), __( 'Venue photos', 'artistlab-event-tickets-check-in' ), __( 'The room, the entrance, the bar: helps people find it and know what to expect.', 'artistlab-event-tickets-check-in' ) ) . '</div>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- self::gallery() escapes its parts.
			. '<p class="bfes-f" data-show="online hybrid"' . ( 'venue' === $mode ? ' hidden' : '' ) . '><label for="bfes-url">' . esc_html__( 'Online link', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-url" type="url" name="online_url" class="bfes-in" value="' . $v( '_bfes_online_url' ) . '" placeholder="https://"><span class="bfes-note">' . esc_html__( 'Private: only people with a ticket get it, on the ticket and in the email.', 'artistlab-event-tickets-check-in' ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</section>';

		// Tickets.
		echo self::open( 'tickets', __( 'Tickets', 'artistlab-event-tickets-check-in' ), __( 'Price 0 is free. Empty stock is unlimited. Never oversold.', 'artistlab-event-tickets-check-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="bfes-stubs" data-tickets>';
		$i = 0;
		foreach ( $types as $r ) {
			echo self::ticket_card( $i++, $r, $tz ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		}
		echo '</div><p class="bfes-empty-line" data-ticket-empty' . ( $types ? ' hidden' : '' ) . '>' . esc_html__( 'No tickets yet.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<p class="bfes-adds"><button type="button" class="bfes-btn-line" data-ticket-add="paid">' . esc_html__( '+ Paid ticket', 'artistlab-event-tickets-check-in' ) . '</button> <button type="button" class="bfes-btn-line" data-ticket-add="free">' . esc_html__( '+ Free ticket', 'artistlab-event-tickets-check-in' ) . '</button></p>'
			. '<template id="bfes-ticket-template">' . self::ticket_card( '__i__', null, $tz ) . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput
		do_action( 'bfes_event_form_tickets', $post ); // ArtistLab Event Tickets Pro: the seating plan.
		echo '</section>';

		// Checkout questions.
		$questions = $post ? BFES_Questions::for_event( $post->ID ) : array();
		echo self::open( 'questions', __( 'Checkout questions', 'artistlab-event-tickets-check-in' ), __( 'Optional. Ask buyers something when they book: dietary needs, T-shirt size, how they heard about you. Answers show on the order, the attendee list and the CSV.', 'artistlab-event-tickets-check-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="bfes-qs" data-qs>';
		foreach ( $questions as $k => $q ) {
			echo self::question_row( $k, $q ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		}
		echo '</div><p class="bfes-empty-line" data-qs-empty' . ( $questions ? ' hidden' : '' ) . '>' . esc_html__( 'No questions: buyers only give their name and email.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<p class="bfes-adds"><button type="button" class="bfes-btn-line" data-q-add>' . esc_html__( '+ Add a question', 'artistlab-event-tickets-check-in' ) . '</button></p>'
			. '<template id="bfes-q-template">' . self::question_row( '__i__', array() ) . '</template></section>'; // phpcs:ignore WordPress.Security.EscapeOutput

		// Programme.
		echo self::open( 'programme', __( 'Programme', 'artistlab-event-tickets-check-in' ), __( 'Optional. Shown on the event page as a running order.', 'artistlab-event-tickets-check-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<ol class="bfes-runs" data-prog>';
		foreach ( array_values( $prog ) as $k => $p ) {
			echo self::prog_row( $k, $p ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		}
		echo '</ol><p class="bfes-empty-line" data-prog-empty' . ( $prog ? ' hidden' : '' ) . '>' . esc_html__( 'Doors, DJs, performances, dinner: add them in order.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<p class="bfes-adds"><button type="button" class="bfes-btn-line" data-prog-add>' . esc_html__( '+ Add to the programme', 'artistlab-event-tickets-check-in' ) . '</button></p>'
			. '<template id="bfes-prog-template">' . self::prog_row( '__i__', array() ) . '</template></section>'; // phpcs:ignore WordPress.Security.EscapeOutput

		// FAQ.
		$faq = $post ? BFES_Events::faq( $post->ID ) : array();
		echo self::open( 'faq', __( 'FAQ', 'artistlab-event-tickets-check-in' ), __( 'Optional. Questions people ask before they buy: age limit, dress code, parking, re-entry, accessibility. Shown on the event page.', 'artistlab-event-tickets-check-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="bfes-qs" data-faqs>';
		foreach ( $faq as $k => $r ) {
			echo self::faq_row( $k, $r ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		}
		echo '</div><p class="bfes-empty-line" data-faq-empty' . ( $faq ? ' hidden' : '' ) . '>' . esc_html__( 'No questions yet.', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<p class="bfes-adds"><button type="button" class="bfes-btn-line" data-faq-add>' . esc_html__( '+ Add a question and answer', 'artistlab-event-tickets-check-in' ) . '</button></p>'
			. '<template id="bfes-faq-template">' . self::faq_row( '__i__', array() ) . '</template></section>'; // phpcs:ignore WordPress.Security.EscapeOutput

		// People.
		echo self::open( 'people', __( 'People', 'artistlab-event-tickets-check-in' ), __( 'Optional. Speakers and organisers with photo, bio and links on the event page.', 'artistlab-event-tickets-check-in' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo BFES_Admin_People::event_section_html( $post ? $post->ID : 0 ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.

		// Settings.
		echo self::open( 'settings', __( 'Settings', 'artistlab-event-tickets-check-in' ), '' ); // phpcs:ignore WordPress.Security.EscapeOutput
		do_action( 'bfes_event_form_settings', $post ); // ArtistLab Event Tickets Pro: tracking IDs for this event.
		echo '<p class="bfes-f"><label for="bfes-slug">' . esc_html__( 'Web address', 'artistlab-event-tickets-check-in' ) . '</label><span class="bfes-url"><span>' . esc_html( trailingslashit( home_url( apply_filters( 'bfes_event_slug', 'event' ) ) ) ) . '</span><input id="bfes-slug" name="slug" class="bfes-in" value="' . esc_attr( $post ? $post->post_name : '' ) . '" placeholder="' . esc_attr__( 'made from the name', 'artistlab-event-tickets-check-in' ) . '"></span><span class="bfes-note">' . esc_html__( 'Changing it later breaks links that were already shared.', 'artistlab-event-tickets-check-in' ) . '</span></p>'
			. '<p class="bfes-f"><label for="bfes-contact">' . esc_html__( 'Contact for questions', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-contact" type="email" name="contact" class="bfes-in" value="' . $v( '_bfes_contact' ) . '" placeholder="' . esc_attr( BFES_Settings::reply_to() ) . '"><span class="bfes-note">' . esc_html__( 'Printed on the tickets; replies to the ticket emails go here.', 'artistlab-event-tickets-check-in' ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		$default_terms = trim( (string) get_option( 'bfes_default_terms', '' ) );
		echo '<div class="bfes-f"><label for="bfes-terms">' . esc_html__( 'Terms and conditions', 'artistlab-event-tickets-check-in' ) . '</label>'
			. '<textarea id="bfes-terms" name="event_terms" class="bfes-in" rows="7" placeholder="' . esc_attr( '' !== $default_terms ? __( 'Empty: your default terms from Event Tickets → Settings are used.', 'artistlab-event-tickets-check-in' ) : __( 'For example: entry from 18, no refunds, the door policy, photos may be taken…', 'artistlab-event-tickets-check-in' ) ) . '">' . esc_textarea( $meta( '_bfes_terms' ) ) . '</textarea>'
			. '<span class="bfes-note">' . esc_html__( 'Buyers must tick "I accept" at checkout; each order keeps the exact text they accepted. Shown on the event page too. Simple formatting (bold, links, lists) is allowed.', 'artistlab-event-tickets-check-in' ) . '</span></div>';
		if ( $post ) {
			echo '<p class="bfes-f bfes-trash"><a class="bfes-danger" href="' . esc_url( (string) get_delete_post_link( $post->ID ) ) . '">' . esc_html__( 'Move this event to the trash', 'artistlab-event-tickets-check-in' ) . '</a><span class="bfes-note">' . esc_html__( 'Orders and tickets stay. You can restore it from the trash.', 'artistlab-event-tickets-check-in' ) . '</span></p>';
		}
		echo '</section></div>';

		// Right: live preview.
		$img = $thumb ? (string) wp_get_attachment_image_url( $thumb, 'medium_large' ) : '';
		echo '<aside class="bfes-ed-preview" aria-label="' . esc_attr__( 'Preview', 'artistlab-event-tickets-check-in' ) . '"><p class="bfes-ed-kicker">' . esc_html__( 'How it looks', 'artistlab-event-tickets-check-in' ) . '</p>'
			. '<article class="bfes-pv-card"><div class="bfes-pv-poster" data-pv-poster' . ( $img ? ' style="background-image:url(' . esc_url( $img ) . ')"' : '' ) . '></div><div class="bfes-pv-body">'
			. '<p class="bfes-pv-when" data-pv-when></p><h3 class="bfes-pv-title" data-pv-title></h3><p class="bfes-pv-where" data-pv-where></p><p class="bfes-pv-price" data-pv-price></p></div></article>'
			. '<article class="bfes-pv-ticket" aria-hidden="true"><div class="bfes-pv-ticket__main"><p class="bfes-pv-label">' . esc_html__( 'Ticket', 'artistlab-event-tickets-check-in' ) . '</p><p class="bfes-pv-ttitle" data-pv-title></p><p class="bfes-pv-small" data-pv-when></p><p class="bfes-pv-small" data-pv-where></p></div>'
			. '<div class="bfes-pv-ticket__stub"><span class="bfes-pv-qr"></span><p class="bfes-pv-type" data-pv-type></p><p class="bfes-pv-code">K7QM-3XRA</p></div></article>'
			. '<p class="bfes-note">' . esc_html__( 'A sketch: the real event page uses your theme.', 'artistlab-event-tickets-check-in' ) . '</p></aside>';
		echo '</form></div>';
	}

	/** A photo list: choose several, drop several, drag to reorder, remove. */
	private static function gallery( $name, array $ids, $label, $hint ) {
		$items = '';
		foreach ( $ids as $aid ) {
			$items .= self::gallery_item( $aid );
		}
		return '<div class="bfes-f"><span class="bfes-lbl">' . esc_html( $label ) . '</span><div class="bfes-gal" data-gallery="' . esc_attr( $name ) . '"><input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( implode( ',', $ids ) ) . '">'
			. '<ul class="bfes-gal__list">' . $items . '</ul>'
			. '<div class="bfes-gal__drop" tabindex="0" role="button" data-gallery-add><strong>' . esc_html__( '+ Add photos', 'artistlab-event-tickets-check-in' ) . '</strong><span>' . esc_html__( 'drop them here or click to choose', 'artistlab-event-tickets-check-in' ) . '</span></div>'
			. '<p class="bfes-gal__busy" hidden></p></div><span class="bfes-note">' . esc_html( $hint ) . ' ' . esc_html__( 'They are made smaller automatically.', 'artistlab-event-tickets-check-in' ) . '</span></div>';
	}

	private static function gallery_item( $aid ) {
		$src = wp_get_attachment_image_url( $aid, 'thumbnail' );
		if ( ! $src ) {
			return '';
		}
		$note = BFES_Media::note( $aid );
		return '<li class="bfes-gal__item" data-id="' . (int) $aid . '" draggable="true" title="' . esc_attr( $note ) . '"><img src="' . esc_url( $src ) . '" alt="">'
			. ( '' !== $note ? '<small>' . esc_html( $note ) . '</small>' : '' )
			. '<button type="button" data-gallery-remove aria-label="' . esc_attr__( 'Remove this photo', 'artistlab-event-tickets-check-in' ) . '">×</button></li>';
	}

	/** A video: an uploaded file (made smaller when the server can) or a YouTube / Vimeo link. */
	private static function video( $aid, $url ) {
		$src  = $aid ? wp_get_attachment_url( $aid ) : '';
		$note = $aid ? BFES_Media::note( $aid ) : '';
		$can  = BFES_Media::can_shrink_video();
		return '<div class="bfes-f"><span class="bfes-lbl">' . esc_html__( 'Video', 'artistlab-event-tickets-check-in' ) . ' <em>' . esc_html__( 'optional', 'artistlab-event-tickets-check-in' ) . '</em></span><div class="bfes-vid" data-video><input type="hidden" name="video" value="' . (int) $aid . '">'
			. '<div class="bfes-vid__file"' . ( $src ? '' : ' hidden' ) . '><video src="' . esc_url( (string) $src ) . '" controls preload="metadata" playsinline></video><p><small data-video-note>' . esc_html( $note ) . '</small> <button type="button" class="bfes-btn-text bfes-danger" data-video-remove>' . esc_html__( 'Remove video', 'artistlab-event-tickets-check-in' ) . '</button></p></div>'
			. '<div class="bfes-gal__drop" tabindex="0" role="button" data-video-add' . ( $src ? ' hidden' : '' ) . '><strong>' . esc_html__( '+ Upload a video', 'artistlab-event-tickets-check-in' ) . '</strong><span>' . esc_html__( 'drop it here or click to choose (MP4, MOV, WebM)', 'artistlab-event-tickets-check-in' ) . '</span></div>'
			. '<p class="bfes-gal__busy" hidden></p>'
			. '<p class="bfes-f bfes-vid__or"><label for="bfes-vurl">' . esc_html__( '… or a YouTube / Vimeo link', 'artistlab-event-tickets-check-in' ) . '<input id="bfes-vurl" type="url" name="video_url" class="bfes-in" value="' . esc_attr( $url ) . '" placeholder="https://www.youtube.com/watch?v=…"></label></p></div>'
			. '<span class="bfes-note">' . esc_html( $can ? __( 'Uploaded videos are made smaller in the background (Full HD, same look, usually 50–80 % smaller).', 'artistlab-event-tickets-check-in' ) : __( 'Videos are used as uploaded. For long or big videos a YouTube or Vimeo link loads faster.', 'artistlab-event-tickets-check-in' ) ) . ' ' . esc_html__( 'YouTube and Vimeo only load after a visitor clicks play (privacy).', 'artistlab-event-tickets-check-in' ) . '</span></div>';
	}

	private static function open( $key, $title, $sub ) {
		return '<section class="bfes-sec" id="bfes-sec-' . esc_attr( $key ) . '" data-sec="' . esc_attr( $key ) . '"><header class="bfes-sec__head"><h2>' . esc_html( $title ) . '</h2>' . ( '' !== $sub ? '<p>' . esc_html( $sub ) . '</p>' : '' ) . '</header>';
	}

	/** One ticket type as a stub. $i is its index (or "__i__" in the template). */
	private static function ticket_card( $i, $r, DateTimeZone $tz ) {
		$n     = static function ( $field ) use ( $i ) { return 'tickets[' . $i . '][' . $field . ']'; };
		$sales = $r ? (int) $r->sold + (int) $r->held : 0;
		$more  = $r && ( $r->description || $r->sale_start || $r->sale_end || 1 !== (int) $r->min_per_order || 10 !== (int) $r->max_per_order || ! empty( $r->approval ) );
		$price = $r ? number_format( $r->price_cents / 100, 2, ',', '' ) : '';
		return '<div class="bfes-stub" data-ticket' . ( $sales ? ' data-has-sales' : '' ) . '>'
			. ( $r ? '<input type="hidden" name="' . esc_attr( $n( 'id' ) ) . '" value="' . (int) $r->id . '">' : '' )
			. '<div class="bfes-stub__main"><p class="bfes-f"><label>' . esc_html__( 'Ticket', 'artistlab-event-tickets-check-in' ) . '<input name="' . esc_attr( $n( 'name' ) ) . '" class="bfes-in" value="' . esc_attr( $r ? $r->name : '' ) . '" placeholder="' . esc_attr__( 'Regular', 'artistlab-event-tickets-check-in' ) . '" maxlength="190"></label></p>'
			. ( $r ? '<p class="bfes-stub__sales">' . esc_html( sprintf( /* translators: 1: sold, 2: reserved. */ __( '%1$d sold · %2$d reserved now', 'artistlab-event-tickets-check-in' ), $r->sold, $r->held ) ) . '</p>' : '' )
			. '<details class="bfes-more"' . ( $more ? ' open' : '' ) . '><summary>' . esc_html__( 'Note, sale period, per order, approval', 'artistlab-event-tickets-check-in' ) . '</summary><div class="bfes-row bfes-row--2">'
			. '<p class="bfes-f bfes-f--wide"><label>' . esc_html__( 'Note under the name', 'artistlab-event-tickets-check-in' ) . '<input name="' . esc_attr( $n( 'description' ) ) . '" class="bfes-in" value="' . esc_attr( $r ? (string) $r->description : '' ) . '" placeholder="' . esc_attr__( 'Includes a welcome drink', 'artistlab-event-tickets-check-in' ) . '"></label></p>'
			. '<p class="bfes-f"><label>' . esc_html__( 'On sale from', 'artistlab-event-tickets-check-in' ) . '<input type="datetime-local" name="' . esc_attr( $n( 'sale_start' ) ) . '" class="bfes-in" value="' . esc_attr( $r ? BFES_Ticket_Types::local( $r->sale_start, $tz ) : '' ) . '"></label></p>'
			. '<p class="bfes-f"><label>' . esc_html__( 'On sale until', 'artistlab-event-tickets-check-in' ) . '<input type="datetime-local" name="' . esc_attr( $n( 'sale_end' ) ) . '" class="bfes-in" value="' . esc_attr( $r ? BFES_Ticket_Types::local( $r->sale_end, $tz ) : '' ) . '"></label></p>'
			. '<p class="bfes-f"><label>' . esc_html__( 'At least, per order', 'artistlab-event-tickets-check-in' ) . '<input type="number" min="1" max="100" name="' . esc_attr( $n( 'min' ) ) . '" class="bfes-in" value="' . (int) ( $r ? $r->min_per_order : 1 ) . '"></label></p>'
			. '<p class="bfes-f"><label>' . esc_html__( 'At most, per order', 'artistlab-event-tickets-check-in' ) . '<input type="number" min="1" max="100" name="' . esc_attr( $n( 'max' ) ) . '" class="bfes-in" value="' . (int) ( $r ? $r->max_per_order : 10 ) . '"></label></p>'
			. '<p class="bfes-f bfes-f--wide bfes-approval"><label class="bfes-check"><input type="checkbox" name="' . esc_attr( $n( 'approval' ) ) . '" value="1"' . checked( $r && ! empty( $r->approval ), true, false ) . '> <span>' . esc_html__( 'Approve each booking (free tickets): people send a request, you approve or decline it, and only then are the tickets sent. Good for guest lists and RSVPs.', 'artistlab-event-tickets-check-in' ) . '</span></label></p>'
			. '</div></details></div>'
			. '<div class="bfes-stub__side"><p class="bfes-f"><label>' . esc_html__( 'Price €', 'artistlab-event-tickets-check-in' ) . '<input name="' . esc_attr( $n( 'price' ) ) . '" class="bfes-in bfes-in--num" inputmode="decimal" value="' . esc_attr( $price ) . '" placeholder="0,00"></label></p>'
			. '<p class="bfes-f"><label>' . esc_html__( 'Stock', 'artistlab-event-tickets-check-in' ) . '<input name="' . esc_attr( $n( 'capacity' ) ) . '" class="bfes-in bfes-in--num" type="number" min="0" step="1" value="' . esc_attr( $r && null !== $r->capacity ? (string) (int) $r->capacity : '' ) . '" placeholder="∞"></label></p>'
			. '<button type="button" class="bfes-btn-text bfes-danger" data-ticket-remove>' . esc_html__( 'Remove', 'artistlab-event-tickets-check-in' ) . '</button></div></div>';
	}

	/**
	 * "Repeats": the rule, and (once saved) the list of dates with a box to leave single dates out. A date of a
	 * series shows where it belongs instead.
	 */
	private static function repeat_block( $post, DateTimeZone $tz ) {
		$series = $post ? (int) get_post_meta( $post->ID, BFES_Recurring::SERIES, true ) : 0;
		if ( $series ) {
			$main = get_post( $series );
			return '<div class="bfes-rep bfes-rep--date"><p><strong>' . esc_html__( 'One date of a series.', 'artistlab-event-tickets-check-in' ) . '</strong> '
				. esc_html__( 'Changes you save here are for this date only; from then on the series no longer changes its texts, place or tickets (only its date and time).', 'artistlab-event-tickets-check-in' ) . '</p>'
				. ( $main ? '<p><a class="bfes-btn-line" href="' . esc_url( BFES_Admin::url( 'bfes-event', array( 'id' => $series ) ) ) . '">' . esc_html( sprintf( /* translators: %s: event name. */ __( 'Edit the whole series: %s', 'artistlab-event-tickets-check-in' ), $main->post_title ) ) . '</a></p>' : '' ) . '</div>';
		}
		$rule  = $post ? BFES_Recurring::rule( $post->ID ) : null;
		$r     = $rule ? $rule : array( 'freq' => '', 'every' => 1, 'days' => array(), 'monthly' => 'date', 'ends' => 'never', 'until' => '', 'count' => 10, 'skip' => array() );
		$start = $post ? (int) get_post_meta( $post->ID, '_bfes_start', true ) : 0;
		$first = $start ? ( new DateTimeImmutable( '@' . $start ) )->setTimezone( $tz ) : null;
		$freqs = array(
			''        => __( 'Does not repeat', 'artistlab-event-tickets-check-in' ),
			'daily'   => __( 'Every day', 'artistlab-event-tickets-check-in' ),
			'weekly'  => __( 'Every week', 'artistlab-event-tickets-check-in' ),
			'monthly' => __( 'Every month', 'artistlab-event-tickets-check-in' ),
		);
		$opts = '';
		foreach ( $freqs as $k => $label ) {
			$opts .= '<option value="' . esc_attr( $k ) . '"' . selected( $r['freq'], $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$days = '';
		$wd   = $r['days'] ? $r['days'] : ( $first ? array( (int) $first->format( 'N' ) ) : array() );
		for ( $d = 1; $d <= 7; $d++ ) {
			$days .= '<label><input type="checkbox" name="repeat[days][]" value="' . $d . '"' . checked( in_array( $d, $wd, true ), true, false ) . '><span>' . esc_html( wp_date( 'D', strtotime( 'monday this week 12:00 +' . ( $d - 1 ) . ' days' ) ) ) . '</span></label>';
		}
		$nth   = $first ? (int) ceil( (int) $first->format( 'j' ) / 7 ) : 1;
		$ords  = array( 1 => __( 'first', 'artistlab-event-tickets-check-in' ), 2 => __( 'second', 'artistlab-event-tickets-check-in' ), 3 => __( 'third', 'artistlab-event-tickets-check-in' ), 4 => __( 'fourth', 'artistlab-event-tickets-check-in' ), 5 => __( 'last', 'artistlab-event-tickets-check-in' ) );
		$html  = '<div class="bfes-rep" data-repeat><p class="bfes-f"><label for="bfes-rep">' . esc_html__( 'Repeats', 'artistlab-event-tickets-check-in' ) . '</label><select id="bfes-rep" name="repeat[freq]" class="bfes-in" data-rep-freq>' . $opts . '</select></p>'
			. '<div data-rep-on' . ( $rule ? '' : ' hidden' ) . '>'
			. '<p class="bfes-f bfes-rep__every"><label>' . esc_html__( 'Every', 'artistlab-event-tickets-check-in' ) . ' <input type="number" min="1" max="30" name="repeat[every]" class="bfes-in bfes-in--num" value="' . (int) $r['every'] . '"> '
			. '<span data-rep-unit="daily">' . esc_html__( 'day(s)', 'artistlab-event-tickets-check-in' ) . '</span><span data-rep-unit="weekly">' . esc_html__( 'week(s)', 'artistlab-event-tickets-check-in' ) . '</span><span data-rep-unit="monthly">' . esc_html__( 'month(s)', 'artistlab-event-tickets-check-in' ) . '</span></label></p>'
			. '<fieldset class="bfes-f" data-rep-show="weekly"><legend class="bfes-lbl">' . esc_html__( 'On', 'artistlab-event-tickets-check-in' ) . '</legend><div class="bfes-rep__days">' . $days . '</div></fieldset>'
			. '<p class="bfes-f" data-rep-show="monthly"><label for="bfes-rep-m">' . esc_html__( 'On', 'artistlab-event-tickets-check-in' ) . '</label><select id="bfes-rep-m" name="repeat[monthly]" class="bfes-in">'
			. '<option value="date"' . selected( $r['monthly'], 'date', false ) . ' data-rep-mdate>' . esc_html( $first ? sprintf( /* translators: %d: day of the month. */ __( 'Day %d of the month', 'artistlab-event-tickets-check-in' ), (int) $first->format( 'j' ) ) : __( 'The same day of the month', 'artistlab-event-tickets-check-in' ) ) . '</option>'
			. '<option value="weekday"' . selected( $r['monthly'], 'weekday', false ) . ' data-rep-mday>' . esc_html( $first ? sprintf( /* translators: 1: first/second/…/last, 2: weekday. */ __( 'The %1$s %2$s of the month', 'artistlab-event-tickets-check-in' ), $ords[ $nth ], wp_date( 'l', $first->getTimestamp(), $tz ) ) : __( 'The same weekday (for example the second Friday)', 'artistlab-event-tickets-check-in' ) ) . '</option></select></p>'
			. '<fieldset class="bfes-f"><legend class="bfes-lbl">' . esc_html__( 'Ends', 'artistlab-event-tickets-check-in' ) . '</legend><div class="bfes-rep__ends">'
			. '<label><input type="radio" name="repeat[ends]" value="never"' . checked( $r['ends'], 'never', false ) . '> ' . esc_html__( 'Never (dates are added a year ahead)', 'artistlab-event-tickets-check-in' ) . '</label>'
			. '<label><input type="radio" name="repeat[ends]" value="until"' . checked( $r['ends'], 'until', false ) . '> ' . esc_html__( 'On', 'artistlab-event-tickets-check-in' ) . ' <input type="date" name="repeat[until]" class="bfes-in" value="' . esc_attr( $r['until'] ) . '"></label>'
			. '<label><input type="radio" name="repeat[ends]" value="count"' . checked( $r['ends'], 'count', false ) . '> ' . esc_html__( 'After', 'artistlab-event-tickets-check-in' ) . ' <input type="number" min="2" max="100" name="repeat[count]" class="bfes-in bfes-in--num" value="' . (int) ( $r['count'] ? $r['count'] : 10 ) . '"> ' . esc_html__( 'dates', 'artistlab-event-tickets-check-in' ) . '</label></div></fieldset>';
		if ( $rule && $first ) {
			$html .= self::series_dates_html( $post->ID, $rule, $first );
		} else {
			$html .= '<p class="bfes-note">' . esc_html__( 'Each date becomes its own event with its own tickets, stock and guest list. Save to see the dates.', 'artistlab-event-tickets-check-in' ) . '</p>';
		}
		return $html . '</div></div>';
	}

	/** The coming dates of a series: links, bookings, and a box to leave a date out. */
	private static function series_dates_html( $id, array $rule, DateTimeImmutable $first ) {
		$all  = BFES_Recurring::dates( $first, array_merge( $rule, array( 'skip' => array() ) ) );
		$skip = array_flip( $rule['skip'] );
		$have = array();
		foreach ( BFES_Recurring::series_dates( $id, array( 'publish', 'draft', 'pending', 'private', 'future' ) ) as $did ) {
			$have[ wp_date( 'Y-m-d', (int) get_post_meta( $did, '_bfes_start', true ), BFES_Events::timezone( $did ) ) ] = $did;
		}
		$now  = time();
		$list = '';
		$n    = 0;
		$more = 0;
		foreach ( $all as $d ) {
			$key = $d->format( 'Y-m-d' );
			if ( $d->getTimestamp() < $now - DAY_IN_SECONDS && ! isset( $have[ $key ] ) ) {
				continue;
			}
			if ( ++$n > 40 ) {
				++$more;
				continue;
			}
			$did    = $have[ $key ] ?? 0;
			$sold   = 0;
			foreach ( $did ? BFES_Ticket_Types::for_event( $did, true ) : array() as $t ) {
				$sold += (int) $t->sold;
			}
			$booked = $did && $did !== (int) $id && BFES_Recurring::has_bookings( $did );
			$label  = wp_date( 'D, j M Y, H:i', $d->getTimestamp(), $d->getTimezone() );
			$list  .= '<li class="' . ( isset( $skip[ $key ] ) ? 'is-skipped' : '' ) . '"><span class="bfes-rep__date">' . esc_html( $label ) . '</span>'
				. '<span class="bfes-rep__sold">' . ( $did ? esc_html( sprintf( /* translators: %d: tickets sold. */ __( '%d sold', 'artistlab-event-tickets-check-in' ), $sold ) ) : '' ) . '</span>'
				. '<span class="bfes-rep__acts">' . ( $did && $did !== (int) $id ? '<a href="' . esc_url( BFES_Admin::url( 'bfes-event', array( 'id' => $did ) ) ) . '">' . esc_html__( 'Edit', 'artistlab-event-tickets-check-in' ) . '</a> <a href="' . esc_url( (string) get_permalink( $did ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View', 'artistlab-event-tickets-check-in' ) . '</a>' : '' )
				. ( $d == $first ? '<em>' . esc_html__( 'first date', 'artistlab-event-tickets-check-in' ) . '</em>' : ( $booked ? '<em>' . esc_html__( 'booked: kept', 'artistlab-event-tickets-check-in' ) . '</em>' : '<label><input type="checkbox" name="repeat[skip][]" value="' . esc_attr( $key ) . '"' . checked( isset( $skip[ $key ] ), true, false ) . '> ' . esc_html__( 'leave out', 'artistlab-event-tickets-check-in' ) . '</label>' ) ) // phpcs:ignore WordPress.PHP.StrictComparisons -- DateTime objects.
				. '</span></li>';
		}
		// Dates that no longer fit the rule but have bookings: kept, shown with the others.
		$listed = array_flip( array_map( static function ( $d ) { return $d->format( 'Y-m-d' ); }, $all ) );
		foreach ( $have as $key => $did ) {
			if ( ! isset( $listed[ $key ] ) && (int) get_post_meta( $did, '_bfes_start', true ) >= $now - DAY_IN_SECONDS ) {
				$sold = 0;
				foreach ( BFES_Ticket_Types::for_event( $did, true ) as $t ) {
					$sold += (int) $t->sold;
				}
				$list .= '<li class="is-kept"><span class="bfes-rep__date">' . esc_html( wp_date( 'D, j M Y, H:i', (int) get_post_meta( $did, '_bfes_start', true ), BFES_Events::timezone( $did ) ) ) . '</span>'
					. '<span class="bfes-rep__sold">' . esc_html( sprintf( /* translators: %d: tickets sold. */ __( '%d sold', 'artistlab-event-tickets-check-in' ), $sold ) ) . '</span>'
					. '<span class="bfes-rep__acts"><a href="' . esc_url( BFES_Admin::url( 'bfes-event', array( 'id' => $did ) ) ) . '">' . esc_html__( 'Edit', 'artistlab-event-tickets-check-in' ) . '</a> <a href="' . esc_url( (string) get_permalink( $did ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View', 'artistlab-event-tickets-check-in' ) . '</a><em>' . esc_html__( 'outside the rule, booked: kept', 'artistlab-event-tickets-check-in' ) . '</em></span></li>';
			}
		}
		$first_key = $first->format( 'Y-m-d' );
		foreach ( $rule['skip'] as $k ) { // Left-out dates that are past or beyond the list stay left out.
			if ( $k !== $first_key && false === strpos( $list, 'value="' . $k . '"' ) ) {
				$list .= '<li hidden><input type="checkbox" name="repeat[skip][]" value="' . esc_attr( $k ) . '" checked></li>';
			}
		}
		$sync  = get_post_meta( $id, '_bfes_series_sync', true );
		$count = count( array_filter( $all, static function ( $d ) use ( $skip ) { return ! isset( $skip[ $d->format( 'Y-m-d' ) ] ); } ) );
		return '<div class="bfes-rep__list"><p class="bfes-rep__sum"><strong>' . esc_html( BFES_Recurring::describe( $rule, $first ) ) . '</strong> · '
			. esc_html( sprintf( /* translators: %d: number of dates. */ _n( '%d date', '%d dates', $count, 'artistlab-event-tickets-check-in' ), $count ) ) . '</p>'
			. ( is_array( $sync ) && ! empty( $sync['kept'] ) ? '<p class="bfes-note">' . esc_html( sprintf( /* translators: %d: number of dates. */ _n( '%d date no longer fits the rule but has bookings, so it was kept. Cancel it from its own page if it doesn\'t take place.', '%d dates no longer fit the rule but have bookings, so they were kept. Cancel them from their own pages if they don\'t take place.', (int) $sync['kept'], 'artistlab-event-tickets-check-in' ), (int) $sync['kept'] ) ) . '</p>' : '' )
			. '<ol>' . $list . '</ol>' . ( $more ? '<p class="bfes-note">' . esc_html( sprintf( /* translators: %d: number of dates. */ _n( 'and %d more date', 'and %d more dates', $more, 'artistlab-event-tickets-check-in' ), $more ) ) . '</p>' : '' )
			. '<p class="bfes-note">' . esc_html__( 'Each date is its own event with its own tickets, stock and guest list. Saving here updates all coming dates; dates in the past stay as they were.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
	}

	/** One question and answer of the FAQ. */
	private static function faq_row( $i, array $r ) {
		$n = static function ( $f ) use ( $i ) { return 'faq[' . $i . '][' . $f . ']'; };
		return '<div class="bfes-q" data-faq-row><p class="bfes-f"><label>' . esc_html__( 'Question', 'artistlab-event-tickets-check-in' ) . '<input name="' . esc_attr( $n( 'q' ) ) . '" class="bfes-in" maxlength="300" value="' . esc_attr( $r['q'] ?? '' ) . '" placeholder="' . esc_attr__( 'Is there an age limit?', 'artistlab-event-tickets-check-in' ) . '"></label></p>'
			. '<p class="bfes-f"><label>' . esc_html__( 'Answer', 'artistlab-event-tickets-check-in' ) . '<textarea name="' . esc_attr( $n( 'a' ) ) . '" class="bfes-in" rows="3" maxlength="3000" placeholder="' . esc_attr__( 'Yes: entry from 18, please bring an ID.', 'artistlab-event-tickets-check-in' ) . '">' . esc_textarea( $r['a'] ?? '' ) . '</textarea></label></p>'
			. '<p class="bfes-q__foot"><span class="bfes-note">' . esc_html__( 'Simple formatting and links are allowed.', 'artistlab-event-tickets-check-in' ) . '</span>'
			. '<button type="button" class="bfes-btn-text" data-faq-up aria-label="' . esc_attr__( 'Move up', 'artistlab-event-tickets-check-in' ) . '">↑</button>'
			. '<button type="button" class="bfes-btn-text bfes-danger" data-faq-remove>' . esc_html__( 'Remove', 'artistlab-event-tickets-check-in' ) . '</button></p></div>';
	}

	/** One checkout question. $i is its index (or "__i__" in the template). */
	private static function question_row( $i, array $q ) {
		$n     = static function ( $f ) use ( $i ) { return 'questions[' . $i . '][' . $f . ']'; };
		$type  = $q['type'] ?? 'text';
		$types = '';
		foreach ( BFES_Questions::types() as $k => $label ) {
			$types .= '<option value="' . esc_attr( $k ) . '"' . selected( $type, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$per = $q['per'] ?? 'order';
		return '<div class="bfes-q" data-q-row><input type="hidden" name="' . esc_attr( $n( 'id' ) ) . '" value="' . esc_attr( $q['id'] ?? '' ) . '">'
			. '<div class="bfes-row bfes-row--2"><p class="bfes-f bfes-f--wide"><label>' . esc_html__( 'Question', 'artistlab-event-tickets-check-in' ) . '<input name="' . esc_attr( $n( 'label' ) ) . '" class="bfes-in" maxlength="200" value="' . esc_attr( $q['label'] ?? '' ) . '" placeholder="' . esc_attr__( 'Any food allergies?', 'artistlab-event-tickets-check-in' ) . '"></label></p>'
			. '<p class="bfes-f"><label>' . esc_html__( 'Answer', 'artistlab-event-tickets-check-in' ) . '<select name="' . esc_attr( $n( 'type' ) ) . '" class="bfes-in" data-q-type>' . $types . '</select></label></p>'
			. '<p class="bfes-f"><label>' . esc_html__( 'Asked', 'artistlab-event-tickets-check-in' ) . '<select name="' . esc_attr( $n( 'per' ) ) . '" class="bfes-in"><option value="order"' . selected( $per, 'order', false ) . '>' . esc_html__( 'Once per order', 'artistlab-event-tickets-check-in' ) . '</option><option value="guest"' . selected( $per, 'guest', false ) . '>' . esc_html__( 'For every ticket', 'artistlab-event-tickets-check-in' ) . '</option></select></label></p>'
			. '<p class="bfes-f bfes-f--wide" data-q-options' . ( in_array( $type, array( 'choice', 'multi' ), true ) ? '' : ' hidden' ) . '><label>' . esc_html__( 'Options, one per line', 'artistlab-event-tickets-check-in' ) . '<textarea name="' . esc_attr( $n( 'options' ) ) . '" class="bfes-in" rows="4" placeholder="' . esc_attr( __( 'Vegetarian', 'artistlab-event-tickets-check-in' ) . "\n" . __( 'Vegan', 'artistlab-event-tickets-check-in' ) . "\n" . __( 'No preference', 'artistlab-event-tickets-check-in' ) ) . '">' . esc_textarea( implode( "\n", $q['options'] ?? array() ) ) . '</textarea></label></p>'
			. '<p class="bfes-f bfes-f--wide"><label>' . esc_html__( 'Hint under the question (optional)', 'artistlab-event-tickets-check-in' ) . '<input name="' . esc_attr( $n( 'help' ) ) . '" class="bfes-in" maxlength="200" value="' . esc_attr( $q['help'] ?? '' ) . '"></label></p></div>'
			. '<p class="bfes-q__foot"><label class="bfes-q__req"><input type="checkbox" name="' . esc_attr( $n( 'required' ) ) . '" value="1"' . checked( ! empty( $q['required'] ), true, false ) . '> ' . esc_html__( 'Required', 'artistlab-event-tickets-check-in' ) . '</label>'
			. '<button type="button" class="bfes-btn-text" data-q-up aria-label="' . esc_attr__( 'Move up', 'artistlab-event-tickets-check-in' ) . '">↑</button>'
			. '<button type="button" class="bfes-btn-text bfes-danger" data-q-remove>' . esc_html__( 'Remove', 'artistlab-event-tickets-check-in' ) . '</button></p></div>';
	}

	private static function prog_row( $i, array $p ) {
		$n = static function ( $f ) use ( $i ) { return 'programme[' . $i . '][' . $f . ']'; };
		return '<li class="bfes-run" data-prog-row>'
			. '<p class="bfes-f bfes-run__time"><label class="screen-reader-text" for="bfes-pt-' . esc_attr( $i ) . '">' . esc_html__( 'Time', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-pt-' . esc_attr( $i ) . '" type="time" name="' . esc_attr( $n( 'time' ) ) . '" class="bfes-in" value="' . esc_attr( $p['time'] ?? '' ) . '"></p>'
			. '<div class="bfes-run__what"><input name="' . esc_attr( $n( 'title' ) ) . '" class="bfes-in" maxlength="120" value="' . esc_attr( $p['title'] ?? '' ) . '" placeholder="' . esc_attr__( 'What happens (e.g. Doors open)', 'artistlab-event-tickets-check-in' ) . '" aria-label="' . esc_attr__( 'What happens', 'artistlab-event-tickets-check-in' ) . '">'
			. '<input name="' . esc_attr( $n( 'who' ) ) . '" class="bfes-in" maxlength="120" value="' . esc_attr( $p['who'] ?? '' ) . '" placeholder="' . esc_attr__( 'Who (optional)', 'artistlab-event-tickets-check-in' ) . '" aria-label="' . esc_attr__( 'Who', 'artistlab-event-tickets-check-in' ) . '">'
			. '<input name="' . esc_attr( $n( 'note' ) ) . '" class="bfes-in bfes-run__note" maxlength="300" value="' . esc_attr( $p['note'] ?? '' ) . '" placeholder="' . esc_attr__( 'Note (optional)', 'artistlab-event-tickets-check-in' ) . '" aria-label="' . esc_attr__( 'Note', 'artistlab-event-tickets-check-in' ) . '"></div>'
			. '<button type="button" class="bfes-btn-text bfes-danger" data-prog-remove aria-label="' . esc_attr__( 'Remove from the programme', 'artistlab-event-tickets-check-in' ) . '">×</button></li>';
	}

	public function save() {
		check_admin_referer( self::NONCE );
		$id   = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$post = $id ? get_post( $id ) : null;
		if ( ! current_user_can( 'edit_others_posts' ) || ( $id && ( ! $post || BFES_Events::TYPE !== $post->post_type || ! current_user_can( 'edit_post', $id ) ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to edit this event.', 'artistlab-event-tickets-check-in' ) );
		}
		// Every field as plain text (line breaks kept); the three formatted fields are read on their own just below.
		$in = map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by map_deep().
		$in['content']     = isset( $_POST['content'] ) ? wp_kses_post( wp_unslash( $_POST['content'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_kses_post(), for everyone.
		$in['event_terms'] = isset( $_POST['event_terms'] ) ? wp_kses_post( wp_unslash( $_POST['event_terms'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_kses_post().
		$in['faq']         = array();
		foreach ( isset( $_POST['faq'] ) && is_array( $_POST['faq'] ) ? wp_unslash( $_POST['faq'] ) : array() as $row ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each part below.
			if ( is_array( $row ) ) {
				$in['faq'][] = array(
					'q' => sanitize_text_field( (string) ( $row['q'] ?? '' ) ),
					'a' => wp_kses_post( (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) ( $row['a'] ?? '' ) ) ), // Drop script/style with their contents, not only the tags.
				);
			}
		}
		$title = trim( sanitize_text_field( (string) ( $in['title'] ?? '' ) ) );
		$do    = sanitize_key( (string) ( $in['do'] ?? '' ) );
		$live  = $post && in_array( $post->post_status, array( 'publish', 'future', 'private' ), true );
		$date  = trim( (string) ( $in['start_date'] ?? '' ) );
		$want  = 'publish' === $do ? 'publish' : ( 'draft' === $do ? 'draft' : ( $live ? $post->post_status : 'draft' ) );
		$msg   = 'publish' === $do ? 'published' : 'saved';
		if ( 'publish' === $want && ( '' === $date || '' === $title ) ) {
			$want = 'draft';
			$msg  = 'nodate';
		}
		if ( 'publish' === $want && ! $live && ! current_user_can( 'publish_posts' ) ) {
			$want = 'pending';
		}
		$data = array(
			'post_type'    => BFES_Events::TYPE,
			'post_title'   => '' !== $title ? $title : __( 'New event', 'artistlab-event-tickets-check-in' ),
			'post_content' => $in['content'],
			'post_excerpt' => sanitize_text_field( (string) ( $in['excerpt'] ?? '' ) ),
			'post_status'  => $want,
		);
		$slug = sanitize_title( (string) ( $in['slug'] ?? '' ) );
		if ( '' !== $slug ) {
			$data['post_name'] = $slug;
		}
		if ( $post ) {
			$data['ID'] = $post->ID;
			$id         = wp_update_post( wp_slash( $data ), true );
		} else {
			$id = wp_insert_post( wp_slash( $data ), true );
		}
		if ( is_wp_error( $id ) || ! $id ) {
			wp_die( esc_html__( 'Sorry, the event could not be saved.', 'artistlab-event-tickets-check-in' ) );
		}

		$thumb = (int) ( $in['thumbnail'] ?? 0 );
		if ( $thumb && wp_attachment_is_image( $thumb ) ) {
			set_post_thumbnail( $id, $thumb );
		} else {
			delete_post_thumbnail( $id );
		}
		$cats = array_map( 'intval', (array) ( $in['categories'] ?? array() ) );
		$new  = trim( sanitize_text_field( (string) ( $in['new_category'] ?? '' ) ) );
		if ( '' !== $new && current_user_can( 'manage_categories' ) ) {
			$t = term_exists( $new, BFES_Events::TAXONOMY );
			$t = $t ? $t : wp_insert_term( $new, BFES_Events::TAXONOMY );
			if ( ! is_wp_error( $t ) ) {
				$cats[] = (int) $t['term_id'];
			}
		}
		wp_set_object_terms( $id, array_values( array_unique( array_filter( $cats ) ) ), BFES_Events::TAXONOMY );

		// Dates: an end time without a last day is on the start day, or the next morning if it is earlier.
		$st    = trim( (string) ( $in['start_time'] ?? '' ) );
		$ed    = trim( (string) ( $in['end_date'] ?? '' ) );
		$et    = trim( (string) ( $in['end_time'] ?? '' ) );
		$start = '' !== $date ? $date . ' ' . ( '' !== $st ? $st : '00:00' ) : '';
		$end   = '';
		if ( '' !== $date && ( '' !== $ed || '' !== $et ) ) {
			$end_day = '' !== $ed ? $ed : $date;
			if ( '' === $ed && '' !== $et && '' !== $st && $et <= $st ) {
				$end_day = gmdate( 'Y-m-d', strtotime( $date . ' +1 day' ) );
			}
			$end = $end_day . ' ' . ( '' !== $et ? $et : '23:59' );
		}
		$mode    = in_array( $in['mode'] ?? '', array( 'venue', 'online', 'hybrid' ), true ) ? $in['mode'] : 'venue';
		$tickets = array_values( array_filter( (array) ( $in['tickets'] ?? array() ), 'is_array' ) );
		BFES_Event_Editor::save_fields( $id, array(
			'start'     => $start,
			'end'       => $end,
			'tz'        => (string) ( $in['tz'] ?? '' ),
			'venue'     => 'online' === $mode ? '' : (string) ( $in['venue'] ?? '' ),
			'address'   => 'online' === $mode ? '' : (string) ( $in['address'] ?? '' ),
			'city'      => 'online' === $mode ? '' : (string) ( $in['city'] ?? '' ),
			'organiser' => (string) ( $in['organiser'] ?? '' ),
			'online'    => 'online' === $mode,
		), $tickets );
		update_post_meta( $id, '_bfes_mode', $mode );
		update_post_meta( $id, '_bfes_online_url', 'venue' === $mode ? '' : esc_url_raw( (string) ( $in['online_url'] ?? '' ) ) );
		update_post_meta( $id, '_bfes_contact', sanitize_email( (string) ( $in['contact'] ?? '' ) ) );
		foreach ( array( 'gallery' => '_bfes_gallery', 'venue_photos' => '_bfes_venue_photos' ) as $field => $key ) {
			$ids = array_filter( array_map( 'intval', explode( ',', (string) ( $in[ $field ] ?? '' ) ) ), 'wp_attachment_is_image' );
			update_post_meta( $id, $key, implode( ',', array_slice( array_values( array_unique( $ids ) ), 0, 60 ) ) );
		}
		$vid = (int) ( $in['video'] ?? 0 );
		update_post_meta( $id, '_bfes_video', $vid && 0 === strpos( (string) get_post_mime_type( $vid ), 'video/' ) ? $vid : 0 );
		update_post_meta( $id, '_bfes_video_url', esc_url_raw( trim( (string) ( $in['video_url'] ?? '' ) ), array( 'https', 'http' ) ) );
		$terms = trim( wp_kses_post( (string) ( $in['event_terms'] ?? '' ) ) );
		update_post_meta( $id, '_bfes_terms', $terms );
		BFES_Events::remember_terms( $terms, $id );

		$prog = array();
		foreach ( (array) ( $in['programme'] ?? array() ) as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$row = array(
				'time'  => preg_match( '/^\d{2}:\d{2}$/', (string) ( $p['time'] ?? '' ) ) ? $p['time'] : '',
				'title' => sanitize_text_field( (string) ( $p['title'] ?? '' ) ),
				'who'   => sanitize_text_field( (string) ( $p['who'] ?? '' ) ),
				'note'  => sanitize_text_field( (string) ( $p['note'] ?? '' ) ),
			);
			if ( '' !== $row['title'] || '' !== $row['who'] ) {
				$prog[] = $row;
			}
		}
		update_post_meta( $id, '_bfes_programme', wp_slash( wp_json_encode( $prog ) ) ); // wp_slash: update_post_meta() unslashes, which would break quotes in the JSON.
		BFES_Questions::save( $id, $in['questions'] ?? array() );
		BFES_Events::save_faq( $id, $in['faq'] ?? array() );

		$anchor = '';
		if ( 'published' === $msg && ! BFES_Ticket_Types::for_event( $id ) ) {
			$msg    = 'notickets';
			$anchor = '#bfes-sec-tickets';
		}
		BFES_Admin_People::save_event( $id, $in );
		BFES_Admin_Templates::event_save( $id, $in );
		do_action( 'bfes_event_form_save', $id, $in );
		do_action( 'bfes_event_saved', $id );
		wp_safe_redirect( BFES_Admin::url( 'bfes-event', array( 'id' => $id, 'msg' => $msg ) ) . $anchor );
		exit;
	}
}
