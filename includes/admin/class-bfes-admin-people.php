<?php
/**
 * Event Tickets → Speakers & organisers: two tabs (Speakers, Organisers), search, category chips, bulk delete,
 * CSV export and import, and the editor (photo, roles, bio, contact, links) with a live profile card.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_People {

	const PAGE = 'bfes-people';
	const CAP  = 'edit_others_posts'; // As for events: Editors and Administrators (they may see everyone's drafts).
	const CSV  = array( 'name', 'roles', 'job_title', 'company', 'email', 'phone', 'website', 'categories', 'short', 'linkedin', 'instagram', 'x', 'facebook', 'youtube', 'tiktok' );

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 13 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		foreach ( array( 'save', 'delete', 'bulk', 'export', 'import' ) as $a ) {
			add_action( 'admin_post_bfes_people_' . $a, array( $this, 'action_' . $a ) );
		}
	}

	public function menu() {
		add_submenu_page( BFES_Admin::SLUG, __( 'Speakers & organisers', 'artistlab-event-tickets-check-in' ), __( 'Speakers & organisers', 'artistlab-event-tickets-check-in' ), self::CAP, self::PAGE, array( $this, 'page' ) );
	}

	public static function url( array $args = array() ) {
		return BFES_Admin::url( self::PAGE, $args );
	}

	public function assets() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( self::PAGE !== $page ) {
			return;
		}
		wp_enqueue_style( 'bfes-admin', plugins_url( 'assets/admin.css', BFES_FILE ), array(), BFES_VERSION );
		if ( isset( $_GET['edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_enqueue_media();
		}
		wp_enqueue_script( 'bfes-people', plugins_url( 'assets/admin-people.js', BFES_FILE ), array(), BFES_VERSION, true );
		wp_localize_script( 'bfes-people', 'BFES_PEOPLE', array(
			'choose'  => __( 'Choose a photo', 'artistlab-event-tickets-check-in' ),
			'use'     => __( 'Use this photo', 'artistlab-event-tickets-check-in' ),
			'confirm' => __( 'Delete? They are taken off their events too.', 'artistlab-event-tickets-check-in' ),
			'more'    => __( 'More about', 'artistlab-event-tickets-check-in' ),
			'social'  => BFES_People::SOCIAL,
			'website' => __( 'Website', 'artistlab-event-tickets-check-in' ),
		) );
	}

	private static function check( $nonce ) {
		check_admin_referer( $nonce );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
	}

	/* ------------------------------------------------------------------ actions */

	public function action_save() {
		self::check( 'bfes_people_save' );
		// Plain text for every field (line breaks kept); the biography may hold simple formatting.
		$in        = map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- sanitised by map_deep(); self::check() verified the nonce.
		$in['bio'] = isset( $_POST['bio'] ) ? wp_kses_post( wp_unslash( $_POST['bio'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- wp_kses_post(); nonce checked above.
		$id = (int) ( $in['id'] ?? 0 );
		if ( $id && ( BFES_People::TYPE !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to edit this person.', 'artistlab-event-tickets-check-in' ) );
		}
		$in['roles'] = (array) ( $in['roles'] ?? array() );
		$res         = BFES_People::save( $in, $id );
		if ( is_wp_error( $res ) ) {
			wp_safe_redirect( self::url( array( 'edit' => $id ? $id : 'new', 'msg' => 'noname' ) ) );
			exit;
		}
		$tab = in_array( 'speaker', BFES_People::roles_of( $res ), true ) ? 'speakers' : 'organisers';
		wp_safe_redirect( self::url( array( 'tab' => $tab, 'msg' => $id ? 'saved' : 'added', 'hl' => $res ) ) . '#person-' . $res );
		exit;
	}

	private static function remove( array $ids ) {
		$n = 0;
		foreach ( $ids as $id ) {
			if ( BFES_People::TYPE === get_post_type( $id ) && current_user_can( 'delete_post', $id ) ) {
				foreach ( BFES_People::events_of( $id ) as $eid ) {
					foreach ( array( 'speakers', 'organisers' ) as $w ) {
						BFES_People::set_for_event( $eid, $w, array_diff( BFES_Events::ids( $eid, 'organisers' === $w ? '_bfes_organisers' : '_bfes_speakers' ), array( (int) $id ) ) );
					}
				}
				$n += wp_delete_post( $id, true ) ? 1 : 0;
			}
		}
		return $n;
	}

	public function action_delete() {
		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		self::check( 'bfes_people_delete_' . $id );
		$n = self::remove( array( $id ) );
		wp_safe_redirect( self::url( array( 'tab' => sanitize_key( wp_unslash( $_POST['tab'] ?? 'speakers' ) ), 'msg' => 'deleted', 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		exit;
	}

	public function action_bulk() {
		self::check( 'bfes_people_bulk' );
		$ids = array_map( 'intval', (array) ( $_POST['ids'] ?? array() ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$n   = 'delete' === sanitize_key( wp_unslash( $_POST['do'] ?? '' ) ) ? self::remove( $ids ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		wp_safe_redirect( self::url( array( 'tab' => sanitize_key( wp_unslash( $_POST['tab'] ?? 'speakers' ) ), 'msg' => 'deleted', 'n' => $n ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		exit;
	}

	public function action_export() {
		self::check( 'bfes_people_export' );
		$role = 'organisers' === sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) ) ? 'organiser' : 'speaker'; // phpcs:ignore WordPress.Security.NonceVerification
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . ( 'organiser' === $role ? 'organisers' : 'speakers' ) . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- BOM, so Excel reads umlauts.
		fputcsv( $out, self::CSV );
		foreach ( self::query( $role, '', '', -1 )->posts as $id ) {
			$p = BFES_People::get( $id );
			$row = array( $p['name'], implode( ',', $p['roles'] ), $p['job_title'], $p['company'], $p['email'], $p['phone'], $p['website'], implode( ',', $p['categories'] ), $p['short'] );
			foreach ( array_keys( BFES_People::SOCIAL ) as $k ) {
				$row[] = $p['social'][ $k ] ?? '';
			}
			// A leading = + - @ would make a spreadsheet run a formula: neutralise it.
			fputcsv( $out, array_map( static function ( $v ) { return preg_match( '/^[=+\-@]/', (string) $v ) && ! preg_match( '/^\+[\d\s()\/-]+$/', (string) $v ) ? "'" . $v : $v; }, $row ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public function action_import() {
		self::check( 'bfes_people_import' );
		$tab  = 'organisers' === sanitize_key( wp_unslash( $_POST['tab'] ?? '' ) ) ? 'organisers' : 'speakers'; // phpcs:ignore WordPress.Security.NonceVerification
		$file = isset( $_FILES['csv']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['csv']['tmp_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked by self::check(); a path PHP gave the upload, checked with is_uploaded_file() below.
		$made = 0;
		$upd  = 0;
		if ( $file && is_uploaded_file( $file ) && filesize( $file ) < 2 * MB_IN_BYTES ) {
			$fh   = fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$head = fgetcsv( $fh );
			$head = array_map( static function ( $h ) { return strtolower( trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $h ) ) ); }, (array) $head );
			$rows = 0;
			while ( ( $row = fgetcsv( $fh ) ) !== false && $rows < 2000 ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
				$rows++;
				$r = array();
				foreach ( $head as $i => $h ) {
					$r[ $h ] = isset( $row[ $i ] ) ? ltrim( (string) $row[ $i ], "'" ) : '';
				}
				if ( '' === trim( $r['name'] ?? '' ) ) {
					continue;
				}
				$r['roles']  = array_filter( array_map( 'trim', explode( ',', strtolower( $r['roles'] ?? '' ) ) ) ) ?: array( 'organisers' === $tab ? 'organiser' : 'speaker' );
				$r['social'] = array_intersect_key( $r, BFES_People::SOCIAL );
				$existing    = self::find_existing( $r );
				$res         = BFES_People::save( $r, $existing );
				if ( ! is_wp_error( $res ) ) {
					$existing ? $upd++ : $made++;
				}
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		wp_safe_redirect( self::url( array( 'tab' => $tab, 'msg' => 'imported', 'n' => $made, 'u' => $upd ) ) );
		exit;
	}

	/** Same email, or same name without an email: update instead of a duplicate. */
	private static function find_existing( array $r ) {
		$email = sanitize_email( (string) ( $r['email'] ?? '' ) );
		$args  = array( 'post_type' => BFES_People::TYPE, 'post_status' => array( 'publish', 'draft' ), 'numberposts' => 1, 'fields' => 'ids' );
		if ( '' !== $email ) {
			$args['meta_query'] = array( array( 'key' => '_bfes_email', 'value' => $email ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		} else {
			$args['title'] = trim( sanitize_text_field( (string) $r['name'] ) );
		}
		$ids = get_posts( $args );
		return $ids ? (int) $ids[0] : 0;
	}

	/* ------------------------------------------------------------------ list */

	private static function query( $role, $search, $cat, $per = 30, $paged = 1 ) {
		$q = array( 'post_type' => BFES_People::TYPE, 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => $per, 'paged' => $paged, 'orderby' => 'title', 'order' => 'ASC', 'fields' => 'ids', 's' => $search,
			'meta_query' => array( array( 'key' => '_bfes_roles', 'value' => $role, 'compare' => 'LIKE' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		if ( '' !== $cat ) {
			$q['tax_query'] = array( array( 'taxonomy' => BFES_People::TAXONOMY, 'field' => 'slug', 'terms' => $cat ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		return new WP_Query( $q );
	}

	public function page() {
		if ( isset( $_GET['edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$e = sanitize_key( wp_unslash( $_GET['edit'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			self::editor( 'new' === $e ? 0 : (int) $e );
			return;
		}
		$tab    = isset( $_GET['tab'] ) && 'organisers' === $_GET['tab'] ? 'organisers' : 'speakers'; // phpcs:ignore WordPress.Security.NonceVerification
		$role   = 'organisers' === $tab ? 'organiser' : 'speaker';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$cat    = isset( $_GET['cat'] ) ? sanitize_title( wp_unslash( $_GET['cat'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 ); // phpcs:ignore WordPress.Security.NonceVerification
		$q      = self::query( $role, $search, $cat, 30, $paged );
		$hl     = isset( $_GET['hl'] ) ? (int) $_GET['hl'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$new    = 'organisers' === $tab ? __( 'New organiser', 'artistlab-event-tickets-check-in' ) : __( 'New speaker', 'artistlab-event-tickets-check-in' );

		echo '<div class="wrap bfes-admin bfes-ppl"><div class="bfes-set-head"><h1>' . esc_html__( 'Speakers & organisers', 'artistlab-event-tickets-check-in' ) . '</h1><span class="bfes-ppl-head-actions">'
			. '<a class="bfes-btn-ink" href="' . esc_url( self::url( array( 'edit' => 'new', 'role' => $role ) ) ) . '">+ ' . esc_html( $new ) . '</a>'
			. '<details class="bfes-auto__more bfes-ppl-io"><summary aria-label="' . esc_attr__( 'Import and export', 'artistlab-event-tickets-check-in' ) . '">⋯</summary><div>'
			. '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bfes_people_export&tab=' . $tab ), 'bfes_people_export' ) ) . '">' . esc_html__( 'Export as CSV', 'artistlab-event-tickets-check-in' ) . '</a>'
			. '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="bfes_people_import"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">' . wp_nonce_field( 'bfes_people_import', '_wpnonce', true, false ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field() output.
			. '<label>' . esc_html__( 'Import a CSV', 'artistlab-event-tickets-check-in' ) . '<input type="file" name="csv" accept=".csv,text/csv" required></label><button type="submit" class="bfes-btn-line">' . esc_html__( 'Import', 'artistlab-event-tickets-check-in' ) . '</button>'
			. '<small>' . esc_html( sprintf( /* translators: %s: column names. */ __( 'Columns (first row): %s. Same email (or name) updates the person.', 'artistlab-event-tickets-check-in' ), implode( ', ', self::CSV ) ) ) . '</small></form></div></details></span></div><hr class="wp-header-end">';
		self::notices();

		$count = static function ( $r ) { return (int) self::query( $r, '', '', 1 )->found_posts; };
		echo '<nav class="bfes-set-tabs" role="tablist" aria-label="' . esc_attr__( 'Speakers & organisers', 'artistlab-event-tickets-check-in' ) . '">';
		foreach ( array( 'speakers' => array( __( 'Speakers', 'artistlab-event-tickets-check-in' ), 'speaker' ), 'organisers' => array( __( 'Organisers', 'artistlab-event-tickets-check-in' ), 'organiser' ) ) as $k => $t ) {
			echo '<a role="tab" class="bfes-set-tab" aria-selected="' . ( $k === $tab ? 'true' : 'false' ) . '" href="' . esc_url( self::url( array( 'tab' => $k ) ) ) . '">' . esc_html( $t[0] ) . ' <span class="bfes-ppl-count">' . (int) $count( $t[1] ) . '</span></a>';
		}
		echo '</nav>';

		// Search + categories.
		$cats = get_terms( array( 'taxonomy' => BFES_People::TAXONOMY, 'hide_empty' => true ) );
		echo '<div class="bfes-ppl-tools"><form method="get" class="bfes-ppl-search" role="search"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '"><label class="screen-reader-text" for="bfes-ppl-s">' . esc_html__( 'Search by name', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-ppl-s" class="bfes-in" type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search by name', 'artistlab-event-tickets-check-in' ) . '"></form>';
		if ( ! is_wp_error( $cats ) && $cats ) {
			echo '<div class="bfes-auto-filter">' . '<a href="' . esc_url( self::url( array( 'tab' => $tab ) ) ) . '" aria-pressed="' . ( '' === $cat ? 'true' : 'false' ) . '">' . esc_html__( 'All', 'artistlab-event-tickets-check-in' ) . '</a>';
			foreach ( $cats as $c ) {
				echo '<a href="' . esc_url( self::url( array( 'tab' => $tab, 'cat' => $c->slug ) ) ) . '" aria-pressed="' . ( $c->slug === $cat ? 'true' : 'false' ) . '">' . esc_html( $c->name ) . '</a>';
			}
			echo '</div>';
		}
		echo '</div>';

		if ( ! $q->posts ) {
			echo '<section class="bfes-set-card bfes-ppl-empty"><p>' . esc_html( '' !== $search || '' !== $cat ? __( 'Nobody found.', 'artistlab-event-tickets-check-in' ) : ( 'organisers' === $tab ? __( 'No organisers yet. Add the people or companies behind your events: they appear on the event page with photo and links.', 'artistlab-event-tickets-check-in' ) : __( 'No speakers yet. Add speakers, artists or DJs once and pick them for any event.', 'artistlab-event-tickets-check-in' ) ) ) . '</p><p><a class="bfes-btn-ink" href="' . esc_url( self::url( array( 'edit' => 'new', 'role' => $role ) ) ) . '">+ ' . esc_html( $new ) . '</a></p></section></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bfes-set-card bfes-ppl-list" data-bulk><input type="hidden" name="action" value="bfes_people_bulk"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		wp_nonce_field( 'bfes_people_bulk' );
		echo '<div class="bfes-ppl-bulk"><label><input type="checkbox" data-all> ' . esc_html__( 'Select all', 'artistlab-event-tickets-check-in' ) . '</label><select name="do" class="bfes-in bfes-in--auto"><option value="">' . esc_html__( 'With the selected …', 'artistlab-event-tickets-check-in' ) . '</option><option value="delete">' . esc_html__( 'Delete', 'artistlab-event-tickets-check-in' ) . '</option></select><button type="submit" class="bfes-btn-line" data-bulk-go>' . esc_html__( 'Apply', 'artistlab-event-tickets-check-in' ) . '</button></div><ul class="bfes-ppl-rows">';
		foreach ( $q->posts as $id ) {
			$p   = BFES_People::get( $id );
			$evs = count( BFES_People::events_of( $id ) );
			echo '<li class="bfes-ppl-row' . ( $hl === $id ? ' is-new' : '' ) . ( 'draft' === $p['status'] ? ' is-hidden' : '' ) . '" id="person-' . (int) $id . '"><input type="checkbox" name="ids[]" value="' . (int) $id . '" aria-label="' . esc_attr( $p['name'] ) . '">'
				. ( $p['photo'] ? '<img class="bfes-ppl-av" src="' . esc_url( $p['photo'] ) . '" alt="">' : '<span class="bfes-ppl-av is-initials" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( $p['name'], 0, 1 ) ) ) . '</span>' )
				. '<div class="bfes-ppl-main"><a class="bfes-auto__name" href="' . esc_url( self::url( array( 'edit' => $id ) ) ) . '">' . esc_html( $p['name'] ) . '</a>' . ( 'draft' === $p['status'] ? ' <span class="bfes-stamp is-draft">' . esc_html__( 'Hidden', 'artistlab-event-tickets-check-in' ) . '</span>' : '' )
				. '<p class="bfes-auto__meta">' . esc_html( BFES_People::line( $p ) ) . '</p></div>'
				. '<div class="bfes-ppl-contact">' . ( '' !== $p['email'] ? '<a href="mailto:' . esc_attr( $p['email'] ) . '">' . esc_html( $p['email'] ) . '</a>' : '<span>–</span>' ) . ( '' !== $p['phone'] ? '<small>' . esc_html( $p['phone'] ) . '</small>' : '' ) . '</div>'
				. '<div class="bfes-ppl-cats">' . implode( '', array_map( static function ( $c ) { return '<span>' . esc_html( $c ) . '</span>'; }, $p['categories'] ) ) . '</div>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each item escaped in the callback.
				/* translators: %d: number of events. */
				. '<div class="bfes-ppl-evs">' . esc_html( sprintf( _n( '%d event', '%d events', $evs, 'artistlab-event-tickets-check-in' ), $evs ) ) . '</div>'
				. '<div class="bfes-auto__actions">' . ( $p['url'] ? '<a class="bfes-btn-text" href="' . esc_url( $p['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'View', 'artistlab-event-tickets-check-in' ) . '</a>' : '' ) . '<a class="bfes-btn-line" href="' . esc_url( self::url( array( 'edit' => $id ) ) ) . '">' . esc_html__( 'Edit', 'artistlab-event-tickets-check-in' ) . '</a>'
				. '<button type="submit" class="bfes-btn-text bfes-danger" form="bfes-del-' . (int) $id . '">' . esc_html__( 'Delete', 'artistlab-event-tickets-check-in' ) . '</button></div></li>';
		}
		echo '</ul></form>';
		foreach ( $q->posts as $id ) {
			echo '<form id="bfes-del-' . (int) $id . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-confirm hidden><input type="hidden" name="action" value="bfes_people_delete"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">' . wp_nonce_field( 'bfes_people_delete_' . $id, '_wpnonce', true, false ) . '</form>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( $q->max_num_pages > 1 ) {
			echo '<p class="bfes-auto-pages">' . ( $paged > 1 ? '<a class="bfes-btn-line" href="' . esc_url( self::url( array_filter( array( 'tab' => $tab, 's' => $search, 'cat' => $cat, 'paged' => $paged - 1 ) ) ) ) . '">←</a> ' : '' ) . esc_html( $paged . ' / ' . $q->max_num_pages ) . ( $paged < $q->max_num_pages ? ' <a class="bfes-btn-line" href="' . esc_url( self::url( array_filter( array( 'tab' => $tab, 's' => $search, 'cat' => $cat, 'paged' => $paged + 1 ) ) ) ) . '">→</a>' : '' ) . '</p>';
		}
		echo '</div>';
	}

	private static function notices() {
		$msg = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$n   = isset( $_GET['n'] ) ? (int) $_GET['n'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$u   = isset( $_GET['u'] ) ? (int) $_GET['u'] : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$list = array(
			'added'    => array( 'success', __( 'Added.', 'artistlab-event-tickets-check-in' ) ),
			'saved'    => array( 'success', __( 'Saved.', 'artistlab-event-tickets-check-in' ) ),
			/* translators: %d: count. */
			'deleted'  => array( 'success', sprintf( _n( '%d deleted.', '%d deleted.', $n, 'artistlab-event-tickets-check-in' ), $n ) ),
			/* translators: 1: new, 2: updated. */
			'imported' => array( $n + $u ? 'success' : 'warning', sprintf( __( 'Import: %1$d added, %2$d updated.', 'artistlab-event-tickets-check-in' ), $n, $u ) ),
			'noname'   => array( 'error', __( 'Please enter a name.', 'artistlab-event-tickets-check-in' ) ),
		);
		if ( isset( $list[ $msg ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $list[ $msg ][0] ) . '"><p>' . esc_html( $list[ $msg ][1] ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ event editor: "People" section */

	/** The pickers for an event's speakers and organisers (used by the event editor). */
	public static function event_section_html( $event_id ) {
		$out = '<input type="hidden" name="people_present" value="1">';
		foreach ( array( 'speakers' => array( __( 'Speakers', 'artistlab-event-tickets-check-in' ), __( 'Speakers, artists, DJs, hosts: in the order they should appear.', 'artistlab-event-tickets-check-in' ), 'speaker' ), 'organisers' => array( __( 'Organisers', 'artistlab-event-tickets-check-in' ), __( 'The people or companies behind the event.', 'artistlab-event-tickets-check-in' ), 'organiser' ) ) as $which => $t ) {
			$out .= '<div class="bfes-pp" data-people="' . esc_attr( $which ) . '" data-role="' . esc_attr( $t[2] ) . '"><h3 class="bfes-pp__title">' . esc_html( $t[0] ) . '</h3><p class="bfes-note">' . esc_html( $t[1] ) . '</p><ol class="bfes-pp__chosen" data-chosen>';
			foreach ( $event_id ? BFES_People::for_event( $event_id, $which, false ) : array() as $p ) {
				$out .= self::chosen_row( $which, $p['id'], $p['name'], BFES_People::line( $p ), $p['photo'] );
			}
			$out .= '</ol><div class="bfes-pp__add"><label class="screen-reader-text" for="bfes-pp-' . esc_attr( $which ) . '">' . esc_html__( 'Search or add', 'artistlab-event-tickets-check-in' ) . '</label><input id="bfes-pp-' . esc_attr( $which ) . '" type="search" class="bfes-in" autocomplete="off" data-search placeholder="' . esc_attr( 'speakers' === $which ? __( 'Search speakers or type a new name …', 'artistlab-event-tickets-check-in' ) : __( 'Search organisers or type a new name …', 'artistlab-event-tickets-check-in' ) ) . '"><ul class="bfes-pp__results" data-results hidden></ul></div></div>';
		}
		$out .= '<template id="bfes-pp-row">' . self::chosen_row( '__w__', 0, '', '', '' ) . '</template>';
		return $out . '<p class="bfes-note"><a href="' . esc_url( self::url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Edit photos, bios and links in Speakers & organisers', 'artistlab-event-tickets-check-in' ) . ' ↗</a></p>';
	}

	private static function chosen_row( $which, $id, $name, $line, $photo ) {
		return '<li class="bfes-pp__row" data-id="' . (int) $id . '"><input type="hidden" name="' . esc_attr( $which ) . '[]" value="' . (int) $id . '">'
			. '<span class="bfes-pp__av">' . ( $photo ? '<img src="' . esc_url( $photo ) . '" alt="">' : esc_html( mb_strtoupper( mb_substr( $name, 0, 1 ) ) ) ) . '</span>'
			. '<span class="bfes-pp__who"><strong data-name>' . esc_html( $name ) . '</strong><small data-line>' . esc_html( $line ) . '</small></span>'
			. '<span class="bfes-pp__btns"><button type="button" data-pp-up aria-label="' . esc_attr__( 'Move up', 'artistlab-event-tickets-check-in' ) . '">↑</button><button type="button" data-pp-down aria-label="' . esc_attr__( 'Move down', 'artistlab-event-tickets-check-in' ) . '">↓</button><button type="button" data-pp-remove aria-label="' . esc_attr__( 'Remove from this event', 'artistlab-event-tickets-check-in' ) . '">×</button></span></li>';
	}

	/** Saves the pickers' choice (only when the section was on the form). */
	public static function save_event( $event_id, array $in ) {
		if ( empty( $in['people_present'] ) ) {
			return;
		}
		foreach ( array( 'speakers', 'organisers' ) as $w ) {
			BFES_People::set_for_event( $event_id, $w, array_map( 'intval', (array) ( $in[ $w ] ?? array() ) ) );
		}
	}

	/* ------------------------------------------------------------------ editor */

	private static function editor( $id ) {
		$p = $id ? BFES_People::get( $id ) : null;
		if ( $id && ! $p ) {
			echo '<div class="wrap bfes-admin"><p>' . esc_html__( 'This person does not exist (any more).', 'artistlab-event-tickets-check-in' ) . '</p></div>';
			return;
		}
		$role = isset( $_GET['role'] ) && 'organiser' === $_GET['role'] ? 'organiser' : 'speaker'; // phpcs:ignore WordPress.Security.NonceVerification
		$p    = $p ? $p : array( 'id' => 0, 'name' => '', 'status' => 'publish', 'job_title' => '', 'company' => '', 'email' => '', 'phone' => '', 'website' => '', 'social' => array(), 'roles' => array( $role ), 'categories' => array(), 'short' => '', 'bio' => '', 'photo_id' => 0, 'photo' => '', 'url' => '' );
		$back = self::url( array( 'tab' => in_array( 'speaker', $p['roles'], true ) ? 'speakers' : 'organisers' ) );
		$all  = get_terms( array( 'taxonomy' => BFES_People::TAXONOMY, 'hide_empty' => false, 'fields' => 'names' ) );
		echo '<div class="wrap bfes-admin bfes-ppl"><div class="bfes-set-head"><h1><a class="bfes-auto-back" href="' . esc_url( $back ) . '" aria-label="' . esc_attr__( 'Back', 'artistlab-event-tickets-check-in' ) . '">←</a> ' . esc_html( $id ? $p['name'] : ( 'organiser' === $role ? __( 'New organiser', 'artistlab-event-tickets-check-in' ) : __( 'New speaker', 'artistlab-event-tickets-check-in' ) ) ) . '</h1></div><hr class="wp-header-end">';
		self::notices();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bfes-auto-ed" id="bfes-person-form">';
		wp_nonce_field( 'bfes_people_save' );
		echo '<input type="hidden" name="action" value="bfes_people_save"><input type="hidden" name="id" value="' . (int) $id . '"><div class="bfes-auto-ed__main">';

		// Who.
		echo '<section class="bfes-set-card"><header><h2>' . esc_html__( 'Who', 'artistlab-event-tickets-check-in' ) . '</h2></header><div class="bfes-ppl-who">'
			. '<div class="bfes-ppl-photo"><input type="hidden" name="photo_id" value="' . (int) $p['photo_id'] . '" data-photo-id><button type="button" class="bfes-ppl-photo__pick" data-photo-pick aria-label="' . esc_attr__( 'Choose a photo', 'artistlab-event-tickets-check-in' ) . '">' . ( $p['photo'] ? '<img src="' . esc_url( $p['photo'] ) . '" alt="" data-photo-img>' : '<img alt="" data-photo-img hidden><span data-photo-empty>' . esc_html__( '+ Photo', 'artistlab-event-tickets-check-in' ) . '</span>' ) . '</button><button type="button" class="bfes-btn-text" data-photo-remove' . ( $p['photo'] ? '' : ' hidden' ) . '>' . esc_html__( 'Remove', 'artistlab-event-tickets-check-in' ) . '</button></div>'
			. '<div class="bfes-ppl-who__fields"><p><label class="bfes-lbl">' . esc_html__( 'Name', 'artistlab-event-tickets-check-in' ) . '<input class="bfes-in" name="name" required maxlength="190" value="' . esc_attr( $p['name'] ) . '" data-pv="name"></label></p>'
			. '<div class="bfes-set-grid"><p><label>' . esc_html__( 'Job title', 'artistlab-event-tickets-check-in' ) . '<input class="bfes-in" name="job_title" value="' . esc_attr( $p['job_title'] ) . '" placeholder="' . esc_attr__( 'DJ, CEO, Author …', 'artistlab-event-tickets-check-in' ) . '" data-pv="line"></label></p>'
			. '<p><label>' . esc_html__( 'Company', 'artistlab-event-tickets-check-in' ) . '<input class="bfes-in" name="company" value="' . esc_attr( $p['company'] ) . '" data-pv="line"></label></p></div>'
			. '<p class="bfes-set-row__title">' . esc_html__( 'Role', 'artistlab-event-tickets-check-in' ) . '</p><div class="bfes-auto-blocks">'
			. '<label><input type="checkbox" name="roles[]" value="speaker"' . checked( in_array( 'speaker', $p['roles'], true ), true, false ) . '> ' . esc_html__( 'Speaker (also artists, DJs, hosts)', 'artistlab-event-tickets-check-in' ) . '</label>'
			. '<label><input type="checkbox" name="roles[]" value="organiser"' . checked( in_array( 'organiser', $p['roles'], true ), true, false ) . '> ' . esc_html__( 'Organiser', 'artistlab-event-tickets-check-in' ) . '</label></div>'
			. '<p><label class="bfes-lbl">' . esc_html__( 'Categories', 'artistlab-event-tickets-check-in' ) . '<input class="bfes-in" name="categories" list="bfes-ppl-cats" value="' . esc_attr( implode( ', ', $p['categories'] ) ) . '" placeholder="' . esc_attr__( 'DJ, Keynote, Panel …', 'artistlab-event-tickets-check-in' ) . '"></label><span class="bfes-set-row__desc">' . esc_html__( 'Separated by commas. For filtering here and in the [bfes_speakers] shortcode.', 'artistlab-event-tickets-check-in' ) . '</span></p>'
			. '<datalist id="bfes-ppl-cats">' . implode( '', array_map( static function ( $c ) { return '<option value="' . esc_attr( $c ) . '">'; }, is_wp_error( $all ) ? array() : $all ) ) . '</datalist></div></div></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each item escaped in the callback.

		// About.
		echo '<section class="bfes-set-card"><header><h2>' . esc_html__( 'About', 'artistlab-event-tickets-check-in' ) . '</h2></header>'
			. '<p><label class="bfes-lbl">' . esc_html__( 'Short bio', 'artistlab-event-tickets-check-in' ) . '<textarea class="bfes-in" name="short" rows="3" maxlength="400" data-pv="short">' . esc_textarea( $p['short'] ) . '</textarea></label><span class="bfes-set-row__desc">' . esc_html__( 'One or two sentences for the cards on event pages.', 'artistlab-event-tickets-check-in' ) . '</span></p>'
			. '<div class="bfes-lbl">' . esc_html__( 'Full bio', 'artistlab-event-tickets-check-in' ) . '</div>';
		wp_editor( $p['bio'], 'bfesbio', array( 'textarea_name' => 'bio', 'media_buttons' => false, 'teeny' => true, 'textarea_rows' => 8, 'quicktags' => false ) );
		echo '<span class="bfes-set-row__desc">' . esc_html__( 'On the person\'s own page and behind "More about" on event pages.', 'artistlab-event-tickets-check-in' ) . '</span></section>';

		// Links.
		echo '<section class="bfes-set-card"><header><h2>' . esc_html__( 'Links', 'artistlab-event-tickets-check-in' ) . '</h2><p>' . esc_html__( 'Shown on the cards and the profile page.', 'artistlab-event-tickets-check-in' ) . '</p></header><div class="bfes-set-grid">'
			. '<p><label>' . esc_html__( 'Website', 'artistlab-event-tickets-check-in' ) . '<input class="bfes-in" name="website" value="' . esc_attr( $p['website'] ) . '" placeholder="example.com" data-pv="links"></label></p>';
		foreach ( BFES_People::SOCIAL as $k => $label ) {
			echo '<p><label>' . esc_html( $label ) . '<input class="bfes-in" name="social[' . esc_attr( $k ) . ']" value="' . esc_attr( $p['social'][ $k ] ?? '' ) . '" data-pv="links" data-social="' . esc_attr( $k ) . '"></label></p>';
		}
		echo '</div></section>';

		// Contact (private).
		echo '<section class="bfes-set-card"><header><h2>' . esc_html__( 'Contact', 'artistlab-event-tickets-check-in' ) . '</h2><p>' . esc_html__( 'Private: only your team sees it, never the event page.', 'artistlab-event-tickets-check-in' ) . '</p></header><div class="bfes-set-grid">'
			. '<p><label>' . esc_html__( 'Email', 'artistlab-event-tickets-check-in' ) . '<input type="email" class="bfes-in" name="email" value="' . esc_attr( $p['email'] ) . '"></label></p>'
			. '<p><label>' . esc_html__( 'Phone', 'artistlab-event-tickets-check-in' ) . '<input type="tel" class="bfes-in" name="phone" value="' . esc_attr( $p['phone'] ) . '"></label></p></div></section>';

		// Events + save.
		$events = $id ? BFES_People::events_of( $id ) : array();
		echo '<section class="bfes-set-card"><header><h2>' . esc_html__( 'Events', 'artistlab-event-tickets-check-in' ) . '</h2><p>' . esc_html__( 'Add people to an event in the event editor, section "People".', 'artistlab-event-tickets-check-in' ) . '</p></header>'
			. ( $events ? '<ul class="bfes-ppl-events">' . implode( '', array_map( static function ( $eid ) { return '<li><a href="' . esc_url( BFES_Admin::event_url( $eid ) ) . '">' . esc_html( get_the_title( $eid ) ) . '</a></li>'; }, $events ) ) . '</ul>' : '<p class="bfes-set-row__desc">' . esc_html__( 'Not on any event yet.', 'artistlab-event-tickets-check-in' ) . '</p>' ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each item escaped in the callback.
		echo '<section class="bfes-set-card bfes-auto-savebar"><button type="submit" class="bfes-btn-ink">' . esc_html( $id ? __( 'Save', 'artistlab-event-tickets-check-in' ) : __( 'Add', 'artistlab-event-tickets-check-in' ) ) . '</button>'
			. '<div class="bfes-pick bfes-pick--small"><label><input type="radio" name="status" value="publish"' . checked( 'draft' !== $p['status'], true, false ) . '><span>' . esc_html__( 'Visible', 'artistlab-event-tickets-check-in' ) . '</span></label><label><input type="radio" name="status" value="draft"' . checked( 'draft', $p['status'], false ) . '><span>' . esc_html__( 'Hidden', 'artistlab-event-tickets-check-in' ) . '</span></label></div>'
			. '<span class="bfes-set-row__desc">' . esc_html__( 'Hidden people stay on their events but are not shown anywhere.', 'artistlab-event-tickets-check-in' ) . '</span></section>';
		echo '</div>';

		// Live card.
		echo '<aside class="bfes-auto-ed__side"><div class="bfes-auto-pv"><p class="bfes-auto-pv__label">' . esc_html__( 'On the event page', 'artistlab-event-tickets-check-in' ) . '</p><div class="bfes-ppl-pv"><div class="bfes-ppl-pv__card" data-card></div></div>'
			. ( $p['url'] ? '<p class="bfes-set-row__desc"><a href="' . esc_url( $p['url'] ) . '" target="_blank" rel="noopener" style="color:inherit">' . esc_html__( 'Open the profile page', 'artistlab-event-tickets-check-in' ) . ' ↗</a></p>' : '' ) . '</div></aside>';
		echo '</form></div>';
	}
}
