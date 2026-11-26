<?php
/**
 * Prepares an Instagram-proof JPEG from a media library image.
 *
 * Instagram (Content Publishing API) accepts JPEG only, aspect ratio between 4:5 and 1.91:1,
 * 320 to 1440 pixels wide and at most 8 MB. WordPress images are often WebP/PNG or have a
 * different ratio, so we make a centred crop + resize and keep it in uploads/assurio-social-publisher/.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Image preparation.
 */
final class Image {

	const MIN_RATIO = 0.8;   // 4:5 portrait.
	const MAX_RATIO = 1.91;  // 1.91:1 landscape.
	const MAX_WIDTH = 1440;
	const MIN_WIDTH = 320;
	const MAX_BYTES = 8388608;
	const DIR       = 'assurio-social-publisher';

	/**
	 * Folder (path + url) inside uploads.
	 *
	 * @return array{path:string,url:string}
	 */
	public static function dir() {
		$uploads = wp_upload_dir( null, false );
		return array(
			'path' => trailingslashit( $uploads['basedir'] ) . self::DIR,
			'url'  => trailingslashit( $uploads['baseurl'] ) . self::DIR,
		);
	}

	/**
	 * Create the folder (with an index.php so it cannot be listed).
	 */
	public static function ensure_dir() {
		$dir = self::dir();
		if ( ! is_dir( $dir['path'] ) ) {
			wp_mkdir_p( $dir['path'] );
		}
		$index = $dir['path'] . '/index.php';
		if ( is_dir( $dir['path'] ) && ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Image attachment to use for a post: the override from the metabox, else the featured image.
	 *
	 * @param int $post_id Post id.
	 * @return int 0 when there is none.
	 */
	public static function attachment_for( $post_id ) {
		$override = (int) get_post_meta( $post_id, Metabox::META_IMAGE, true );
		if ( $override && wp_attachment_is_image( $override ) ) {
			return $override;
		}
		$thumb = (int) get_post_thumbnail_id( $post_id );
		return ( $thumb && wp_attachment_is_image( $thumb ) ) ? $thumb : 0;
	}

	/**
	 * Return the public URL of an Instagram-ready JPEG for an attachment, creating it when needed.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return string|WP_Error
	 */
	public static function instagram_url( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			// Media offloaded to a CDN: fall back to the full size URL and let Meta judge it.
			$src = wp_get_attachment_image_url( $attachment_id, 'full' );
			return $src ? $src : new WP_Error( 'assurio_sp_no_image', __( 'The image file cannot be found.', 'assurio-social-publisher' ) );
		}

		self::ensure_dir();
		$dir  = self::dir();
		$hash = substr( md5( $file . '|' . filemtime( $file ) . '|' . self::MAX_WIDTH ), 0, 10 );
		$name = sprintf( 'ig-%d-%s.jpg', $attachment_id, $hash );
		$dest = $dir['path'] . '/' . $name;

		if ( file_exists( $dest ) ) {
			return $dir['url'] . '/' . $name;
		}

		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}

		$size = $editor->get_size();
		$w    = (int) $size['width'];
		$h    = (int) $size['height'];
		if ( $w < 1 || $h < 1 ) {
			return new WP_Error( 'assurio_sp_bad_image', __( 'The image has no valid size.', 'assurio-social-publisher' ) );
		}

		$crop = self::crop_box( $w, $h );
		if ( $crop ) {
			$res = $editor->crop( $crop['x'], $crop['y'], $crop['w'], $crop['h'] );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$w = $crop['w'];
			$h = $crop['h'];
		}

		if ( $w > self::MAX_WIDTH ) {
			$res = $editor->resize( self::MAX_WIDTH, null, false );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		} elseif ( $w < self::MIN_WIDTH ) {
			return new WP_Error(
				'assurio_sp_small_image',
				/* translators: %d: minimum width in pixels */
				sprintf( __( 'The image is too small for Instagram (minimum %d pixels wide).', 'assurio-social-publisher' ), self::MIN_WIDTH )
			);
		}

		$editor->set_quality( 88 );
		$saved = $editor->save( $dest, 'image/jpeg' );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( filesize( $saved['path'] ) > self::MAX_BYTES ) {
			$editor->set_quality( 72 );
			$saved = $editor->save( $dest, 'image/jpeg' );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		return $dir['url'] . '/' . basename( $saved['path'] );
	}

	/**
	 * Centred crop box that brings the ratio within Instagram limits, or null when already fine.
	 *
	 * @param int $w Width.
	 * @param int $h Height.
	 * @return array|null {x,y,w,h}
	 */
	public static function crop_box( $w, $h ) {
		$ratio = $w / $h;
		if ( $ratio < self::MIN_RATIO ) {
			$new_h = (int) floor( $w / self::MIN_RATIO );
			return array(
				'x' => 0,
				'y' => (int) floor( ( $h - $new_h ) / 2 ),
				'w' => $w,
				'h' => $new_h,
			);
		}
		if ( $ratio > self::MAX_RATIO ) {
			$new_w = (int) floor( $h * self::MAX_RATIO );
			return array(
				'x' => (int) floor( ( $w - $new_w ) / 2 ),
				'y' => 0,
				'w' => $new_w,
				'h' => $h,
			);
		}
		return null;
	}

	/**
	 * Remove generated files (used on uninstall).
	 */
	public static function purge() {
		$dir = self::dir();
		if ( ! is_dir( $dir['path'] ) ) {
			return;
		}
		foreach ( (array) glob( $dir['path'] . '/*' ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		@rmdir( $dir['path'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
