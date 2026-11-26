<?php
/**
 * Storage of connected Facebook Pages and Instagram accounts ("destinations").
 *
 * Destination keys: "fb:{page_id}" and "ig:{ig_user_id}". An Instagram account always publishes
 * with the token of the Facebook Page it is linked to. Add-on networks add their own
 * destinations through the Networks registry.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Connections repository.
 */
final class Connections {

	/**
	 * Raw option.
	 *
	 * @return array
	 */
	public static function raw() {
		$data = get_option( Plugin::OPTION_CONNECTIONS, array() );
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		return array_merge(
			array(
				'pages'        => array(),
				'user_name'    => '',
				'user_token'   => '',
				'user_expires' => 0,
				'connected_at' => 0,
				'method'       => '',
			),
			$data
		);
	}

	/**
	 * Save from a list of Graph pages.
	 *
	 * @param array  $pages        Pages from me/accounts (or a single page).
	 * @param string $user_name    Name of the connecting Facebook user.
	 * @param string $user_token   Long lived user token ('' if unknown).
	 * @param int    $user_expires Expiry timestamp of the user token (0 = unknown/never).
	 * @param string $method       oauth|manual|connect (connect = central app of an add-on).
	 * @return int Number of pages stored.
	 */
	public static function store( array $pages, $user_name, $user_token, $user_expires, $method ) {
		$stored = array();
		foreach ( $pages as $page ) {
			if ( empty( $page['id'] ) || empty( $page['access_token'] ) ) {
				continue;
			}
			$tasks = isset( $page['tasks'] ) ? (array) $page['tasks'] : array();
			if ( $tasks && ! array_intersect( $tasks, array( 'CREATE_CONTENT', 'MANAGE' ) ) ) {
				// The user cannot post on this page: skip it.
				continue;
			}
			$ig = isset( $page['instagram_business_account'] ) && is_array( $page['instagram_business_account'] ) ? $page['instagram_business_account'] : array();

			$stored[ (string) $page['id'] ] = array(
				'id'          => (string) $page['id'],
				'name'        => isset( $page['name'] ) ? sanitize_text_field( $page['name'] ) : (string) $page['id'],
				'picture'     => isset( $page['picture']['data']['url'] ) ? esc_url_raw( $page['picture']['data']['url'] ) : '',
				'token'       => Crypto::encrypt( (string) $page['access_token'] ),
				'ig_id'       => isset( $ig['id'] ) ? (string) $ig['id'] : '',
				'ig_username' => isset( $ig['username'] ) ? sanitize_text_field( $ig['username'] ) : '',
				'ig_picture'  => isset( $ig['profile_picture_url'] ) ? esc_url_raw( $ig['profile_picture_url'] ) : '',
			);
		}

		update_option(
			Plugin::OPTION_CONNECTIONS,
			array(
				'pages'        => $stored,
				'user_name'    => sanitize_text_field( $user_name ),
				'user_token'   => Crypto::encrypt( $user_token ),
				'user_expires' => (int) $user_expires,
				'connected_at' => time(),
				'method'       => $method,
			),
			false
		);
		delete_option( Plugin::OPTION_HEALTH );

		return count( $stored );
	}

	/**
	 * Forget everything.
	 */
	public static function disconnect() {
		delete_option( Plugin::OPTION_CONNECTIONS );
		delete_option( Plugin::OPTION_HEALTH );
	}

	/**
	 * Is at least one destination connected?
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return (bool) self::destinations();
	}

	/**
	 * Is a Meta (Facebook) page connected?
	 *
	 * @return bool
	 */
	public static function is_meta_connected() {
		$raw = self::raw();
		return ! empty( $raw['pages'] );
	}

	/**
	 * All destinations, keyed by destination key.
	 *
	 * @return array[] key => {key, network, id, label, page_id, picture}
	 */
	public static function destinations() {
		$out = array();
		foreach ( self::raw()['pages'] as $page ) {
			$out[ 'fb:' . $page['id'] ] = array(
				'key'     => 'fb:' . $page['id'],
				'network' => 'facebook',
				'id'      => $page['id'],
				'label'   => $page['name'],
				'page_id' => $page['id'],
				'picture' => $page['picture'],
			);
			if ( '' !== $page['ig_id'] ) {
				$out[ 'ig:' . $page['ig_id'] ] = array(
					'key'     => 'ig:' . $page['ig_id'],
					'network' => 'instagram',
					'id'      => $page['ig_id'],
					'label'   => '' !== $page['ig_username'] ? '@' . $page['ig_username'] : $page['ig_id'],
					'page_id' => $page['id'],
					'picture' => $page['ig_picture'],
				);
			}
		}
		$out = array_merge( $out, Networks::extra_destinations() );

		/**
		 * Filter the available destinations.
		 *
		 * @param array $out Destinations.
		 */
		return (array) apply_filters( 'assurio_sp_destinations', $out );
	}

	/**
	 * One destination.
	 *
	 * @param string $key Destination key.
	 * @return array|null
	 */
	public static function destination( $key ) {
		$all = self::destinations();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Decrypted page token for a destination.
	 *
	 * @param string $key Destination key.
	 * @return string
	 */
	public static function token_for( $key ) {
		$dest = self::destination( $key );
		if ( ! $dest ) {
			return '';
		}
		if ( ! Networks::is_core( $dest['network'] ) ) {
			$network = Networks::get( $dest['network'] );
			return $network && is_callable( $network['token'] ) ? (string) call_user_func( $network['token'], $dest ) : '';
		}
		$pages = self::raw()['pages'];
		return isset( $pages[ $dest['page_id'] ] ) ? Crypto::decrypt( $pages[ $dest['page_id'] ]['token'] ) : '';
	}

	/**
	 * Decrypted long lived user token ('' if not stored).
	 *
	 * @return string
	 */
	public static function user_token() {
		return Crypto::decrypt( self::raw()['user_token'] );
	}

	/**
	 * Human label with network prefix.
	 *
	 * @param string $key Destination key.
	 * @return string
	 */
	public static function label( $key ) {
		$dest = self::destination( $key );
		if ( ! $dest ) {
			return $key;
		}
		return self::network_name( $dest['network'] ) . ' - ' . $dest['label'];
	}

	/**
	 * Display name of a network.
	 *
	 * @param string $network Network key.
	 * @return string
	 */
	public static function network_name( $network ) {
		return Networks::label( $network );
	}

	/**
	 * Networks in display order.
	 *
	 * @return string[]
	 */
	public static function networks() {
		return Networks::ids();
	}

	/**
	 * Were the pages connected through a central app (an add-on), not the site's own Meta app?
	 *
	 * @return bool
	 */
	public static function uses_central_app() {
		return 'connect' === self::raw()['method'];
	}
}
