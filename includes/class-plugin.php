<?php
/**
 * Main plugin wiring.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Boots every component and owns the shared option helpers.
 */
final class Plugin {

	const OPTION_SETTINGS    = 'assurio_sp_settings';
	const OPTION_CONNECTIONS = 'assurio_sp_connections';
	const OPTION_HEALTH      = 'assurio_sp_health';
	const OPTION_FIRST_SHARE = 'assurio_sp_first_share';

	const CRON_JOB      = 'assurio_sp_run_job';
	const CRON_DISPATCH = 'assurio_sp_dispatch';
	const CRON_HEALTH   = 'assurio_sp_health_check';

	/**
	 * Singleton.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook everything up.
	 */
	public function boot() {
		( new Settings() )->register();
		( new OAuth() )->register();
		( new Metabox() )->register();
		( new Publisher() )->register();
		( new Admin_Columns() )->register();
		( new Health() )->register();

		add_action(
			'assurio_sp_shared',
			static function () {
				if ( ! get_option( self::OPTION_FIRST_SHARE ) ) {
					update_option( self::OPTION_FIRST_SHARE, time(), false );
				}
			}
		);

		add_filter( 'plugin_action_links_' . plugin_basename( ASSURIO_SP_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( Settings::url() ), esc_html__( 'Settings', 'assurio-social-publisher' ) )
		);
		return $links;
	}

	/**
	 * Activation: schedule the daily token check and create the image folder.
	 */
	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON_HEALTH ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HEALTH );
		}
		Image::ensure_dir();
		if ( false === get_option( self::OPTION_SETTINGS ) ) {
			add_option( self::OPTION_SETTINGS, self::default_settings(), '', false );
		}
	}

	/**
	 * Deactivation: remove recurring cron. Queued one-off jobs stay so nothing is lost on re-activation.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HEALTH );
	}

	/**
	 * Defaults for the settings option.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'app_id'              => '',
			'app_secret'          => '',
			'config_id'           => '',
			'app_name'            => '',
			'app_checked'         => 0,
			'app_error'           => '',
			'graph_version'       => 'v24.0',
			'post_types'          => array( 'post' ),
			'test_mode'           => 0,
			'utm_enabled'         => 1,
			'utm_campaign'        => 'social-publisher',
			'refresh_og'          => 1,
			'hashtag_limit'       => 5,
			'excerpt_words'       => 35,
			'ignored_terms'       => array(),
			'templates'           => array(),
			'defaults'            => array(),
			'delete_on_uninstall' => 0,
		);
	}

	/**
	 * Read settings merged with defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( self::OPTION_SETTINGS, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::default_settings(), $saved );
	}

	/**
	 * Single setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $fallback Value when the key is unknown.
	 * @return mixed
	 */
	public static function setting( $key, $fallback = null ) {
		$all = self::settings();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Is test mode on? Constant ASSURIO_SP_TEST_MODE overrides the setting (handy on local/staging).
	 *
	 * @return bool
	 */
	public static function is_test_mode() {
		if ( defined( 'ASSURIO_SP_TEST_MODE' ) ) {
			return (bool) ASSURIO_SP_TEST_MODE;
		}
		return (bool) self::setting( 'test_mode', 0 );
	}

	/**
	 * Post types the metabox appears on.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = (array) self::setting( 'post_types', array( 'post' ) );
		/**
		 * Filter the post types that can be shared.
		 *
		 * @param string[] $types Post type names.
		 */
		return (array) apply_filters( 'assurio_sp_post_types', array_values( array_filter( $types, 'post_type_exists' ) ) );
	}

	/**
	 * Capability needed to configure the plugin (Meta app keys, connection, templates).
	 * Default: administrators. A site can hand this to another role with the filter.
	 *
	 * @return string
	 */
	public static function manage_capability() {
		return (string) apply_filters( 'assurio_sp_manage_capability', 'manage_options' );
	}

	/**
	 * Capability needed to share a post.
	 *
	 * @return string
	 */
	public static function share_capability() {
		return (string) apply_filters( 'assurio_sp_share_capability', 'publish_posts' );
	}

	/**
	 * Is the site reachable from the internet? Instagram must download the image from a public URL.
	 *
	 * @return bool
	 */
	public static function site_is_public() {
		/**
		 * Override the public-site detection (for example behind a tunnel or in tests).
		 *
		 * @param bool|null $public Null = detect.
		 */
		$forced = apply_filters( 'assurio_sp_site_is_public', null );
		if ( null !== $forced ) {
			return (bool) $forced;
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $host ) {
			return false;
		}
		$host = strtolower( $host );
		if ( 'localhost' === $host || preg_match( '/\.(local|test|localhost|invalid|example|lan|internal)$/', $host ) ) {
			return false;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return true;
	}
}
