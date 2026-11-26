<?php
/**
 * Daily token check and admin warning.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Health checks.
 */
final class Health {

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( Plugin::CRON_HEALTH, array( __CLASS__, 'run' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_init', array( $this, 'ensure_cron' ) );
	}

	/**
	 * Re-create the daily event if it went missing (e.g. after a migration).
	 */
	public function ensure_cron() {
		if ( ! wp_next_scheduled( Plugin::CRON_HEALTH ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Plugin::CRON_HEALTH );
		}
	}

	/**
	 * Check every page token.
	 */
	public static function run() {
		$conn = Connections::raw();
		if ( empty( $conn['pages'] ) ) {
			delete_option( Plugin::OPTION_HEALTH );
			return;
		}

		$client = new Meta_Client();
		$result = array(
			'checked' => time(),
			'pages'   => array(),
		);

		foreach ( $conn['pages'] as $page ) {
			$token = Crypto::decrypt( $page['token'] );
			if ( '' === $token ) {
				$result['pages'][ $page['id'] ] = array(
					'valid' => false,
					'error' => __( 'Token cannot be decrypted (salts in wp-config.php changed?). Reconnect.', 'assurio-social-publisher' ),
				);
				continue;
			}

			if ( Plugin::is_test_mode() && ! $client->has_app() ) {
				$result['pages'][ $page['id'] ] = array(
					'valid' => true,
					'error' => '',
				);
				continue;
			}

			if ( $client->has_app() && 'connect' !== $conn['method'] ) {
				$data = $client->debug_token( $token );
				if ( is_wp_error( $data ) ) {
					$result['pages'][ $page['id'] ] = array(
						'valid' => false,
						'error' => $data->get_error_message(),
					);
					continue;
				}
				$missing = array();
				$scopes  = isset( $data['scopes'] ) ? (array) $data['scopes'] : array();
				foreach ( array( 'pages_manage_posts' ) as $needed ) {
					if ( $scopes && ! in_array( $needed, $scopes, true ) ) {
						$missing[] = $needed;
					}
				}
				if ( '' !== $page['ig_id'] && $scopes && ! in_array( 'instagram_content_publish', $scopes, true ) ) {
					$missing[] = 'instagram_content_publish';
				}
				$valid = ! empty( $data['is_valid'] ) && ! $missing;
				$error = '';
				if ( empty( $data['is_valid'] ) ) {
					$error = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : __( 'invalid', 'assurio-social-publisher' );
				} elseif ( $missing ) {
					/* translators: %s: permission names */
					$error = sprintf( __( 'missing permission: %s', 'assurio-social-publisher' ), implode( ', ', $missing ) );
				}
				$result['pages'][ $page['id'] ] = array(
					'valid'   => $valid,
					'error'   => $error,
					'expires' => isset( $data['expires_at'] ) ? (int) $data['expires_at'] : 0,
				);
			} else {
				$me                             = $client->request( 'GET', 'me', array( 'fields' => 'id' ), $token );
				$result['pages'][ $page['id'] ] = array(
					'valid' => ! is_wp_error( $me ),
					'error' => is_wp_error( $me ) ? $me->get_error_message() : '',
				);
			}
		}

		update_option( Plugin::OPTION_HEALTH, $result, false );

		foreach ( $result['pages'] as $id => $h ) {
			if ( empty( $h['valid'] ) ) {
				/* translators: 1: page id, 2: error */
				Logger::add( 'error', sprintf( __( 'Connection problem with Page %1$s: %2$s', 'assurio-social-publisher' ), $id, $h['error'] ) );
			}
		}
	}

	/**
	 * Problems reported by add-on networks, as short lines.
	 *
	 * @return string[]
	 */
	public static function network_problems() {
		/**
		 * Add a line per problem (for example "LinkedIn needs to be reconnected.").
		 *
		 * @param string[] $problems Lines.
		 */
		return array_filter( (array) apply_filters( 'assurio_sp_health_problems', array() ), 'is_string' );
	}

	/**
	 * Warn administrators when a connection is broken.
	 */
	public function notice() {
		if ( ! current_user_can( Plugin::manage_capability() ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && 'settings_page_' . Settings::SLUG === $screen->id ) {
			return;
		}
		foreach ( self::network_problems() as $line ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
				esc_html__( 'Social Publisher:', 'assurio-social-publisher' ),
				esc_html( $line ),
				esc_url( Settings::url( 'connection' ) ),
				esc_html__( 'Reconnect', 'assurio-social-publisher' )
			);
		}

		$health = get_option( Plugin::OPTION_HEALTH, array() );
		if ( empty( $health['pages'] ) ) {
			return;
		}
		$bad = array_filter(
			$health['pages'],
			static function ( $h ) {
				return empty( $h['valid'] );
			}
		);
		if ( ! $bad ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Social Publisher:', 'assurio-social-publisher' ),
			esc_html__( 'the connection with Facebook/Instagram no longer works, posts cannot be shared.', 'assurio-social-publisher' ),
			esc_url( Settings::url( 'connection' ) ),
			esc_html__( 'Reconnect', 'assurio-social-publisher' )
		);
	}
}
