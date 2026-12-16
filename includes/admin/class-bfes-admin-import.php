<?php
/**
 * Event Tickets → Import: bring events, tickets and buyers over from Eventin. First a look at what is there (nothing
 * changes), then the import, event by event with a progress bar, then a report with links. Running it again only
 * adds events that are new. The menu item shows when Eventin data is found.
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Admin_Import {

	const PAGE = 'bfes-import';
	const CAP  = 'manage_options';

	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ), 30 );
	}

	public function menu() {
		$parent = BFES_Importer_Eventin::available() ? BFES_Admin::SLUG : ''; // Hidden from the menu without Eventin data.
		add_submenu_page( $parent, __( 'Import', 'artistlab-event-tickets-check-in' ), __( 'Import from Eventin', 'artistlab-event-tickets-check-in' ), self::CAP, self::PAGE, array( $this, 'page' ) );
	}

	public static function url() {
		return BFES_Admin::url( self::PAGE );
	}

	public static function routes() {
		register_rest_route( BFES_Rest::NS, '/import/eventin', array(
			'methods'             => 'POST',
			'permission_callback' => static function () { return current_user_can( self::CAP ); },
			'callback'            => static function ( WP_REST_Request $r ) {
				update_option( 'bfes_eventin_redirect', $r['redirect'] ? 1 : 0, false );
				$res = BFES_Importer_Eventin::import_event( (int) $r['event'], (bool) $r['orders'] );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$res['title'] = get_the_title( (int) $res['event'] );
				$res['edit']  = BFES_Admin::url( 'bfes-event', array( 'id' => (int) $res['event'] ) );
				$res['view']  = get_permalink( (int) $res['event'] );
				return $res;
			},
		) );
	}

	public function page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'artistlab-event-tickets-check-in' ) );
		}
		$scan = BFES_Importer_Eventin::scan();
		$t    = $scan['totals'];
		echo '<div class="wrap bfes-admin bfes-import"><div class="bfes-set-head"><h1>' . esc_html__( 'Import from Eventin', 'artistlab-event-tickets-check-in' ) . '</h1></div><hr class="wp-header-end">';
		if ( ! $scan['events'] ) {
			echo '<section class="bfes-set-card bfes-ppl-empty"><p>' . esc_html__( 'No Eventin events were found on this site.', 'artistlab-event-tickets-check-in' ) . '</p></section></div>';
			return;
		}
		echo '<p class="bfes-halls__intro">' . esc_html__( 'Copies your Eventin events into ArtistLab Event Tickets: text, picture, categories, date and place, ticket types with prices and stock, and every paid attendee as an order with a QR ticket (checked-in ones stay checked in). Eventin itself is not changed, and nobody gets an email. You can run it again later: only new events are added.', 'artistlab-event-tickets-check-in' ) . '</p>';
		echo '<ul class="bfes-seat-stats bfes-import__totals">';
		foreach ( array( 'new' => __( 'Events to import', 'artistlab-event-tickets-check-in' ), 'tickets' => __( 'Ticket types', 'artistlab-event-tickets-check-in' ), 'orders' => __( 'Orders', 'artistlab-event-tickets-check-in' ), 'attendees' => __( 'Tickets', 'artistlab-event-tickets-check-in' ) ) as $k => $label ) {
			echo '<li><strong>' . (int) $t[ $k ] . '</strong><span>' . esc_html( $label ) . '</span></li>';
		}
		echo '</ul>';
		echo '<section class="bfes-set-card bfes-import__opts"><label class="bfes-st__check"><input type="checkbox" id="bfes-imp-orders" checked> ' . esc_html__( 'With orders and attendees (their tickets get new QR codes; the old Eventin tickets keep working only while Eventin is active)', 'artistlab-event-tickets-check-in' ) . '</label>'
			. '<label class="bfes-st__check"><input type="checkbox" id="bfes-imp-redirect" checked> ' . esc_html__( 'Send visitors of the old event addresses to the new pages (when Eventin is switched off)', 'artistlab-event-tickets-check-in' ) . '</label>'
			. '<p><button type="button" class="bfes-btn-ink" id="bfes-imp-go"' . ( $t['new'] ? '' : ' disabled' ) . '>' . esc_html( $t['new'] ? sprintf( /* translators: %d: events. */ _n( 'Import %d event', 'Import %d events', $t['new'], 'artistlab-event-tickets-check-in' ), $t['new'] ) : __( 'Everything is imported', 'artistlab-event-tickets-check-in' ) ) . '</button></p>'
			. '<div class="bfes-import__progress" hidden><span class="bfes-seat-bar"><i style="width:0"></i></span><p class="bfes-import__now" aria-live="polite"></p></div></section>';
		echo '<table class="widefat striped bfes-import__list"><thead><tr><th>' . esc_html__( 'Eventin event', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Date', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Ticket types', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Orders', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'Tickets', 'artistlab-event-tickets-check-in' ) . '</th><th>' . esc_html__( 'In ArtistLab Event Tickets', 'artistlab-event-tickets-check-in' ) . '</th></tr></thead><tbody>';
		foreach ( $scan['events'] as $e ) {
			echo '<tr data-etn="' . (int) $e['id'] . '"' . ( $e['imported'] ? ' data-done="1"' : '' ) . '><td><strong>' . esc_html( $e['title'] ) . '</strong>' . ( 'publish' !== $e['status'] ? ' <span class="bfes-stamp is-draft">' . esc_html( $e['status'] ) . '</span>' : '' ) . ( $e['warning'] ? '<small class="bfes-import__warn">' . esc_html( $e['warning'] ) . '</small>' : '' ) . '</td>'
				. '<td>' . esc_html( $e['start'] ? mysql2date( get_option( 'date_format' ) . ' H:i', $e['start'] ) : '–' ) . '</td><td>' . (int) $e['tickets'] . '</td><td>' . (int) $e['orders'] . '</td><td>' . (int) $e['attendees'] . '</td>'
				. '<td class="bfes-import__state">' . ( $e['imported'] ? '<a href="' . esc_url( BFES_Admin::url( 'bfes-event', array( 'id' => $e['imported'] ) ) ) . '">' . esc_html__( 'Imported', 'artistlab-event-tickets-check-in' ) . '</a>' : '<span class="bfes-stamp is-over">' . esc_html__( 'Not yet', 'artistlab-event-tickets-check-in' ) . '</span>' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		$i18n = array(
			/* translators: %s: event name. */
			'doing' => __( 'Importing %s …', 'artistlab-event-tickets-check-in' ),
			/* translators: 1: events, 2: orders, 3: tickets. */
			'done'  => __( 'Done: %1$d events, %2$d orders, %3$d tickets imported.', 'artistlab-event-tickets-check-in' ),
			'ok'    => __( 'Imported', 'artistlab-event-tickets-check-in' ),
			'view'  => __( 'View', 'artistlab-event-tickets-check-in' ),
			/* translators: %s: event name and reason. */
			'fail'  => __( 'Not imported: %s', 'artistlab-event-tickets-check-in' ),
		);
		ob_start();
		?>
		(function () {
			var go = document.getElementById('bfes-imp-go'); if (!go) { return; }
			var T = <?php echo wp_json_encode( $i18n ); ?>, api = <?php echo wp_json_encode( esc_url_raw( rest_url( BFES_Rest::NS . '/import/eventin' ) ) ); ?>, nonce = <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>;
			var esc = function (s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; };
			go.addEventListener('click', function () {
				var rows = Array.prototype.slice.call(document.querySelectorAll('.bfes-import__list tr[data-etn]:not([data-done])'));
				var box = document.querySelector('.bfes-import__progress'), bar = box.querySelector('i'), now = box.querySelector('.bfes-import__now');
				var sum = { e: 0, o: 0, t: 0 }, i = 0;
				go.disabled = true; box.hidden = false;
				window.onbeforeunload = function () { return true; };
				(function next() {
					if (i >= rows.length) { window.onbeforeunload = null; now.textContent = T.done.replace('%1$d', sum.e).replace('%2$d', sum.o).replace('%3$d', sum.t); bar.style.width = '100%'; return; }
					var tr = rows[i], name = tr.querySelector('strong').textContent;
					now.textContent = T.doing.replace('%s', name);
					fetch(api, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce }, body: JSON.stringify({ event: Number(tr.getAttribute('data-etn')), orders: document.getElementById('bfes-imp-orders').checked, redirect: document.getElementById('bfes-imp-redirect').checked }) })
						.then(function (r) { return r.json().then(function (d) { if (!r.ok) { throw new Error(d.message || r.status); } return d; }); })
						.then(function (d) { sum.e++; sum.o += d.orders; sum.t += d.attendees; tr.setAttribute('data-done', '1'); tr.querySelector('.bfes-import__state').innerHTML = '<a href="' + esc(d.edit) + '">' + esc(T.ok) + '</a> · <a href="' + esc(d.view) + '" target="_blank" rel="noopener">' + esc(T.view) + '</a>'; })
						.catch(function (e) { tr.querySelector('.bfes-import__state').textContent = T.fail.replace('%s', e.message); })
						.then(function () { i++; bar.style.width = Math.round(100 * i / rows.length) + '%'; next(); });
				})();
			});
		})();
		<?php
		bfes_inline_script( 'import', (string) ob_get_clean() );
	}
}
