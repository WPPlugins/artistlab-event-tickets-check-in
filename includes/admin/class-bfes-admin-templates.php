<?php
/**
 * Event Tickets → Templates: the event page designs. Your templates (default, used by how many events) and a gallery
 * of ready-made designs. ArtistLab Event Tickets Pro adds more designs and the editor (blocks, colours, fonts, live preview).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_Templates {

	const PAGE = 'bfes-templates';
	const CAP  = 'manage_options';

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 16 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		foreach ( array( 'new', 'default', 'delete' ) as $a ) {
			add_action( 'admin_post_bfes_tpl_' . $a, array( $this, 'action_' . $a ) );
		}
	}

	public function menu() {
		add_submenu_page( BFES_Admin::SLUG, __( 'Templates', 'artistlab-event-tickets-check-in' ), __( 'Templates', 'artistlab-event-tickets-check-in' ), self::CAP, self::PAGE, array( $this, 'page' ) );
	}

	public static function url( array $args = array() ) {
		return BFES_Admin::url( self::PAGE, $args );
	}

	public function assets() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( self::PAGE === $page ) {
			wp_enqueue_style( 'bfes-admin', plugins_url( 'assets/admin.css', BFES_FILE ), array(), BFES_VERSION );
		}
	}

	/** Is the template editor there (ArtistLab Event Tickets Pro)? */
	public static function editable() {
		return (bool) has_action( 'bfes_template_editor' );
	}

	public static function check( $nonce ) {
		check_admin_referer( $nonce );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
	}

	public static function posted_id() {
		return isset( $_POST['id'] ) ? preg_replace( '/[^a-z0-9]/', '', sanitize_key( wp_unslash( $_POST['id'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked by the caller.
	}

	/* ------------------------------------------------------------------ actions */

	public function action_new() {
		self::check( 'bfes_tpl_new' );
		$preset = sanitize_key( wp_unslash( $_POST['preset'] ?? 'ticket' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$id     = BFES_Templates::save( BFES_Templates::from_preset( $preset ) );
		wp_safe_redirect( self::url( self::editable() ? array( 'edit' => $id, 'msg' => 'new' ) : array( 'msg' => 'added' ) ) );
		exit;
	}

	public function action_default() {
		self::check( 'bfes_tpl_default' );
		$id = self::posted_id();
		if ( BFES_Templates::get( $id ) ) {
			update_option( BFES_Templates::DEFAULT, $id );
		}
		wp_safe_redirect( self::url( array( 'msg' => 'default' ) ) );
		exit;
	}

	public function action_delete() {
		self::check( 'bfes_tpl_delete' );
		$id = self::posted_id();
		$ok = BFES_Templates::delete( $id );
		if ( $ok ) {
			global $wpdb;
			$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => BFES_Templates::META, 'meta_value' => $id ) ); // phpcs:ignore WordPress.DB
		}
		wp_safe_redirect( self::url( array( 'msg' => $ok ? 'deleted' : 'last' ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ pieces */

	public static function form( $action, $id, $label, $class = 'bfes-btn-line', $confirm = false ) {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $confirm ? ' data-confirm="' . esc_attr__( 'Delete this template? Events using it switch to the default.', 'artistlab-event-tickets-check-in' ) . '" onsubmit="return window.confirm(this.getAttribute(\'data-confirm\'))"' : '' ) . '><input type="hidden" name="action" value="bfes_tpl_' . esc_attr( $action ) . '"><input type="hidden" name="' . ( 'new' === $action ? 'preset' : 'id' ) . '" value="' . esc_attr( $id ) . '">' . wp_nonce_field( 'bfes_tpl_' . $action, '_wpnonce', true, false ) . '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** A small drawing of a design: its colours and block order. */
	public static function thumb( array $t ) {
		$s   = $t['style'];
		$bg  = '' !== $s['bg'] ? $s['bg'] : '#ffffff';
		$out = '<div class="bfes-tpl-thumb" style="background:' . esc_attr( $bg ) . ';border-radius:' . (int) min( 12, $s['radius'] ) . 'px" aria-hidden="true">';
		$n   = 0;
		foreach ( $t['blocks'] as $b ) {
			if ( ! $b['on'] || $n >= 6 ) {
				continue;
			}
			$n++;
			$r = (int) min( 8, $s['radius'] );
			switch ( $b['type'] ) {
				case 'hero':
					$out .= 'full' === $s['hero']
						? '<i class="is-hero" style="background:' . esc_attr( $s['ink'] ) . ';border-radius:' . $r . 'px"><b style="background:' . esc_attr( $s['accent'] ) . '"></b></i>'
						: '<i class="is-hero is-split"><b style="background:' . esc_attr( $s['text'] ) . '"></b><em style="background:' . esc_attr( $s['accent'] ) . ';border-radius:' . $r . 'px"></em></i>';
					break;
				case 'tickets':
					$out .= '<i class="is-tickets" style="background:' . esc_attr( $s['paper'] ) . ';border-color:' . esc_attr( $s['line'] ) . ';border-radius:' . $r . 'px"><b style="background:' . esc_attr( $s['accent'] ) . '"></b></i>';
					break;
				case 'speakers':
				case 'organisers':
					$out .= '<i class="is-people"><b style="background:' . esc_attr( $s['muted'] ) . '"></b><b style="background:' . esc_attr( $s['muted'] ) . '"></b><b style="background:' . esc_attr( $s['muted'] ) . '"></b></i>';
					break;
				case 'gallery':
					$out .= '<i class="is-gallery"><b style="background:' . esc_attr( $s['line'] ) . '"></b><b style="background:' . esc_attr( $s['line'] ) . '"></b><b style="background:' . esc_attr( $s['line'] ) . '"></b></i>';
					break;
				default:
					$out .= '<i class="is-text" style="border-color:' . esc_attr( $s['line'] ) . '"><b style="background:' . esc_attr( $s['muted'] ) . '"></b></i>';
			}
		}
		return $out . '</div>';
	}

	private static function usage() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value AS t, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key = %s GROUP BY meta_value", BFES_Templates::META ) ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r->t ] = (int) $r->n;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ page */

	public function page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		if ( isset( $_GET['edit'] ) && self::editable() ) { // phpcs:ignore WordPress.Security.NonceVerification
			do_action( 'bfes_template_editor', preg_replace( '/[^a-z0-9]/', '', sanitize_key( wp_unslash( $_GET['edit'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$def   = BFES_Templates::default_id();
		$usage = self::usage();
		echo '<div class="wrap bfes-admin bfes-tpls"><div class="bfes-set-head"><h1>' . esc_html__( 'Templates', 'artistlab-event-tickets-check-in' ) . '</h1></div><hr class="wp-header-end">';
		self::notices();
		echo '<p class="bfes-auto-hint">' . esc_html__( 'How your event pages look. The default design is used by every event; an event can use another one (event editor → Settings → Page design).', 'artistlab-event-tickets-check-in' ) . '</p>';
		echo '<section class="bfes-set-card"><header><h2>' . esc_html__( 'Your templates', 'artistlab-event-tickets-check-in' ) . '</h2></header><div class="bfes-tpl-grid">';
		foreach ( BFES_Templates::all() as $id => $t ) {
			$n = (int) ( $usage[ $id ] ?? 0 );
			echo '<article class="bfes-tpl-card' . ( $id === $def ? ' is-default' : '' ) . '" id="tpl-' . esc_attr( $id ) . '">' . self::thumb( $t ) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
				. '<div class="bfes-tpl-card__body"><p class="bfes-tpl-card__name">' . esc_html( $t['name'] ) . ( $id === $def ? ' <span class="bfes-stamp is-live">' . esc_html__( 'Default', 'artistlab-event-tickets-check-in' ) . '</span>' : '' ) . '</p>'
				/* translators: 1: design, 2: number of events. */
				. '<p class="bfes-auto__meta">' . esc_html( sprintf( _n( 'Design: %1$s · chosen by %2$d event', 'Design: %1$s · chosen by %2$d events', $n, 'artistlab-event-tickets-check-in' ), BFES_Templates::presets()[ $t['preset'] ]['name'] ?? $t['preset'], $n ) ) . '</p>'
				. '<div class="bfes-tpl-card__actions">' . apply_filters( 'bfes_template_card_actions', '', $id ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ArtistLab Event Tickets Pro's Edit and Duplicate forms, escaped there.
				. ( $id !== $def ? self::form( 'default', $id, __( 'Make default', 'artistlab-event-tickets-check-in' ) ) : '' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- self::form() escapes its parts.
				. ( count( BFES_Templates::all() ) > 1 ? self::form( 'delete', $id, __( 'Delete', 'artistlab-event-tickets-check-in' ), 'bfes-btn-text bfes-danger', true ) : '' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- self::form() escapes its parts.
				. '</div></div></article>';
		}
		echo '</div></section>';
		echo '<section class="bfes-set-card"><header><h2>' . esc_html__( 'Start from a design', 'artistlab-event-tickets-check-in' ) . '</h2><p>' . esc_html( self::editable() ? __( 'Each one is only a starting point: every block, colour and font can be changed.', 'artistlab-event-tickets-check-in' ) : __( 'Add a design, then make it the default or choose it for single events.', 'artistlab-event-tickets-check-in' ) ) . '</p></header><div class="bfes-tpl-grid">';
		foreach ( BFES_Templates::presets() as $key => $p ) {
			echo '<article class="bfes-tpl-card is-preset">' . self::thumb( BFES_Templates::from_preset( $key ) ) . '<div class="bfes-tpl-card__body"><p class="bfes-tpl-card__name">' . esc_html( $p['name'] ) . '</p><p class="bfes-auto__meta">' . esc_html( $p['desc'] ) . '</p><div class="bfes-tpl-card__actions">' . self::form( 'new', $key, __( 'Use this design', 'artistlab-event-tickets-check-in' ), 'bfes-btn-line' ) . '</div></div></article>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</div></section>';
		if ( ! self::editable() ) {
			echo '<p class="bfes-auto-hint">' . esc_html__( 'ArtistLab Event Tickets Pro adds more designs and an editor: drag blocks into order, your own colours and fonts, your own text blocks, with a live preview.', 'artistlab-event-tickets-check-in' ) . ' <a href="https://artist-lab.com/event-tickets/" target="_blank" rel="noopener">' . esc_html__( 'About ArtistLab Event Tickets Pro', 'artistlab-event-tickets-check-in' ) . ' ↗</a></p>';
		}
		echo '</div>';
	}

	public static function notices() {
		$msg  = isset( $_GET['msg'] ) ? sanitize_key( wp_unslash( $_GET['msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$list = array(
			'saved'   => array( 'success', __( 'Template saved.', 'artistlab-event-tickets-check-in' ) ),
			'new'     => array( 'success', __( 'New template made from the design. Change it and save.', 'artistlab-event-tickets-check-in' ) ),
			'added'   => array( 'success', __( 'Design added. Make it the default, or choose it for an event (event editor → Settings → Page design).', 'artistlab-event-tickets-check-in' ) ),
			'copied'  => array( 'success', __( 'Copy made.', 'artistlab-event-tickets-check-in' ) ),
			'default' => array( 'success', __( 'Default design changed: events without their own design use it now.', 'artistlab-event-tickets-check-in' ) ),
			'deleted' => array( 'success', __( 'Template deleted.', 'artistlab-event-tickets-check-in' ) ),
			'last'    => array( 'error', __( 'The last template cannot be deleted.', 'artistlab-event-tickets-check-in' ) ),
		);
		if ( isset( $list[ $msg ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $list[ $msg ][0] ) . '"><p>' . esc_html( $list[ $msg ][1] ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ event editor: page design */

	/**
	 * The event editor's design picker: the site's default, the saved designs and the ready-made ones not saved yet
	 * (picking one of those makes it a saved design, so it can be edited later in Templates).
	 */
	public static function event_picker( $event_id ) {
		$own   = $event_id ? (string) get_post_meta( $event_id, BFES_Templates::META, true ) : '';
		$all   = BFES_Templates::all();
		$def   = BFES_Templates::get( BFES_Templates::default_id() );
		$card  = static function ( $value, array $t, $title, $sub, $checked ) {
			return '<label class="bfes-pick-tpl"><input type="radio" name="page_template" value="' . esc_attr( $value ) . '"' . checked( $checked, true, false ) . '>'
				. '<span class="bfes-pick-tpl__card">' . self::thumb( $t ) . '<span class="bfes-pick-tpl__name">' . esc_html( $title ) . '</span>' . ( '' !== $sub ? '<span class="bfes-pick-tpl__sub">' . esc_html( $sub ) . '</span>' : '' ) . '</span></label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		};
		$out   = '<div class="bfes-pick-tpls" role="radiogroup" aria-label="' . esc_attr__( 'Page design', 'artistlab-event-tickets-check-in' ) . '">';
		$out  .= $def ? $card( '', $def, $def['name'], __( 'Site default', 'artistlab-event-tickets-check-in' ), '' === $own || ! isset( $all[ $own ] ) ) : '';
		$used  = array();
		foreach ( $all as $id => $t ) {
			$used[ $t['preset'] ] = true;
			if ( $def && $id === $def['id'] ) {
				continue;
			}
			$out .= $card( $id, $t, $t['name'], __( 'Your design', 'artistlab-event-tickets-check-in' ), $own === $id );
		}
		foreach ( BFES_Templates::presets() as $key => $p ) {
			if ( isset( $used[ $key ] ) ) {
				continue;
			}
			$out .= $card( 'preset-' . $key, BFES_Templates::from_preset( $key ), $p['name'], __( 'Ready-made', 'artistlab-event-tickets-check-in' ), false );
		}
		return $out . '</div><p class="bfes-note"><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Edit or add designs in Event Tickets → Templates', 'artistlab-event-tickets-check-in' ) . '</a></p>';
	}

	public static function event_save( $event_id, array $in ) {
		if ( ! isset( $in['page_template'] ) ) {
			return;
		}
		$v = (string) $in['page_template'];
		if ( 0 === strpos( $v, 'preset-' ) ) { // A ready-made design: saved as a design of its own (or the one made from it already).
			$key = sanitize_key( substr( $v, 7 ) );
			if ( isset( BFES_Templates::presets()[ $key ] ) ) {
				$id = '';
				foreach ( BFES_Templates::all() as $tid => $t ) {
					if ( $t['preset'] === $key ) {
						$id = $tid;
						break;
					}
				}
				$id = '' !== $id ? $id : BFES_Templates::save( BFES_Templates::from_preset( $key ) );
				update_post_meta( $event_id, BFES_Templates::META, $id );
			}
			return;
		}
		$id = preg_replace( '/[^a-z0-9]/', '', $v );
		if ( '' !== $id && BFES_Templates::get( $id ) ) {
			update_post_meta( $event_id, BFES_Templates::META, $id );
		} else {
			delete_post_meta( $event_id, BFES_Templates::META );
		}
	}

}
