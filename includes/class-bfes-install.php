<?php
/**
 * Database tables and their upgrades.
 *
 *   {prefix}bfes_ticket_types  one row per ticket type of an event. Money in cents. `sold` and `held` change only in
 *                              single atomic UPDATEs (BFES_Inventory), so stock can't be oversold.
 *   {prefix}bfes_holds         reservations while someone checks out; they run out and are released.
 *   {prefix}bfes_orders        one per checkout: buyer, total in cents, status, the hold it came from (unique, so a
 *                              double click can't make two orders), a secret key for the buyer's order link, and
 *                              which version of the organiser's terms the buyer accepted (event_terms).
 *   {prefix}bfes_order_items   what was bought: ticket type, name and price at the time, quantity.
 *   {prefix}bfes_waitlist      people waiting for a sold-out ticket, in order; invited with a reservation
 *   {prefix}bfes_tickets       one per person: holder name and email, a short code for people to read, a secret
 *                              for the ticket link and QR code, status, check-in time.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Install {

	const OPTION = 'bfes_db_version';

	public static function activate() {
		self::create_tables();
		self::roles();
		self::create_pages();
		BFES_Events::register_types();
		BFES_People::register_types();
		flush_rewrite_rules();
		BFES_Inventory::schedule();
	}

	public static function deactivate() {
		BFES_Inventory::unschedule();
		wp_clear_scheduled_hook( BFES_Recurring::CRON );
		flush_rewrite_rules();
	}

	public static function maybe_upgrade() {
		if ( (int) get_option( self::OPTION ) < BFES_DB_VERSION ) {
			self::create_tables();
			add_action( 'init', array( __CLASS__, 'roles' ), 5 ); // After the translations are loaded (role name).
			add_action( 'init', array( __CLASS__, 'create_pages' ), 20 );
			add_action( 'init', 'flush_rewrite_rules', 99 ); // New post types (speakers) get their addresses.
		}
	}

	/**
	 * Check-in rights: administrators and editors may scan tickets; the "Door staff" role may only scan (and sees
	 * nothing else of the admin). Give helpers at the door that role: Users → Add New → Role "Door staff".
	 */
	public static function roles() {
		foreach ( array( 'administrator', 'editor' ) as $r ) {
			$role = get_role( $r );
			if ( $role ) {
				$role->add_cap( BFES_Check_In::CAP );
			}
		}
		if ( ! get_role( 'bfes_door' ) ) {
			add_role( 'bfes_door', __( 'Door staff', 'artistlab-event-tickets-check-in' ), array( 'read' => true, BFES_Check_In::CAP => true ) );
		}
	}

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'bfes_' . $name;
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c  = $wpdb->get_charset_collate();
		$tt = self::table( 'ticket_types' );
		$h  = self::table( 'holds' );
		dbDelta( "CREATE TABLE {$tt} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			name varchar(190) NOT NULL,
			description text NULL,
			price_cents int(11) NOT NULL DEFAULT 0,
			currency char(3) NOT NULL DEFAULT 'EUR',
			capacity int(11) NULL,
			sold int(11) NOT NULL DEFAULT 0,
			held int(11) NOT NULL DEFAULT 0,
			sale_start datetime NULL,
			sale_end datetime NULL,
			min_per_order smallint(5) unsigned NOT NULL DEFAULT 1,
			max_per_order smallint(5) unsigned NOT NULL DEFAULT 10,
			approval tinyint(1) NOT NULL DEFAULT 0,
			sort_order smallint(5) NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'active',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_id (event_id)
		) {$c};" );
		dbDelta( "CREATE TABLE {$h} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token char(40) NOT NULL,
			ticket_type_id bigint(20) unsigned NOT NULL,
			qty smallint(5) unsigned NOT NULL,
			client char(24) NOT NULL DEFAULT '',
			expires_at datetime NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY token (token),
			KEY expires_at (expires_at),
			KEY client (client)
		) {$c};" );
		$o  = self::table( 'orders' );
		$oi = self::table( 'order_items' );
		$tk = self::table( 'tickets' );
		dbDelta( "CREATE TABLE {$o} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			buyer_name varchar(190) NOT NULL DEFAULT '',
			buyer_email varchar(190) NOT NULL DEFAULT '',
			buyer_phone varchar(32) NOT NULL DEFAULT '',
			coupon_code varchar(40) NOT NULL DEFAULT '',
			discount_cents int(11) NOT NULL DEFAULT 0,
			coupon_released tinyint(1) NOT NULL DEFAULT 0,
			wa_optin tinyint(1) NOT NULL DEFAULT 0,
			billing_company varchar(190) NOT NULL DEFAULT '',
			billing_address text NULL,
			billing_vat varchar(32) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			total_cents int(11) NOT NULL DEFAULT 0,
			currency char(3) NOT NULL DEFAULT 'EUR',
			hold_token char(40) NULL,
			access_key char(40) NOT NULL,
			attendees longtext NULL,
			answers longtext NULL,
			guest_list varchar(120) NOT NULL DEFAULT '',
			refunded_cents int(11) NOT NULL DEFAULT 0,
			refunds longtext NULL,
			admin_note text NULL,
			gateway varchar(40) NOT NULL DEFAULT '',
			gateway_ref varchar(190) NOT NULL DEFAULT '',
			locale varchar(20) NOT NULL DEFAULT '',
			terms_at datetime NULL,
			event_terms varchar(40) NOT NULL DEFAULT '',
			paid_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY hold_token (hold_token),
			KEY event_id (event_id),
			KEY buyer_email (buyer_email),
			KEY status (status)
		) {$c};" );
		dbDelta( "CREATE TABLE {$oi} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			ticket_type_id bigint(20) unsigned NOT NULL,
			name varchar(190) NOT NULL,
			qty smallint(5) unsigned NOT NULL,
			price_cents int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY order_id (order_id)
		) {$c};" );
		dbDelta( "CREATE TABLE {$tk} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			event_id bigint(20) unsigned NOT NULL,
			ticket_type_id bigint(20) unsigned NOT NULL,
			holder_name varchar(190) NOT NULL DEFAULT '',
			holder_email varchar(190) NOT NULL DEFAULT '',
			holder_phone varchar(32) NOT NULL DEFAULT '',
			code varchar(12) NOT NULL,
			secret char(40) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'valid',
			checked_in_at datetime NULL,
			checked_in_by bigint(20) unsigned NOT NULL DEFAULT 0,
			seat varchar(120) NOT NULL DEFAULT '',
			answers text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code),
			UNIQUE KEY secret (secret),
			KEY order_id (order_id),
			KEY event_id (event_id),
			KEY holder_email (holder_email)
		) {$c};" );
		$m = self::table( 'messages' );
		dbDelta( "CREATE TABLE {$m} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			automation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ref varchar(191) NOT NULL,
			channel varchar(20) NOT NULL,
			recipient varchar(190) NOT NULL DEFAULT '',
			event_id bigint(20) unsigned NOT NULL DEFAULT 0,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ticket_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'queued',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			payload longtext NULL,
			provider_ref varchar(191) NOT NULL DEFAULT '',
			error text NULL,
			created_at datetime NOT NULL,
			sent_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY automation_ref (automation_id,ref),
			KEY order_id (order_id),
			KEY status (status)
		) {$c};" );
		$cl = self::table( 'consent_log' );
		dbDelta( "CREATE TABLE {$cl} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			consent_id char(32) NOT NULL,
			choices varchar(200) NOT NULL DEFAULT '',
			action varchar(20) NOT NULL DEFAULT '',
			region varchar(20) NOT NULL DEFAULT '',
			mode varchar(10) NOT NULL DEFAULT '',
			version int(10) unsigned NOT NULL DEFAULT 1,
			ip_hash char(16) NOT NULL DEFAULT '',
			url varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY consent_id (consent_id),
			KEY created_at (created_at)
		) {$c};" );
		$cp = self::table( 'coupons' );
		dbDelta( "CREATE TABLE {$cp} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code varchar(40) NOT NULL,
			type varchar(10) NOT NULL DEFAULT 'percent',
			amount int(11) NOT NULL DEFAULT 0,
			currency char(3) NOT NULL DEFAULT 'EUR',
			event_ids text NULL,
			starts_at datetime NULL,
			ends_at datetime NULL,
			max_uses int(11) NULL,
			max_per_email int(11) NULL,
			min_tickets int(11) NOT NULL DEFAULT 1,
			used int(11) NOT NULL DEFAULT 0,
			status varchar(10) NOT NULL DEFAULT 'active',
			note varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code)
		) {$c};" );
		$inv = self::table( 'invoices' );
		dbDelta( "CREATE TABLE {$inv} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			kind varchar(10) NOT NULL DEFAULT 'invoice',
			year smallint(5) unsigned NOT NULL,
			seq int(10) unsigned NOT NULL,
			number varchar(40) NOT NULL,
			total_cents int(11) NOT NULL DEFAULT 0,
			currency char(3) NOT NULL DEFAULT 'EUR',
			data longtext NOT NULL,
			issued_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY number (number),
			UNIQUE KEY year_seq (year,seq),
			UNIQUE KEY order_kind (order_id,kind)
		) {$c};" );
		$wl = self::table( 'waitlist' );
		dbDelta( "CREATE TABLE {$wl} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			ticket_type_id bigint(20) unsigned NOT NULL,
			name varchar(190) NOT NULL DEFAULT '',
			email varchar(190) NOT NULL,
			qty smallint(5) unsigned NOT NULL DEFAULT 1,
			status varchar(12) NOT NULL DEFAULT 'waiting',
			token char(32) NOT NULL,
			hold_token char(40) NOT NULL DEFAULT '',
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			locale varchar(20) NOT NULL DEFAULT '',
			invited_at datetime NULL,
			expires_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY event_status (event_id,status),
			KEY email (email)
		) {$c};" );
		update_option( self::OPTION, BFES_DB_VERSION );
	}

	/**
	 * The Checkout and My tickets pages: an existing published page with the shortcode is used, otherwise one is
	 * made. Their ids are kept in options (Event Tickets → Settings can change them).
	 */
	public static function create_pages() {
		$pages = array(
			BFES_Settings::CHECKOUT_PAGE   => array( 'bfes_checkout', __( 'Checkout', 'artistlab-event-tickets-check-in' ), 'event-checkout' ),
			BFES_Settings::MY_TICKETS_PAGE => array( 'bfes_my_tickets', __( 'My tickets', 'artistlab-event-tickets-check-in' ), 'my-tickets' ),
		);
		foreach ( $pages as $option => $p ) {
			$id = (int) get_option( $option );
			if ( $id && 'publish' === get_post_status( $id ) ) {
				continue;
			}
			global $wpdb;
			$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_content LIKE %s ORDER BY ID ASC LIMIT 1", '%[' . $wpdb->esc_like( $p[0] ) . '%' ) ); // phpcs:ignore WordPress.DB
			if ( ! $found ) {
				$found = (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $p[1], 'post_name' => $p[2], 'post_content' => '<!-- wp:shortcode -->[' . $p[0] . ']<!-- /wp:shortcode -->', 'comment_status' => 'closed' ) );
			}
			if ( $found ) {
				update_option( $option, $found );
			}
		}
	}
}
