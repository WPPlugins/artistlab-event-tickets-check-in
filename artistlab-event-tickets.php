<?php
/**
 * Plugin Name:       ArtistLab Event Tickets & Check-in
 * Plugin URI:        https://artist-lab.com/event-tickets/
 * Description:       Events and ticketing for WordPress: event pages, ticket types with stock that can never be oversold, Stripe checkout, QR tickets by email, My tickets, a check-in scanner for the door, attendee lists with export, speakers and organisers, and GDPR tools. ArtistLab Event Tickets Pro adds the page builder, invoices, coupons, automations, engagement widgets, the AI writer, a cookie banner and more.
 * Version:           0.27.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Artist Lab
 * Author URI:        https://artist-lab.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       artistlab-event-tickets-check-in
 *
 * @package ArtistLab_Event_Tickets
 */

defined( 'ABSPATH' ) || exit;

// Two copies of ArtistLab Event Tickets (an older folder such as event-suite or breakfree-event-suite, and this one) use the same
// code and data: only one may run. Settings, events and orders are kept, so switching is: activate this one,
// deactivate the old one, then delete it.
if ( defined( 'BFES_VERSION' ) ) {
	add_action( 'admin_notices', static function () {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'ArtistLab Event Tickets is installed twice: please deactivate and delete the older copy. Your events, orders and settings are kept.', 'artistlab-event-tickets-check-in' ) . '</p></div>';
	} );
	return;
}

define( 'BFES_VERSION', '0.27.0' );
define( 'BFES_DB_VERSION', 15 );
define( 'BFES_FILE', __FILE__ );
define( 'BFES_DIR', __DIR__ );

// Inside a condition: PHP creates top-level functions when it reads the file, before the check above runs, so an old copy
// that is still active would otherwise stop this one from being activated ("Cannot redeclare").
if ( ! function_exists( 'bfes_inline_script' ) ) {
	/**
	 * Adds a small script of this plugin to the page the WordPress way: printed in the footer, after the markup it uses.
	 *
	 * @param string $key Which script (one per screen).
	 * @param string $js  The code.
	 */
	function bfes_inline_script( $key, $js ) {
		$handle = 'bfes-inline-' . sanitize_key( $key );
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script( $handle, false, array(), BFES_VERSION, true );
		}
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, $js );
	}
}

require_once __DIR__ . '/includes/class-bfes-install.php';
require_once __DIR__ . '/includes/class-bfes-events.php';
require_once __DIR__ . '/includes/class-bfes-ticket-types.php';
require_once __DIR__ . '/includes/class-bfes-inventory.php';
require_once __DIR__ . '/includes/class-bfes-rest.php';
require_once __DIR__ . '/includes/class-bfes-frontend.php';
require_once __DIR__ . '/includes/class-bfes-qr.php';
require_once __DIR__ . '/includes/class-bfes-phone.php';
require_once __DIR__ . '/includes/class-bfes-media.php';
require_once __DIR__ . '/includes/class-bfes-orders.php';
require_once __DIR__ . '/includes/class-bfes-questions.php';
require_once __DIR__ . '/includes/class-bfes-recurring.php';
require_once __DIR__ . '/includes/class-bfes-guest-list.php';
require_once __DIR__ . '/includes/class-bfes-emails.php';
require_once __DIR__ . '/includes/payments/class-bfes-payments.php';
require_once __DIR__ . '/includes/payments/class-bfes-stripe.php';
require_once __DIR__ . '/includes/class-bfes-checkout.php';
require_once __DIR__ . '/includes/class-bfes-ticket-page.php';
require_once __DIR__ . '/includes/class-bfes-check-in.php';
require_once __DIR__ . '/includes/class-bfes-people.php';
require_once __DIR__ . '/includes/class-bfes-templates.php';
require_once __DIR__ . '/includes/class-bfes-privacy.php';
require_once __DIR__ . '/includes/class-bfes-helper.php';
require_once __DIR__ . '/includes/class-bfes-my-tickets.php';
require_once __DIR__ . '/includes/class-bfes-google.php';
require_once __DIR__ . '/includes/class-bfes-calendar.php';
require_once __DIR__ . '/includes/class-bfes-calendar-view.php';
require_once __DIR__ . '/includes/class-bfes-social.php';
require_once __DIR__ . '/includes/class-bfes-blocks.php';
require_once __DIR__ . '/includes/class-bfes-waitlist.php';
require_once __DIR__ . '/includes/class-bfes-importer-eventin.php';
require_once __DIR__ . '/includes/admin/class-bfes-settings.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-help.php';
require_once __DIR__ . '/includes/admin/class-bfes-event-editor.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-orders.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-attendees.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-scan.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-people.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-templates.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-waitlist.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-guest-list.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-import.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin.php';
require_once __DIR__ . '/includes/admin/class-bfes-admin-event-form.php';

register_activation_hook( __FILE__, array( 'BFES_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BFES_Install', 'deactivate' ) );

add_action( 'plugins_loaded', static function () {
	BFES_Install::maybe_upgrade();
	( new BFES_Events() )->register();
	( new BFES_Inventory() )->register();
	( new BFES_Rest() )->register();
	( new BFES_Frontend() )->register();
	( new BFES_Media() )->register();
	( new BFES_Emails() )->register();
	( new BFES_Payments() )->register();
	( new BFES_Checkout() )->register();
	( new BFES_Ticket_Page() )->register();
	( new BFES_Check_In() )->register();
	( new BFES_People() )->register();
	( new BFES_Templates() )->register();
	( new BFES_Privacy() )->register();
	( new BFES_Helper() )->register();
	( new BFES_My_Tickets() )->register();
	( new BFES_Google() )->register();
	( new BFES_Calendar() )->register();
	( new BFES_Calendar_View() )->register();
	( new BFES_Social() )->register();
	( new BFES_Blocks() )->register();
	( new BFES_Waitlist() )->register();
	( new BFES_Recurring() )->register();
	( new BFES_Guest_List() )->register();
	( new BFES_Importer_Eventin() )->register();
	add_action( 'rest_api_init', array( 'BFES_Admin_Import', 'routes' ) ); // The import runs over REST from its screen.
	BFES_Settings::hooks();
	if ( is_admin() ) {
		( new BFES_Admin() )->register();
		( new BFES_Admin_Event_Form() )->register();
		( new BFES_Settings() )->register();
		( new BFES_Event_Editor() )->register();
		( new BFES_Admin_Orders() )->register();
		( new BFES_Admin_Attendees() )->register();
		( new BFES_Admin_Scan() )->register();
		( new BFES_Admin_People() )->register();
		( new BFES_Admin_Templates() )->register();
		( new BFES_Admin_Waitlist() )->register();
		( new BFES_Admin_Guest_List() )->register();
		( new BFES_Admin_Import() )->register();
	}
	do_action( 'bfes_loaded' ); // ArtistLab Event Tickets Pro starts here.
} );
