<?php
/**
 * Thin client for the Meta Graph API (Facebook Pages + Instagram Content Publishing).
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Graph API calls. Every method returns array|WP_Error.
 */
final class Meta_Client {

	const GRAPH_HOST = 'https://graph.facebook.com';

	/**
	 * Graph error codes that are worth retrying later.
	 * 1/2 = unknown/service, 4/17/32/613 = rate limits, 341 = app limit, 9004/9007 = media not ready.
	 *
	 * @var int[]
	 */
	const TRANSIENT_CODES = array( 1, 2, 4, 17, 32, 341, 613, 9004, 9007, 2207001, 2207003, 2207020 );

	/**
	 * API version, for example v24.0.
	 *
	 * @var string
	 */
	private $version;

	/**
	 * App id.
	 *
	 * @var string
	 */
	private $app_id;

	/**
	 * App secret (plain).
	 *
	 * @var string
	 */
	private $app_secret;

	/**
	 * Constructor reads the settings.
	 */
	public function __construct() {
		$version = (string) Plugin::setting( 'graph_version', 'v24.0' );
		if ( ! preg_match( '/^v\d+\.\d+$/', $version ) ) {
			$version = 'v24.0';
		}
		$this->version    = $version;
		$this->app_id     = (string) Plugin::setting( 'app_id', '' );
		$this->app_secret = Crypto::decrypt( (string) Plugin::setting( 'app_secret', '' ) );
	}

	/**
	 * Has an app been configured?
	 *
	 * @return bool
	 */
	public function has_app() {
		return '' !== $this->app_id && '' !== $this->app_secret;
	}

	/**
	 * App id.
	 *
	 * @return string
	 */
	public function app_id() {
		return $this->app_id;
	}

	/**
	 * Version.
	 *
	 * @return string
	 */
	public function version() {
		return $this->version;
	}

	/**
	 * Generic request.
	 *
	 * @param string $method GET|POST|DELETE.
	 * @param string $path   Path without version, e.g. "me/accounts".
	 * @param array  $params Query/body params.
	 * @param string $token  Access token ('' for none).
	 * @return array|WP_Error
	 */
	public function request( $method, $path, array $params = array(), $token = '' ) {
		$url = self::GRAPH_HOST . '/' . $this->version . '/' . ltrim( $path, '/' );

		if ( '' !== $token ) {
			$params['access_token'] = $token;
			if ( '' !== $this->app_secret && false === strpos( $token, '|' ) && ! Connections::uses_central_app() ) {
				// appsecret_proof: proves the call comes from a server that knows the secret.
				$params['appsecret_proof'] = hash_hmac( 'sha256', $token, $this->app_secret );
			}
		}

		$args = array(
			'method'  => strtoupper( $method ),
			'timeout' => 30,
			'headers' => array( 'Accept' => 'application/json' ),
		);

		if ( 'GET' === $args['method'] ) {
			$url = add_query_arg( array_map( 'rawurlencode', $params ), $url );
		} else {
			$args['body'] = $params;
		}

		/**
		 * Short-circuit for tests: return an array or WP_Error to skip the HTTP call.
		 *
		 * @param null|array|WP_Error $pre    Pre-empted response.
		 * @param string              $method Method.
		 * @param string              $path   Path.
		 * @param array               $params Params without the token.
		 */
		$pre = apply_filters(
			'assurio_sp_pre_graph_request',
			null,
			$args['method'],
			$path,
			array_diff_key(
				$params,
				array(
					'access_token'    => 1,
					'appsecret_proof' => 1,
				)
			)
		);
		if ( null !== $pre ) {
			return $pre;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'assurio_sp_http', $response->get_error_message(), array( 'transient' => true ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			return new WP_Error(
				'assurio_sp_bad_response',
				/* translators: %d: HTTP status code */
				sprintf( __( 'Unexpected answer from Meta (HTTP %d).', 'assurio-social-publisher' ), $code ),
				array( 'transient' => $code >= 500 )
			);
		}

		if ( isset( $body['error'] ) ) {
			return self::to_error( $body['error'], $code );
		}

		if ( $code >= 400 ) {
			return new WP_Error(
				'assurio_sp_http_' . $code,
				/* translators: %d: HTTP status code */
				sprintf( __( 'Meta answered with HTTP %d.', 'assurio-social-publisher' ), $code ),
				array( 'transient' => $code >= 500 )
			);
		}

		return $body;
	}

	/**
	 * Convert a Graph error object into a WP_Error with a readable message.
	 *
	 * @param array $error Graph error.
	 * @param int   $http  HTTP code.
	 * @return WP_Error
	 */
	public static function to_error( array $error, $http = 0 ) {
		$code    = isset( $error['code'] ) ? (int) $error['code'] : 0;
		$subcode = isset( $error['error_subcode'] ) ? (int) $error['error_subcode'] : 0;
		$message = isset( $error['error_user_msg'] ) && '' !== $error['error_user_msg'] ? $error['error_user_msg'] : ( isset( $error['message'] ) ? $error['message'] : __( 'Unknown Meta error.', 'assurio-social-publisher' ) );

		$hint = '';
		if ( 190 === $code ) {
			$hint = __( 'The access token is no longer valid. Reconnect the account in the plugin settings.', 'assurio-social-publisher' );
		} elseif ( in_array( $code, array( 10, 200, 299 ), true ) || ( $code >= 200 && $code < 300 ) ) {
			$hint = __( 'A permission is missing. Reconnect and accept all requested permissions, and check that you have a role on the Page.', 'assurio-social-publisher' );
		} elseif ( 368 === $code ) {
			$hint = __( 'Meta temporarily blocked this action (spam protection). Try again later.', 'assurio-social-publisher' );
		} elseif ( 36003 === $code || 2207009 === $subcode ) {
			$hint = __( 'Instagram does not accept the aspect ratio of this image.', 'assurio-social-publisher' );
		} elseif ( 9004 === $code || 2207052 === $subcode ) {
			$hint = __( 'Instagram could not download the image. The site must be publicly reachable.', 'assurio-social-publisher' );
		}

		$text = trim( $message . ( '' !== $hint ? ' ' . $hint : '' ) );
		$text = sprintf( '[%d%s] %s', $code, $subcode ? '/' . $subcode : '', $text );

		return new WP_Error(
			'assurio_sp_graph_' . $code,
			$text,
			array(
				'graph_code' => $code,
				'subcode'    => $subcode,
				'http'       => (int) $http,
				'fbtrace'    => isset( $error['fbtrace_id'] ) ? (string) $error['fbtrace_id'] : '',
				'raw'        => sprintf( '[%d] %s', $code, $message ),
				'transient'  => in_array( $code, self::TRANSIENT_CODES, true ) || in_array( $subcode, self::TRANSIENT_CODES, true ) || ! empty( $error['is_transient'] ),
			)
		);
	}

	/**
	 * Is this error worth a retry?
	 *
	 * @param WP_Error $error Error.
	 * @return bool
	 */
	public static function is_transient( WP_Error $error ) {
		$data = $error->get_error_data();
		return is_array( $data ) && ! empty( $data['transient'] );
	}

	/* ------------------------------------------------------------------ OAuth */

	/**
	 * Login dialog URL.
	 *
	 * @param string $redirect_uri Redirect URI.
	 * @param string $state        CSRF state.
	 * @return string
	 */
	public function login_url( $redirect_uri, $state ) {
		$args      = array(
			'client_id'     => $this->app_id,
			'redirect_uri'  => $redirect_uri,
			'state'         => $state,
			'response_type' => 'code',
		);
		$config_id = (string) Plugin::setting( 'config_id', '' );
		if ( '' !== $config_id ) {
			// Facebook Login for Business: the permissions live in the configuration.
			$args['config_id'] = $config_id;
		} else {
			$args['scope'] = implode( ',', self::scopes() );
		}
		return add_query_arg( array_map( 'rawurlencode', $args ), 'https://www.facebook.com/' . $this->version . '/dialog/oauth' );
	}

	/**
	 * Permissions the plugin asks for.
	 *
	 * @return string[]
	 */
	public static function scopes() {
		return (array) apply_filters(
			'assurio_sp_scopes',
			array(
				'pages_show_list',
				'pages_read_engagement',
				'pages_manage_posts',
				'business_management',
				'instagram_basic',
				'instagram_content_publish',
			)
		);
	}

	/**
	 * Exchange the OAuth code for a (short lived) user token.
	 *
	 * @param string $code         Code.
	 * @param string $redirect_uri Same redirect URI as in the dialog.
	 * @return array|WP_Error
	 */
	public function exchange_code( $code, $redirect_uri ) {
		return $this->request(
			'GET',
			'oauth/access_token',
			array(
				'client_id'     => $this->app_id,
				'client_secret' => $this->app_secret,
				'redirect_uri'  => $redirect_uri,
				'code'          => $code,
			)
		);
	}

	/**
	 * Exchange a short lived user token for a long lived one (about 60 days).
	 * Page tokens requested with a long lived user token do not expire.
	 *
	 * @param string $token Short lived token.
	 * @return array|WP_Error
	 */
	public function long_lived_token( $token ) {
		return $this->request(
			'GET',
			'oauth/access_token',
			array(
				'grant_type'        => 'fb_exchange_token',
				'client_id'         => $this->app_id,
				'client_secret'     => $this->app_secret,
				'fb_exchange_token' => $token,
			)
		);
	}

	/**
	 * Pages the user manages, with their page token and linked Instagram account.
	 *
	 * @param string $user_token User token.
	 * @return array|WP_Error List of pages.
	 */
	public function user_pages( $user_token ) {
		$pages  = array();
		$params = array(
			'fields' => 'id,name,access_token,tasks,picture{url},instagram_business_account{id,username,profile_picture_url}',
			'limit'  => 100,
		);
		$path   = 'me/accounts';
		$guard  = 0;
		do {
			$res = $this->request( 'GET', $path, $params, $user_token );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			foreach ( isset( $res['data'] ) ? (array) $res['data'] : array() as $page ) {
				$pages[] = $page;
			}
			$after = isset( $res['paging']['cursors']['after'] ) && isset( $res['paging']['next'] ) ? $res['paging']['cursors']['after'] : '';
			if ( '' === $after ) {
				break;
			}
			$params['after'] = $after;
			++$guard;
		} while ( $guard < 10 );

		return $pages;
	}

	/**
	 * Check App ID + App Secret: read the app with an app token (App ID|App Secret).
	 *
	 * @return array|WP_Error {id, name}
	 */
	public function app_info() {
		if ( ! $this->has_app() ) {
			return new WP_Error( 'assurio_sp_no_app', __( 'App ID and App Secret are required for this check.', 'assurio-social-publisher' ) );
		}
		return $this->request( 'GET', rawurlencode( $this->app_id ), array( 'fields' => 'id,name' ), $this->app_id . '|' . $this->app_secret );
	}

	/**
	 * Debug a token with the app token. Needs app id + secret.
	 *
	 * @param string $token Token to inspect.
	 * @return array|WP_Error The "data" part.
	 */
	public function debug_token( $token ) {
		if ( ! $this->has_app() ) {
			return new WP_Error( 'assurio_sp_no_app', __( 'App ID and App Secret are required for this check.', 'assurio-social-publisher' ) );
		}
		$res = $this->request(
			'GET',
			'debug_token',
			array( 'input_token' => $token ),
			$this->app_id . '|' . $this->app_secret
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return isset( $res['data'] ) ? (array) $res['data'] : array();
	}

	/**
	 * Ask Facebook to (re)read the Open Graph tags of a URL so the link preview is current.
	 * Best effort: errors are ignored by the caller.
	 *
	 * @param string $url URL.
	 * @return array|WP_Error
	 */
	public function scrape( $url ) {
		if ( ! $this->has_app() ) {
			return new WP_Error( 'assurio_sp_no_app', 'no app' );
		}
		return $this->request(
			'POST',
			'',
			array(
				'id'     => $url,
				'scrape' => 'true',
			),
			$this->app_id . '|' . $this->app_secret
		);
	}

	/* ------------------------------------------------------------------ Publishing */

	/**
	 * Link post on a Facebook Page.
	 *
	 * @param string $page_id    Page id.
	 * @param string $page_token Page token.
	 * @param string $message    Text.
	 * @param string $link       Link.
	 * @return array|WP_Error {id}
	 */
	public function facebook_link_post( $page_id, $page_token, $message, $link ) {
		$params = array( 'message' => $message );
		if ( '' !== $link ) {
			$params['link'] = $link;
		}
		return $this->request( 'POST', rawurlencode( $page_id ) . '/feed', $params, $page_token );
	}

	/**
	 * Step 1 of an Instagram post: create a media container.
	 *
	 * @param string $ig_user_id IG user id.
	 * @param string $token      Page token of the linked page.
	 * @param string $image_url  Public JPEG URL.
	 * @param string $caption    Caption.
	 * @return array|WP_Error {id}
	 */
	public function instagram_create_container( $ig_user_id, $token, $image_url, $caption ) {
		return $this->request(
			'POST',
			rawurlencode( $ig_user_id ) . '/media',
			array(
				'image_url' => $image_url,
				'caption'   => $caption,
			),
			$token
		);
	}

	/**
	 * Container status: FINISHED, IN_PROGRESS, ERROR, EXPIRED, PUBLISHED.
	 *
	 * @param string $container_id Container id.
	 * @param string $token        Token.
	 * @return array|WP_Error
	 */
	public function instagram_container_status( $container_id, $token ) {
		return $this->request( 'GET', rawurlencode( $container_id ), array( 'fields' => 'status_code,status' ), $token );
	}

	/**
	 * Step 2: publish the container.
	 *
	 * @param string $ig_user_id   IG user id.
	 * @param string $token        Token.
	 * @param string $container_id Container id.
	 * @return array|WP_Error {id}
	 */
	public function instagram_publish( $ig_user_id, $token, $container_id ) {
		return $this->request( 'POST', rawurlencode( $ig_user_id ) . '/media_publish', array( 'creation_id' => $container_id ), $token );
	}

	/**
	 * Permalink of a published IG media object.
	 *
	 * @param string $media_id Media id.
	 * @param string $token    Token.
	 * @return string
	 */
	public function instagram_permalink( $media_id, $token ) {
		$res = $this->request( 'GET', rawurlencode( $media_id ), array( 'fields' => 'permalink' ), $token );
		return ( ! is_wp_error( $res ) && ! empty( $res['permalink'] ) ) ? (string) $res['permalink'] : '';
	}
}
