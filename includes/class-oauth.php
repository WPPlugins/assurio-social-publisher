<?php
/**
 * Facebook Login flow and manual token connection.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * OAuth handlers.
 */
final class OAuth {

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'admin_post_assurio_sp_oauth_start', array( $this, 'start' ) );
		add_action( 'admin_post_assurio_sp_oauth', array( $this, 'callback' ) );
		add_action( 'admin_post_assurio_sp_manual_token', array( $this, 'manual_token' ) );
	}

	/* ------------------------------------------------------------------ Helpers for add-on networks */

	/**
	 * Redirect URI for a network.
	 *
	 * @param string $network Network key.
	 * @return string
	 */
	public static function network_redirect_uri( $network ) {
		return admin_url( 'admin-post.php?action=assurio_sp_' . $network . '_oauth' );
	}

	/**
	 * Start URL (local handler that sets the state).
	 *
	 * @param string $network Network key.
	 * @return string
	 */
	public static function network_start_url( $network ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=assurio_sp_' . $network . '_start' ), 'assurio_sp_' . $network . '_start' );
	}

	/**
	 * Checks shared by the start handlers; returns a fresh state.
	 *
	 * @param string $network Network key.
	 * @return string
	 */
	public static function begin( $network ) {
		if ( ! current_user_can( Plugin::manage_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'assurio-social-publisher' ), 403 );
		}
		check_admin_referer( 'assurio_sp_' . $network . '_start' );
		$state = wp_generate_password( 32, false );
		set_transient( 'assurio_sp_state_' . $network . '_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );
		return $state;
	}

	/**
	 * Checks shared by the callbacks; returns the code (or redirects back with an error).
	 *
	 * @param string $network Network key.
	 * @return string
	 */
	public static function arrive( $network ) {
		if ( ! current_user_can( Plugin::manage_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'assurio-social-publisher' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the OAuth "state" is the CSRF check here.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : ( isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '' );
		// phpcs:enable
		$key      = 'assurio_sp_state_' . $network . '_' . get_current_user_id();
		$expected = get_transient( $key );
		delete_transient( $key );
		if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
			self::back( 'state' );
		}
		if ( '' !== $error || '' === $code ) {
			self::back( 'error', '' !== $error ? $error : __( 'No code was returned.', 'assurio-social-publisher' ) );
		}
		// Some networks (Threads) append "#_" to the code.
		return preg_replace( '/#_$/', '', $code );
	}

	/**
	 * Redirect URI registered in the Meta app.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=assurio_sp_oauth' );
	}

	/**
	 * URL of the button: a local handler that creates the state and redirects to Facebook.
	 *
	 * @return string
	 */
	public static function start_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=assurio_sp_oauth_start' ), 'assurio_sp_oauth_start' );
	}

	/**
	 * Go to the Facebook login dialog.
	 */
	public function start() {
		if ( ! current_user_can( Plugin::manage_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'assurio-social-publisher' ), 403 );
		}
		check_admin_referer( 'assurio_sp_oauth_start' );

		$client = new Meta_Client();
		if ( ! $client->has_app() ) {
			wp_safe_redirect( Settings::url( 'connection', array( 'sp_msg' => 'no_app' ) ) );
			exit;
		}
		$state = wp_generate_password( 32, false );
		set_transient( 'assurio_sp_state_' . get_current_user_id(), $state, 15 * MINUTE_IN_SECONDS );

		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external Facebook URL on purpose.
		wp_redirect( $client->login_url( self::redirect_uri(), $state ) );
		exit;
	}

	/**
	 * Facebook redirects back here.
	 */
	public function callback() {
		if ( ! current_user_can( Plugin::manage_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'assurio-social-publisher' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the OAuth "state" is the CSRF check here.
		$state    = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code     = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$fb_error = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';
		// phpcs:enable

		$expected = get_transient( 'assurio_sp_state_' . get_current_user_id() );
		delete_transient( 'assurio_sp_state_' . get_current_user_id() );

		if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
			self::back( 'state' );
		}
		if ( '' !== $fb_error || '' === $code ) {
			self::back( 'error', '' !== $fb_error ? $fb_error : __( 'Facebook returned no code.', 'assurio-social-publisher' ) );
		}

		$client = new Meta_Client();
		$short  = $client->exchange_code( $code, self::redirect_uri() );
		if ( is_wp_error( $short ) || empty( $short['access_token'] ) ) {
			self::back( 'error', is_wp_error( $short ) ? $short->get_error_message() : '' );
		}

		$this->connect_with_user_token( $client, (string) $short['access_token'], 'oauth' );
	}

	/**
	 * Manual token form.
	 */
	public function manual_token() {
		if ( ! current_user_can( Plugin::manage_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'assurio-social-publisher' ), 403 );
		}
		check_admin_referer( 'assurio_sp_manual_token' );

		$token = isset( $_POST['token'] ) ? preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) : '';
		if ( '' === $token ) {
			self::back( 'error', __( 'No token pasted.', 'assurio-social-publisher' ) );
		}

		$client = new Meta_Client();

		// Is it a Page token? Then "me" is the Page itself.
		$me = $client->request( 'GET', 'me', array( 'fields' => 'id,name,instagram_business_account{id,username,profile_picture_url},picture{url}' ), $token );
		if ( ! is_wp_error( $me ) && isset( $me['instagram_business_account'] ) ) {
			$me['access_token'] = $token;
			$count              = Connections::store( array( $me ), (string) $me['name'], '', 0, 'manual' );
			Logger::add( 'info', __( 'Connected with a pasted Page token.', 'assurio-social-publisher' ) );
			Health::run();
			self::back( $count ? 'connected' : 'no_pages' );
		}

		$this->connect_with_user_token( $client, $token, 'manual' );
	}

	/**
	 * With a user token: make it long lived and fetch the pages.
	 *
	 * @param Meta_Client $client Client.
	 * @param string      $token  User token.
	 * @param string      $method oauth|manual.
	 */
	private function connect_with_user_token( Meta_Client $client, $token, $method ) {
		$expires = 0;
		if ( $client->has_app() ) {
			$long = $client->long_lived_token( $token );
			if ( ! is_wp_error( $long ) && ! empty( $long['access_token'] ) ) {
				$token   = (string) $long['access_token'];
				$expires = ! empty( $long['expires_in'] ) ? time() + (int) $long['expires_in'] : 0;
			}
		}

		$me = $client->request( 'GET', 'me', array( 'fields' => 'id,name' ), $token );
		if ( is_wp_error( $me ) ) {
			self::back( 'error', $me->get_error_message() );
		}

		$pages = $client->user_pages( $token );
		if ( is_wp_error( $pages ) ) {
			// Maybe it was a Page token without Instagram: treat "me" as the page.
			$page = $client->request( 'GET', 'me', array( 'fields' => 'id,name,picture{url}' ), $token );
			if ( ! is_wp_error( $page ) && ! empty( $page['id'] ) ) {
				$page['access_token'] = $token;
				$count                = Connections::store( array( $page ), (string) $page['name'], '', 0, $method );
				Health::run();
				self::back( $count ? 'connected' : 'no_pages' );
			}
			self::back( 'error', $pages->get_error_message() );
		}

		$count = Connections::store( $pages, isset( $me['name'] ) ? (string) $me['name'] : '', $token, $expires, $method );
		/* translators: %d: number of pages */
		Logger::add( 'info', sprintf( __( 'Connected: %d Facebook Page(s) found.', 'assurio-social-publisher' ), $count ) );
		Health::run();
		self::back( $count ? 'connected' : 'no_pages' );
	}

	/**
	 * Redirect back to the settings with a message.
	 *
	 * @param string $msg    Message code.
	 * @param string $detail Detail.
	 */
	public static function back( $msg, $detail = '' ) {
		$args = array( 'sp_msg' => $msg );
		if ( '' !== $detail ) {
			$args['sp_detail'] = rawurlencode( wp_html_excerpt( $detail, 300 ) );
		}
		wp_safe_redirect( Settings::url( 'connection', $args ) );
		exit;
	}
}
