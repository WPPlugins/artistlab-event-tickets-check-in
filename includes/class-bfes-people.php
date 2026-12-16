<?php
/**
 * Speakers and organisers ("people"): post type bfes_person, categories bfes_person_cat ("DJ", "Keynote" …).
 *
 *   A person:  name, photo, job title, company, short bio (shown on cards), full bio, email and phone (private:
 *              for the organiser's team only), website, social links, roles (speaker, organiser), categories.
 *   An event:  _bfes_speakers and _bfes_organisers hold person ids in the chosen order.
 *   Front end: "Speakers" and "Organised by" sections on the event page (a card per person, the bio opens in a
 *              dialog), the person's own page (photo, bio, links, upcoming events), shortcode
 *              [bfes_speakers event="123" role="speaker|organiser" category="dj"] for any page.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_People {

	const TYPE     = 'bfes_person';
	const TAXONOMY = 'bfes_person_cat';
	const ROLES    = array( 'speaker', 'organiser' );
	const SOCIAL   = array( 'linkedin' => 'LinkedIn', 'instagram' => 'Instagram', 'x' => 'X', 'facebook' => 'Facebook', 'youtube' => 'YouTube', 'tiktok' => 'TikTok' );

	public function register() {
		add_action( 'init', array( __CLASS__, 'register_types' ) );
		add_filter( 'the_content', array( __CLASS__, 'person_content' ), 9 );
		add_shortcode( 'bfes_speakers', array( __CLASS__, 'shortcode' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function register_types() {
		register_post_type( self::TYPE, array(
			'labels'       => array(
				'name'          => __( 'Speakers & organisers', 'artistlab-event-tickets-check-in' ),
				'singular_name' => __( 'Person', 'artistlab-event-tickets-check-in' ),
			),
			'public'       => true,
			'show_ui'      => false, // Our own screens (Event Tickets → Speakers & organisers).
			'show_in_rest' => false,
			'has_archive'  => false,
			'rewrite'      => array( 'slug' => apply_filters( 'bfes_person_slug', 'speaker' ), 'with_front' => false ),
			'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail' ),
		) );
		register_taxonomy( self::TAXONOMY, self::TYPE, array(
			'labels'            => array( 'name' => __( 'Speaker categories', 'artistlab-event-tickets-check-in' ), 'singular_name' => __( 'Category', 'artistlab-event-tickets-check-in' ) ),
			'public'            => false,
			'show_ui'           => false,
			'hierarchical'      => false,
			'show_admin_column' => false,
		) );
	}

	/* ------------------------------------------------------------------ data */

	/** @return array|null */
	public static function get( $id ) {
		$p = get_post( (int) $id );
		if ( ! $p || self::TYPE !== $p->post_type || 'trash' === $p->post_status ) {
			return null;
		}
		$social = json_decode( (string) get_post_meta( $p->ID, '_bfes_social', true ), true );
		$cats   = wp_get_object_terms( $p->ID, self::TAXONOMY, array( 'fields' => 'names' ) );
		$photo  = (int) get_post_thumbnail_id( $p->ID );
		return array(
			'id'        => (int) $p->ID,
			'name'      => (string) $p->post_title, // Raw: escaped where shown (get_the_title() would add entities).
			'status'    => $p->post_status,
			'job_title' => (string) get_post_meta( $p->ID, '_bfes_job_title', true ),
			'company'   => (string) get_post_meta( $p->ID, '_bfes_company', true ),
			'email'     => (string) get_post_meta( $p->ID, '_bfes_email', true ),
			'phone'     => (string) get_post_meta( $p->ID, '_bfes_phone', true ),
			'website'   => (string) get_post_meta( $p->ID, '_bfes_website', true ),
			'social'    => is_array( $social ) ? array_intersect_key( $social, self::SOCIAL ) : array(),
			'roles'     => self::roles_of( $p->ID ),
			'categories' => is_wp_error( $cats ) ? array() : $cats,
			'short'     => (string) $p->post_excerpt,
			'bio'       => (string) $p->post_content,
			'photo_id'  => $photo,
			'photo'     => $photo ? (string) wp_get_attachment_image_url( $photo, 'medium' ) : '',
			'url'       => 'publish' === $p->post_status ? (string) get_permalink( $p ) : '',
		);
	}

	public static function roles_of( $id ) {
		return array_values( array_intersect( self::ROLES, explode( ',', (string) get_post_meta( (int) $id, '_bfes_roles', true ) ) ) );
	}

	/** "Head of Sound · Clubkombinat" */
	public static function line( array $p ) {
		return implode( ' · ', array_filter( array( $p['job_title'], $p['company'] ) ) );
	}

	/**
	 * Saves a person from a form or import.
	 *
	 * @param array $in { name, job_title, company, email, phone, website, social{}, roles[], categories[] or "a, b",
	 *                    short, bio, photo_id, status }
	 * @return int|WP_Error
	 */
	public static function save( array $in, $id = 0 ) {
		$name = trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) );
		if ( '' === $name ) {
			return new WP_Error( 'bfes_person_name', __( 'Please enter a name.', 'artistlab-event-tickets-check-in' ) );
		}
		$data = array(
			'post_type'    => self::TYPE,
			'post_title'   => mb_substr( $name, 0, 190 ),
			'post_excerpt' => mb_substr( sanitize_textarea_field( (string) ( $in['short'] ?? '' ) ), 0, 400 ),
			'post_content' => wp_kses_post( (string) ( $in['bio'] ?? '' ) ),
			'post_status'  => 'draft' === ( $in['status'] ?? '' ) ? 'draft' : 'publish',
		);
		// Only people who may publish put a profile online; for others it waits for review, as with posts.
		$pt = get_post_type_object( self::TYPE );
		if ( 'publish' === $data['post_status'] && ! current_user_can( $pt->cap->publish_posts ) && ! ( $id && 'publish' === get_post_status( $id ) ) ) {
			$data['post_status'] = 'pending';
		}
		if ( $id ) {
			$data['ID'] = (int) $id;
			$id         = wp_update_post( wp_slash( $data ), true );
		} else {
			$id = wp_insert_post( wp_slash( $data ), true );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$text = static function ( $v, $len = 190 ) { return mb_substr( trim( sanitize_text_field( (string) $v ) ), 0, $len ); };
		update_post_meta( $id, '_bfes_job_title', $text( $in['job_title'] ?? '' ) );
		update_post_meta( $id, '_bfes_company', $text( $in['company'] ?? '' ) );
		update_post_meta( $id, '_bfes_email', sanitize_email( (string) ( $in['email'] ?? '' ) ) );
		update_post_meta( $id, '_bfes_phone', $text( $in['phone'] ?? '', 40 ) );
		update_post_meta( $id, '_bfes_website', esc_url_raw( self::url_or_empty( $in['website'] ?? '' ) ) );
		$social = array();
		foreach ( self::SOCIAL as $k => $label ) {
			$u = self::url_or_empty( $in['social'][ $k ] ?? '' );
			if ( '' !== $u ) {
				$social[ $k ] = esc_url_raw( $u );
			}
		}
		update_post_meta( $id, '_bfes_social', wp_slash( wp_json_encode( $social ) ) );
		$roles = array_values( array_intersect( self::ROLES, array_map( 'strval', (array) ( $in['roles'] ?? array( 'speaker' ) ) ) ) );
		update_post_meta( $id, '_bfes_roles', implode( ',', $roles ? $roles : array( 'speaker' ) ) );
		if ( isset( $in['categories'] ) ) {
			$cats = is_array( $in['categories'] ) ? $in['categories'] : explode( ',', (string) $in['categories'] );
			$cats = array_values( array_filter( array_map( static function ( $c ) { return mb_substr( trim( sanitize_text_field( (string) $c ) ), 0, 60 ); }, $cats ), 'strlen' ) );
			wp_set_object_terms( $id, $cats, self::TAXONOMY, false );
		}
		if ( isset( $in['photo_id'] ) ) {
			$photo = (int) $in['photo_id'];
			if ( $photo && wp_attachment_is_image( $photo ) ) {
				set_post_thumbnail( $id, $photo );
			} else {
				delete_post_thumbnail( $id );
			}
		}
		return (int) $id;
	}

	/** "linkedin.com/in/x" → "https://linkedin.com/in/x"; nonsense → ''. */
	private static function url_or_empty( $u ) {
		$u = trim( (string) $u );
		if ( '' === $u ) {
			return '';
		}
		if ( ! preg_match( '#^https?://#i', $u ) ) {
			$u = 'https://' . ltrim( $u, '/' );
		}
		return wp_http_validate_url( $u ) ? $u : '';
	}

	/** People of an event in the chosen order ('speakers' | 'organisers'). @return array[] */
	public static function for_event( $event_id, $which = 'speakers', $published_only = true ) {
		$out = array();
		foreach ( BFES_Events::ids( (int) $event_id, 'organisers' === $which ? '_bfes_organisers' : '_bfes_speakers' ) as $id ) {
			$p = self::get( $id );
			if ( $p && ( ! $published_only || 'publish' === $p['status'] ) ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	public static function set_for_event( $event_id, $which, array $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $id ) { return self::TYPE === get_post_type( $id ); } ) ) );
		update_post_meta( (int) $event_id, 'organisers' === $which ? '_bfes_organisers' : '_bfes_speakers', implode( ',', array_slice( $ids, 0, 100 ) ) );
	}

	/** Events a person is on (as speaker or organiser), newest first. @return int[] */
	public static function events_of( $person_id, $upcoming_only = false ) {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( (string) (int) $person_id ) . '%';
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND p.post_status IN ('publish','future','draft','private') AND m.meta_key IN ('_bfes_speakers','_bfes_organisers') AND m.meta_value LIKE %s", BFES_Events::TYPE, $like ) ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( (array) $ids as $eid ) {
			$on = in_array( (int) $person_id, array_merge( BFES_Events::ids( (int) $eid, '_bfes_speakers' ), BFES_Events::ids( (int) $eid, '_bfes_organisers' ) ), true );
			if ( ! $on ) {
				continue; // "12" matched "112".
			}
			if ( $upcoming_only ) {
				$ev = BFES_Events::get( (int) $eid );
				if ( ! $ev || $ev['past'] || 'publish' !== get_post_status( (int) $eid ) ) {
					continue;
				}
			}
			$out[] = (int) $eid;
		}
		usort( $out, static function ( $a, $b ) { return (int) get_post_meta( $a, '_bfes_start', true ) <=> (int) get_post_meta( $b, '_bfes_start', true ); } );
		return $out;
	}

	/* ------------------------------------------------------------------ front end */

	private static function initials( $name ) {
		$parts = preg_split( '/\s+/', trim( $name ) );
		return mb_strtoupper( mb_substr( $parts[0] ?? '', 0, 1 ) . ( count( $parts ) > 1 ? mb_substr( end( $parts ), 0, 1 ) : '' ) );
	}

	private static function photo( array $p, $class = 'bfes-person__photo' ) {
		return $p['photo']
			? '<img class="' . esc_attr( $class ) . '" src="' . esc_url( $p['photo'] ) . '" alt="" loading="lazy" decoding="async">'
			: '<span class="' . esc_attr( $class ) . ' is-initials" aria-hidden="true">' . esc_html( self::initials( $p['name'] ) ) . '</span>';
	}

	public static function links( array $p ) {
		$out = '';
		if ( '' !== $p['website'] ) {
			$out .= '<a href="' . esc_url( $p['website'] ) . '" rel="noopener" target="_blank">' . esc_html__( 'Website', 'artistlab-event-tickets-check-in' ) . '</a>';
		}
		foreach ( $p['social'] as $k => $u ) {
			$out .= '<a href="' . esc_url( $u ) . '" rel="noopener" target="_blank">' . esc_html( self::SOCIAL[ $k ] ) . '</a>';
		}
		return '' !== $out ? '<p class="bfes-person__links">' . $out . '</p>' : '';
	}

	/** A card; the full bio opens in the page's dialog (tickets.js) when there is one. */
	public static function card( array $p ) {
		$has_more = '' !== trim( wp_strip_all_tags( $p['bio'] ) );
		$id       = 'bfes-bio-' . $p['id'];
		return '<li class="bfes-person">' . self::photo( $p )
			. '<div class="bfes-person__body"><p class="bfes-person__name">' . ( $p['url'] ? '<a href="' . esc_url( $p['url'] ) . '">' . esc_html( $p['name'] ) . '</a>' : esc_html( $p['name'] ) ) . '</p>'
			. ( '' !== self::line( $p ) ? '<p class="bfes-person__line">' . esc_html( self::line( $p ) ) . '</p>' : '' )
			. ( '' !== $p['short'] ? '<p class="bfes-person__short">' . esc_html( $p['short'] ) . '</p>' : '' )
			. ( $has_more ? '<details class="bfes-person__more"><summary>' . esc_html__( 'More about', 'artistlab-event-tickets-check-in' ) . ' ' . esc_html( strtok( $p['name'], ' ' ) ) . '</summary><div id="' . esc_attr( $id ) . '">' . wp_kses_post( wpautop( $p['bio'] ) ) . '</div></details>' : '' )
			. self::links( $p ) . '</div></li>';
	}

	/** "Speakers" / "Organised by" on the event page. */
	public static function event_section( $event_id, $which ) {
		$people = self::for_event( $event_id, $which );
		if ( ! $people ) {
			return '';
		}
		$title = 'organisers' === $which ? _nx( 'Organiser', 'Organised by', count( $people ), 'heading of the organiser cards', 'artistlab-event-tickets-check-in' ) : _n( 'Speaker', 'Speakers', count( $people ), 'artistlab-event-tickets-check-in' );
		$title = (string) apply_filters( 'bfes_people_title', $title, $which, $event_id );
		return '<section class="bfes-people bfes-people--' . esc_attr( $which ) . '"><h2 class="bfes-people__title">' . esc_html( $title ) . '</h2><ul class="bfes-people__list">' . implode( '', array_map( array( __CLASS__, 'card' ), $people ) ) . '</ul></section>';
	}

	/** [bfes_speakers event="123" role="speaker|organiser" category="DJ"] */
	public static function shortcode( $atts ) {
		$a = shortcode_atts( array( 'event' => 0, 'role' => 'speaker', 'category' => '', 'title' => '' ), $atts, 'bfes_speakers' );
		if ( (int) $a['event'] ) {
			$people = self::for_event( (int) $a['event'], 'organiser' === $a['role'] ? 'organisers' : 'speakers' );
		} else {
			$q = array( 'post_type' => self::TYPE, 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC', 'fields' => 'ids', 'meta_query' => array( array( 'key' => '_bfes_roles', 'value' => in_array( $a['role'], self::ROLES, true ) ? $a['role'] : 'speaker', 'compare' => 'LIKE' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			if ( '' !== $a['category'] ) {
				$q['tax_query'] = array( array( 'taxonomy' => self::TAXONOMY, 'field' => 'name', 'terms' => array_map( 'trim', explode( ',', $a['category'] ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			}
			$people = array_filter( array_map( array( __CLASS__, 'get' ), get_posts( $q ) ) );
		}
		if ( ! $people ) {
			return '';
		}
		wp_enqueue_style( 'bfes' );
		return '<section class="bfes-people">' . ( '' !== $a['title'] ? '<h2 class="bfes-people__title">' . esc_html( $a['title'] ) . '</h2>' : '' ) . '<ul class="bfes-people__list">' . implode( '', array_map( array( __CLASS__, 'card' ), $people ) ) . '</ul></section>';
	}

	/** A person's own page: photo, line, links, bio, upcoming events. */
	public static function person_content( $content ) {
		if ( ! is_singular( self::TYPE ) || ! in_the_loop() || ! is_main_query() || doing_filter( 'get_the_excerpt' ) ) { // Not inside an excerpt (see BFES_Frontend::event_content).
			return $content;
		}
		$p = self::get( get_the_ID() );
		if ( ! $p ) {
			return $content;
		}
		wp_enqueue_style( 'bfes' );
		$events = '';
		foreach ( self::events_of( $p['id'], true ) as $eid ) {
			$ev   = BFES_Events::get( $eid );
			$when = BFES_Events::when( $ev );
			$events .= '<li><a href="' . esc_url( $ev['url'] ) . '">' . esc_html( $ev['title'] ) . '</a><span>' . esc_html( trim( $when['date'] . ( '' !== $ev['venue'] ? ' · ' . $ev['venue'] : '' ) ) ) . '</span></li>';
		}
		return '<div class="bfes-profile">' . self::photo( $p, 'bfes-profile__photo' ) . '<div class="bfes-profile__head">'
			. ( '' !== self::line( $p ) ? '<p class="bfes-profile__line">' . esc_html( self::line( $p ) ) . '</p>' : '' )
			. ( $p['categories'] ? '<p class="bfes-profile__cats">' . implode( '', array_map( static function ( $c ) { return '<span>' . esc_html( $c ) . '</span>'; }, $p['categories'] ) ) . '</p>' : '' )
			. self::links( $p ) . '</div></div>'
			. ( '' !== $p['short'] ? '<p class="bfes-profile__short">' . esc_html( $p['short'] ) . '</p>' : '' )
			. $content
			. ( '' !== $events ? '<section class="bfes-profile__events"><h2>' . esc_html__( 'Upcoming events', 'artistlab-event-tickets-check-in' ) . '</h2><ul>' . $events . '</ul></section>' : '' );
	}

	/* ------------------------------------------------------------------ REST (event editor picker, quick add) */

	public static function routes() {
		$perm = static function () { return current_user_can( BFES_Admin_People::CAP ); }; // Lists drafts too: only for people who may see others' drafts.
		register_rest_route( BFES_Rest::NS, '/people', array(
			array(
				'methods'             => 'GET',
				'permission_callback' => $perm,
				'callback'            => static function ( WP_REST_Request $r ) {
					$q = array( 'post_type' => self::TYPE, 'post_status' => array( 'publish', 'pending', 'draft' ), 'numberposts' => 30, 'orderby' => 'title', 'order' => 'ASC', 'fields' => 'ids', 's' => sanitize_text_field( (string) $r['search'] ) );
					return array_values( array_map( static function ( $id ) {
						$p = self::get( $id );
						return array( 'id' => $p['id'], 'name' => $p['name'], 'line' => self::line( $p ), 'photo' => $p['photo'], 'roles' => $p['roles'] );
					}, get_posts( $q ) ) );
				},
			),
			array(
				'methods'             => 'POST',
				'permission_callback' => $perm,
				'callback'            => static function ( WP_REST_Request $r ) {
					$role = 'organiser' === $r['role'] ? 'organiser' : 'speaker';
					$id   = self::save( array( 'name' => (string) $r['name'], 'job_title' => (string) $r['job_title'], 'company' => (string) $r['company'], 'roles' => array( $role ) ) );
					if ( is_wp_error( $id ) ) {
						return new WP_Error( $id->get_error_code(), $id->get_error_message(), array( 'status' => 400 ) );
					}
					$p = self::get( $id );
					return array( 'id' => $p['id'], 'name' => $p['name'], 'line' => self::line( $p ), 'photo' => $p['photo'], 'roles' => $p['roles'] );
				},
			),
		) );
	}
}
