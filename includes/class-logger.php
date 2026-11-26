<?php
/**
 * Activity log (site wide, capped) next to the per post status.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Logger.
 */
final class Logger {

	const OPTION = 'assurio_sp_log';
	const MAX    = 300;

	/**
	 * Add an entry.
	 *
	 * @param string $level   info|success|error|test.
	 * @param string $message Message.
	 * @param int    $post_id Post id (0 = none).
	 * @param string $dest    Destination key.
	 * @param string $link    Link to the social post.
	 */
	public static function add( $level, $message, $post_id = 0, $dest = '', $link = '' ) {
		$log = get_option( self::OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				'time'    => time(),
				'level'   => sanitize_key( $level ),
				'message' => wp_strip_all_tags( (string) $message ),
				'post_id' => (int) $post_id,
				'dest'    => (string) $dest,
				'link'    => esc_url_raw( (string) $link ),
				'user'    => get_current_user_id(),
			)
		);
		update_option( self::OPTION, array_slice( $log, 0, self::MAX ), false );
	}

	/**
	 * Entries, newest first.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function entries( $limit = 100 ) {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? array_slice( $log, 0, $limit ) : array();
	}

	/**
	 * Clear.
	 */
	public static function clear() {
		delete_option( self::OPTION );
	}
}
