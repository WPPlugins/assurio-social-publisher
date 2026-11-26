<?php
/**
 * Registry of social networks.
 *
 * The free plugin registers Facebook and Instagram. An add-on registers more networks on the
 * action "assurio_sp_register_networks":
 *
 *     add_action( 'assurio_sp_register_networks', function () {
 *         Assurio\SocialPublisher\Networks::register( 'mastodon', array(
 *             'label'        => 'Mastodon',
 *             'short'        => 'MA',
 *             'limit'        => 500,
 *             'destinations' => 'my_destinations',  // callable(): array key => {key, network, id, label, page_id, picture}
 *             'token'        => 'my_token_for',     // callable( array $destination ): string
 *             'publish'      => 'my_publish',       // callable( array $job ): array{id, url}|WP_Error
 *         ) );
 *     } );
 *
 * A publish callback gets the job: post (WP_Post), destination (array), token, text, link, status.
 * Return a WP_Error with data array( 'transient' => true ) to have the job retried later.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Networks registry.
 */
final class Networks {

	/**
	 * Registered networks.
	 *
	 * @var array[]
	 */
	private static $networks = array();

	/**
	 * Has the registration action run?
	 *
	 * @var bool
	 */
	private static $loaded = false;

	/**
	 * Register (or replace) a network.
	 *
	 * @param string $id   Network key: lowercase letters, digits and dashes.
	 * @param array  $args See the class description.
	 * @return bool
	 */
	public static function register( $id, array $args ) {
		$id = sanitize_key( $id );
		if ( '' === $id ) {
			return false;
		}
		self::$networks[ $id ] = array_merge(
			array(
				'id'           => $id,
				'label'        => ucfirst( $id ),
				'short'        => strtoupper( substr( $id, 0, 2 ) ),
				'text_label'   => '',
				'limit'        => 0,
				'order'        => 50,
				'core'         => false,
				'templates'    => array(),
				'uses_image'   => false,
				'destinations' => null,
				'token'        => null,
				'publish'      => null,
			),
			$args,
			array( 'id' => $id )
		);
		return true;
	}

	/**
	 * Remove a network.
	 *
	 * @param string $id Network key.
	 */
	public static function unregister( $id ) {
		unset( self::$networks[ $id ] );
	}

	/**
	 * Run the registration once.
	 */
	private static function load() {
		if ( self::$loaded ) {
			return;
		}
		self::$loaded = true;
		self::register_core();

		/**
		 * Register extra networks with Networks::register().
		 */
		do_action( 'assurio_sp_register_networks' );
	}

	/**
	 * Facebook and Instagram: built in, published by the Publisher itself.
	 */
	private static function register_core() {
		self::register(
			'facebook',
			array(
				'label'      => 'Facebook',
				'short'      => 'FB',
				'text_label' => __( 'Facebook text', 'assurio-social-publisher' ),
				'order'      => 10,
				'core'       => true,
			)
		);
		self::register(
			'instagram',
			array(
				'label'      => 'Instagram',
				'short'      => 'IG',
				'text_label' => __( 'Instagram caption', 'assurio-social-publisher' ),
				'limit'      => 2200,
				'order'      => 20,
				'core'       => true,
				'uses_image' => true,
			)
		);
	}

	/**
	 * All networks, sorted.
	 *
	 * @return array[] id => args
	 */
	public static function all() {
		self::load();
		$list = self::$networks;
		uasort(
			$list,
			static function ( $a, $b ) {
				return (int) $a['order'] - (int) $b['order'];
			}
		);
		return $list;
	}

	/**
	 * Network keys, sorted.
	 *
	 * @return string[]
	 */
	public static function ids() {
		return array_keys( self::all() );
	}

	/**
	 * One network.
	 *
	 * @param string $id Network key.
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Is this one of the built-in networks?
	 *
	 * @param string $id Network key.
	 * @return bool
	 */
	public static function is_core( $id ) {
		$n = self::get( $id );
		return $n && ! empty( $n['core'] );
	}

	/**
	 * Display name.
	 *
	 * @param string $id Network key.
	 * @return string
	 */
	public static function label( $id ) {
		$n = self::get( $id );
		return $n ? (string) $n['label'] : ucfirst( (string) $id );
	}

	/**
	 * Two-letter code for the posts list.
	 *
	 * @param string $id Network key.
	 * @return string
	 */
	public static function short( $id ) {
		$n = self::get( $id );
		return $n ? (string) $n['short'] : strtoupper( substr( (string) $id, 0, 2 ) );
	}

	/**
	 * Label of the text field in the post box.
	 *
	 * @param string $id Network key.
	 * @return string
	 */
	public static function text_label( $id ) {
		$n = self::get( $id );
		if ( $n && '' !== $n['text_label'] ) {
			return (string) $n['text_label'];
		}
		/* translators: %s: network name */
		return sprintf( __( '%s text', 'assurio-social-publisher' ), self::label( $id ) );
	}

	/**
	 * Character limit (0 = none).
	 *
	 * @param string $id Network key.
	 * @return int
	 */
	public static function limit( $id ) {
		$n = self::get( $id );
		return $n ? (int) $n['limit'] : 0;
	}

	/**
	 * Destinations offered by the add-on networks.
	 *
	 * @return array
	 */
	public static function extra_destinations() {
		$out = array();
		foreach ( self::all() as $n ) {
			if ( $n['core'] || ! is_callable( $n['destinations'] ) ) {
				continue;
			}
			$list = call_user_func( $n['destinations'] );
			if ( is_array( $list ) ) {
				$out = array_merge( $out, $list );
			}
		}
		return $out;
	}
}
