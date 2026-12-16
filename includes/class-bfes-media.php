<?php
/**
 * Smaller files for event media, without visible loss of quality.
 *
 * Only media uploaded from the ArtistLab Event Tickets editor is touched (its uploads carry `bfes_media=1`); the rest of the
 * site's media library is left as it is.
 *
 * Images
 *   - The sizes WordPress makes (and the "scaled" full size of big photos) are saved as WebP at quality 82 when the
 *     server can write WebP (otherwise JPEG at 82). WebP at 82 looks the same as the original JPEG to the eye and
 *     is typically 25–35 % smaller; together with the size cap photos usually shrink by 70–90 %.
 *   - Photos larger than 2400 px are scaled down to 2400 px (enough for full-screen on retina laptops).
 *   - Camera data (EXIF: GPS position, camera model) is not copied into the new files.
 *   - The untouched original is kept unless "Keep original uploads" is switched off in Settings.
 *
 * Video
 *   - Uploaded as it is. ArtistLab Event Tickets Pro can make it smaller in the background (hook bfes_video_uploaded); for long
 *     or big videos the editor suggests a YouTube or Vimeo link.
 *
 * Saved per attachment: _bfes_optim { before, after, format, at } and, for video, _bfes_video_status
 * (queued, working, done, kept, failed, unavailable) and _bfes_video_poster (attachment id).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Media {

	const QUALITY        = 82;
	const MAX_EDGE       = 2400;
	const KEEP_ORIGINALS = 'bfes_keep_originals';

	public function register() {
		add_filter( 'image_editor_output_format', array( __CLASS__, 'output_format' ) );
		add_filter( 'wp_editor_set_quality', array( __CLASS__, 'quality' ), 10, 2 );
		add_filter( 'big_image_size_threshold', array( __CLASS__, 'threshold' ) );
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'after_generate' ), 20, 2 );
		add_action( 'add_attachment', array( __CLASS__, 'mark_upload' ) );
		add_filter( 'wp_prepare_attachment_for_js', array( __CLASS__, 'for_js' ), 10, 2 );
	}

	/** Is this request an upload from the ArtistLab Event Tickets editor? */
	public static function is_ours() {
		return ! empty( $_REQUEST['bfes_media'] ) || ! empty( $GLOBALS['bfes_media_upload'] ); // phpcs:ignore WordPress.Security.NonceVerification -- only a flag; the upload itself is checked by WordPress.
	}

	public static function webp_supported() {
		return function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
	}

	public static function output_format( $formats ) {
		if ( ! self::is_ours() ) {
			return $formats;
		}
		$to = self::webp_supported() ? 'image/webp' : 'image/jpeg';
		foreach ( array( 'image/jpeg', 'image/png', 'image/heic', 'image/heif' ) as $from ) {
			// PNGs with transparency keep it in WebP; without WebP support PNGs stay PNG (JPEG has no transparency).
			if ( 'image/png' === $from && 'image/webp' !== $to ) {
				continue;
			}
			$formats[ $from ] = $to;
		}
		return $formats;
	}

	public static function quality( $quality, $mime = '' ) {
		return self::is_ours() && in_array( $mime, array( 'image/webp', 'image/jpeg' ), true ) ? self::QUALITY : $quality;
	}

	public static function threshold( $threshold ) {
		return self::is_ours() ? self::MAX_EDGE : $threshold;
	}

	/** Remembers that an attachment came from the editor (so later jobs know it is ours). */
	public static function mark_upload( $attachment_id ) {
		if ( self::is_ours() ) {
			update_post_meta( $attachment_id, '_bfes_media', 1 );
		}
	}

	/**
	 * After WordPress made the sizes: record the saving, drop the original if asked to, queue videos.
	 */
	public static function after_generate( $meta, $attachment_id ) {
		if ( ! self::is_ours() && ! get_post_meta( $attachment_id, '_bfes_media', true ) ) {
			return $meta;
		}
		$file = get_attached_file( $attachment_id );
		$mime = (string) get_post_mime_type( $attachment_id );
		if ( 0 === strpos( $mime, 'image/' ) && is_array( $meta ) && ! empty( $meta['file'] ) ) {
			$dir      = trailingslashit( dirname( $file ) );
			$original = ! empty( $meta['original_image'] ) ? $dir . $meta['original_image'] : $file;
			$before   = is_file( $original ) ? (int) filesize( $original ) : 0;
			$served   = ! empty( $meta['sizes']['large']['file'] ) ? $dir . $meta['sizes']['large']['file'] : $file;
			$after    = is_file( $served ) ? (int) filesize( $served ) : $before;
			if ( ! get_option( self::KEEP_ORIGINALS, 1 ) && ! empty( $meta['original_image'] ) && is_file( $original ) && $original !== $file ) {
				wp_delete_file( $original );
				unset( $meta['original_image'] );
			}
			update_post_meta( $attachment_id, '_bfes_optim', array( 'before' => $before, 'after' => $after, 'format' => (string) wp_check_filetype( $served )['type'], 'at' => time() ) );
		} elseif ( 0 === strpos( $mime, 'video/' ) ) {
			if ( has_action( 'bfes_video_uploaded' ) ) {
				/**
				 * A video was uploaded from the ArtistLab Event Tickets editor (ArtistLab Event Tickets Pro makes it smaller).
				 *
				 * @param int $attachment_id
				 */
				do_action( 'bfes_video_uploaded', (int) $attachment_id );
			} else {
				update_post_meta( $attachment_id, '_bfes_video_status', 'asis' );
			}
		}
		return $meta;
	}

	/* ------------------------------------------------------------------ for the editor */

	/** "3,2 MB" */
	public static function size( $bytes ) {
		return size_format( max( 0, (int) $bytes ), $bytes >= MB_IN_BYTES ? 1 : 0 );
	}

	/** Can uploaded videos be made smaller here? (ArtistLab Event Tickets Pro with ffmpeg on the server.) */
	public static function can_shrink_video() {
		return (bool) apply_filters( 'bfes_can_shrink_video', false );
	}

	/** What the editor shows under a file: "Optimised: 4,1 MB → 380 KB". */
	public static function note( $attachment_id ) {
		$o      = get_post_meta( $attachment_id, '_bfes_optim', true );
		$status = (string) get_post_meta( $attachment_id, '_bfes_video_status', true );
		$labels = array(
			'queued'      => __( 'Waiting to be made smaller…', 'artistlab-event-tickets-check-in' ),
			'working'     => __( 'Being made smaller…', 'artistlab-event-tickets-check-in' ),
			'failed'      => __( 'Could not be made smaller; used as uploaded.', 'artistlab-event-tickets-check-in' ),
			'unavailable' => __( 'This server cannot shrink videos; used as uploaded.', 'artistlab-event-tickets-check-in' ),
			'kept'        => __( 'Already small; used as uploaded.', 'artistlab-event-tickets-check-in' ),
			'asis'        => __( 'Used as uploaded.', 'artistlab-event-tickets-check-in' ),
		);
		if ( isset( $labels[ $status ] ) && ( 'kept' !== $status || ! $o ) ) {
			return $labels[ $status ];
		}
		if ( is_array( $o ) && ! empty( $o['before'] ) ) {
			/* translators: 1: size before, 2: size after. */
			return sprintf( __( 'Made smaller: %1$s → %2$s', 'artistlab-event-tickets-check-in' ), self::size( $o['before'] ), self::size( $o['after'] ) );
		}
		return '';
	}

	public static function for_js( $response, $attachment ) {
		if ( get_post_meta( $attachment->ID, '_bfes_media', true ) ) {
			$response['bfesNote'] = self::note( $attachment->ID );
		}
		return $response;
	}
}
