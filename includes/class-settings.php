<?php
/**
 * Settings page: Meta app, connection, defaults, templates, log and help.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Settings screen (Settings > Social Publisher).
 */
final class Settings {

	const SLUG = 'assurio-social-publisher';

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_assurio_sp_save_settings', array( $this, 'handle_save' ) );
		add_action( 'admin_post_assurio_sp_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_assurio_sp_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( 'admin_post_assurio_sp_check_now', array( $this, 'handle_check_now' ) );
	}

	/**
	 * Settings page URL.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra query args.
	 * @return string
	 */
	public static function url( $tab = '', array $args = array() ) {
		$base = array( 'page' => self::SLUG );
		if ( '' !== $tab ) {
			$base['tab'] = $tab;
		}
		return add_query_arg( array_merge( $base, $args ), admin_url( 'options-general.php' ) );
	}

	/**
	 * Menu entry.
	 */
	public function menu() {
		add_options_page(
			__( 'Social Publisher', 'assurio-social-publisher' ),
			__( 'Social Publisher', 'assurio-social-publisher' ),
			Plugin::manage_capability(),
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Tabs.
	 *
	 * @return array
	 */
	private static function tabs() {
		return array(
			'connection' => __( 'Connection', 'assurio-social-publisher' ),
			'settings'   => __( 'Settings', 'assurio-social-publisher' ),
			'templates'  => __( 'Texts', 'assurio-social-publisher' ),
			'log'        => __( 'Log', 'assurio-social-publisher' ),
			'help'       => __( 'Help', 'assurio-social-publisher' ),
		);
	}

	/**
	 * Render the page.
	 */
	public function render() {
		if ( ! current_user_can( Plugin::manage_capability() ) ) {
			return;
		}
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'connection';

		echo '<div class="wrap assurio-sp-settings">';
		echo '<h1>' . esc_html__( 'Social Publisher', 'assurio-social-publisher' ) . '</h1>';

		self::notices();

		if ( Plugin::is_test_mode() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Test mode is on: nothing is sent to the social networks. Shares are only written to the log.', 'assurio-social-publisher' ) . ( defined( 'ASSURIO_SP_TEST_MODE' ) ? ' ' . esc_html__( '(forced by the ASSURIO_SP_TEST_MODE constant in wp-config.php)', 'assurio-social-publisher' ) : '' ) . '</p></div>';
		}

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::url( $key ) ), $key === $tab ? 'nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav><div class="assurio-sp-settings__body">';

		switch ( $tab ) {
			case 'settings':
				$this->tab_settings();
				break;
			case 'templates':
				$this->tab_templates();
				break;
			case 'log':
				$this->tab_log();
				break;
			case 'help':
				$this->tab_help();
				break;
			default:
				$this->tab_connection();
		}

		echo '</div></div>';
	}

	/**
	 * Messages after a redirect.
	 */
	private static function notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['sp_msg'] ) ) {
			return;
		}
		$code   = sanitize_key( wp_unslash( $_GET['sp_msg'] ) );
		$detail = isset( $_GET['sp_detail'] ) ? sanitize_text_field( wp_unslash( $_GET['sp_detail'] ) ) : '';
		// phpcs:enable
		$messages = array(
			'saved'        => array( 'success', __( 'Settings saved.', 'assurio-social-publisher' ) ),
			'connected'    => array( 'success', __( 'Connected. The pages below can now be used.', 'assurio-social-publisher' ) ),
			'disconnected' => array( 'success', __( 'Facebook and Instagram disconnected. Their tokens have been removed from this site.', 'assurio-social-publisher' ) ),
			'cleared'      => array( 'success', __( 'Log cleared.', 'assurio-social-publisher' ) ),
			'checked'      => array( 'success', __( 'Connection checked.', 'assurio-social-publisher' ) ),
			'no_pages'     => array( 'error', __( 'Connected, but no Facebook Page was found where this user can publish. Check the Page roles and the permissions you accepted.', 'assurio-social-publisher' ) ),
			'error'        => array( 'error', __( 'That did not work:', 'assurio-social-publisher' ) ),
			'state'        => array( 'error', __( 'The login took too long or was not started from this site. Try again.', 'assurio-social-publisher' ) ),
			'no_app'       => array( 'error', __( 'Fill in the App ID and App Secret first.', 'assurio-social-publisher' ) ),
			'keys'         => array( 'error', __( 'Saved, but the keys are not correct yet. See the message below.', 'assurio-social-publisher' ) ),
		);
		/**
		 * Messages an add-on can show after a redirect with ?sp_msg=code.
		 *
		 * @param array $messages code => array( 'success'|'error'|'warning', text ).
		 */
		$messages = (array) apply_filters( 'assurio_sp_notices', $messages );
		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s %3$s</p></div>',
			esc_attr( $messages[ $code ][0] ),
			esc_html( $messages[ $code ][1] ),
			esc_html( $detail )
		);
	}

	/* ------------------------------------------------------------------ Tabs */

	/**
	 * Connection tab: app credentials, connect button, manual token, connected pages.
	 */
	private function tab_connection() {
		$settings = Plugin::settings();
		$client   = new Meta_Client();
		$conn     = Connections::raw();
		$secret   = Crypto::decrypt( $settings['app_secret'] );

		self::progress();

		/**
		 * Add-on content at the top of the Connection tab (for example a one-click connection).
		 */
		do_action( 'assurio_sp_connection_before' );

		echo '<h2>' . esc_html__( '1. Meta app', 'assurio-social-publisher' ) . '</h2>';
		echo '<p>' . esc_html__( 'The plugin talks to Facebook and Instagram through your own Meta app (developers.facebook.com). The Help tab explains how to create one in about fifteen minutes.', 'assurio-social-publisher' ) . '</p>';

		// Status of the keys.
		if ( '' !== $settings['app_id'] && '' !== $secret ) {
			if ( '' !== $settings['app_error'] ) {
				printf(
					'<div class="notice notice-error inline"><p><strong>%1$s</strong> %2$s</p></div>',
					esc_html__( 'The App ID or App Secret is not correct.', 'assurio-social-publisher' ),
					esc_html( $settings['app_error'] )
				);
			} elseif ( '' !== $settings['app_name'] ) {
				printf(
					'<div class="notice notice-success inline"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: 1: app name, 2: app id */
							__( 'Keys checked: Meta app "%1$s" (ID %2$s) found.', 'assurio-social-publisher' ),
							$settings['app_name'],
							$settings['app_id']
						)
					)
				);
			}
		}

		$apps_url  = 'https://developers.facebook.com/apps/';
		$basic_url = '' !== $settings['app_id'] ? 'https://developers.facebook.com/apps/' . rawurlencode( $settings['app_id'] ) . '/settings/basic/' : $apps_url;

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="assurio-sp-keys">';
		wp_nonce_field( 'assurio_sp_save_settings' );
		echo '<input type="hidden" name="action" value="assurio_sp_save_settings"><input type="hidden" name="section" value="app">';
		echo '<table class="form-table" role="presentation">';
		printf(
			'<tr><th scope="row"><label for="sp-app-id">%1$s</label></th><td><input id="sp-app-id" class="regular-text code" name="app_id" value="%2$s" autocomplete="off" inputmode="numeric" placeholder="123456789012345"><p class="description">%3$s <a href="%4$s" target="_blank" rel="noopener noreferrer">%5$s</a></p></td></tr>',
			esc_html__( 'App ID', 'assurio-social-publisher' ),
			esc_attr( $settings['app_id'] ),
			esc_html__( 'A number of about 15 digits. Find it at the top of the app dashboard, or under App settings > Basic.', 'assurio-social-publisher' ),
			esc_url( $apps_url ),
			esc_html__( 'Open my Meta apps', 'assurio-social-publisher' )
		);
		printf(
			'<tr><th scope="row"><label for="sp-app-secret">%1$s</label></th><td><input id="sp-app-secret" class="regular-text code" type="password" name="app_secret" value="" autocomplete="new-password" spellcheck="false" placeholder="%2$s"> <button type="button" class="button assurio-sp-toggle-secret" aria-controls="sp-app-secret">%3$s</button><p class="description">%4$s <a href="%5$s" target="_blank" rel="noopener noreferrer">%6$s</a><br>%7$s</p></td></tr>',
			esc_html__( 'App Secret', 'assurio-social-publisher' ),
			esc_attr( '' !== $secret ? Crypto::mask( $secret ) : '' ),
			esc_html__( 'Show', 'assurio-social-publisher' ),
			esc_html__( '32 characters (digits and letters a to f). App settings > Basic > App secret > Show, Meta asks for your Facebook password.', 'assurio-social-publisher' ),
			esc_url( $basic_url ),
			esc_html__( 'Open App settings > Basic', 'assurio-social-publisher' ),
			esc_html__( 'Stored encrypted. Leave empty to keep the current secret.', 'assurio-social-publisher' )
		);
		printf(
			'<tr><th scope="row"><label for="sp-config-id">%1$s</label></th><td><input id="sp-config-id" class="regular-text code" name="config_id" value="%2$s" autocomplete="off" inputmode="numeric"><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Configuration ID (optional)', 'assurio-social-publisher' ),
			esc_attr( $settings['config_id'] ),
			esc_html__( 'Only for apps that use "Facebook Login for Business". Leave empty for a classic Facebook Login.', 'assurio-social-publisher' )
		);
		printf(
			'<tr><th scope="row"><label for="sp-version">%1$s</label></th><td><input id="sp-version" class="small-text code" style="width:7em" name="graph_version" value="%2$s"><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Graph API version', 'assurio-social-publisher' ),
			esc_attr( $settings['graph_version'] ),
			esc_html__( 'Meta supports every version for about two years. Raise it when Meta announces the end of the current one.', 'assurio-social-publisher' )
		);
		echo '</table>';
		submit_button( __( 'Save and check the keys', 'assurio-social-publisher' ) );
		echo '</form>';

		// Values to paste into the Meta app.
		$privacy = get_privacy_policy_url();
		$copy    = array(
			array(
				__( 'Valid OAuth Redirect URI', 'assurio-social-publisher' ),
				OAuth::redirect_uri(),
				__( 'Facebook Login > Settings > Valid OAuth Redirect URIs (exactly this address).', 'assurio-social-publisher' ),
			),
			array(
				__( 'App domain', 'assurio-social-publisher' ),
				(string) wp_parse_url( home_url(), PHP_URL_HOST ),
				__( 'App settings > Basic > App domains.', 'assurio-social-publisher' ),
			),
			array(
				__( 'Site URL', 'assurio-social-publisher' ),
				trailingslashit( home_url() ),
				__( 'App settings > Basic > Add platform > Website > Site URL.', 'assurio-social-publisher' ),
			),
			array(
				__( 'Privacy policy URL', 'assurio-social-publisher' ),
				$privacy,
				'' !== $privacy ? __( 'App settings > Basic > Privacy policy URL (required by Meta).', 'assurio-social-publisher' ) : __( 'No published privacy policy page is set in Settings > Privacy. Fill in the address of your privacy policy in the Meta app yourself.', 'assurio-social-publisher' ),
			),
		);
		echo '<h3>' . esc_html__( 'Fill these in at Meta', 'assurio-social-publisher' ) . '</h3>';
		echo '<table class="widefat striped assurio-sp-copytable"><tbody>';
		foreach ( $copy as $row ) {
			printf(
				'<tr><th scope="row">%1$s</th><td>%2$s<p class="description">%3$s</p></td></tr>',
				esc_html( $row[0] ),
				'' !== $row[1] ? '<code class="assurio-sp-copy-source">' . esc_html( $row[1] ) . '</code> <button type="button" class="button button-small assurio-sp-copy">' . esc_html__( 'Copy', 'assurio-social-publisher' ) . '</button>' : '<em>-</em>',
				esc_html( $row[2] )
			);
		}
		echo '</tbody></table>';

		echo '<hr><h2>' . esc_html__( '2. Connect Facebook Pages and Instagram', 'assurio-social-publisher' ) . '</h2>';

		if ( ! $client->has_app() ) {
			echo '<p>' . esc_html__( 'Save the App ID and App Secret first.', 'assurio-social-publisher' ) . '</p>';
		} elseif ( '' !== $settings['app_error'] ) {
			echo '<p>' . esc_html__( 'Correct the App ID and App Secret first (see the message above).', 'assurio-social-publisher' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Log in with a Facebook user that is an admin or editor of the Page. Instagram accounts are found through the Facebook Page they are linked to (Instagram professional account required).', 'assurio-social-publisher' ) . '</p>';
			printf(
				'<p><a class="button button-primary" href="%1$s">%2$s</a></p>',
				esc_url( OAuth::start_url() ),
				Connections::is_meta_connected() ? esc_html__( 'Reconnect / refresh pages', 'assurio-social-publisher' ) : esc_html__( 'Connect with Facebook', 'assurio-social-publisher' )
			);
		}

		echo '<details class="assurio-sp-manual"><summary>' . esc_html__( 'Alternative: paste an access token', 'assurio-social-publisher' ) . '</summary>';
		echo '<p>' . esc_html__( 'Useful when the redirect cannot be set up (for example on a local site). Generate a User or Page access token with the Graph API Explorer, with the permissions listed in the Help tab. A user token is exchanged for a long lived one when the App Secret is known.', 'assurio-social-publisher' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assurio_sp_manual_token' );
		echo '<input type="hidden" name="action" value="assurio_sp_manual_token">';
		echo '<p><textarea name="token" class="large-text code" rows="3" autocomplete="off" spellcheck="false"></textarea></p>';
		submit_button( __( 'Use this token', 'assurio-social-publisher' ), 'secondary', 'submit', false );
		echo '</form></details>';

		if ( Connections::is_meta_connected() ) {
			echo '<hr><h2>' . esc_html__( '3. Connected accounts', 'assurio-social-publisher' ) . '</h2>';
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: Facebook user name, 2: date */
						Connections::uses_central_app() ? __( 'Connected by %1$s on %2$s, through the one-click connection.', 'assurio-social-publisher' ) : __( 'Connected by %1$s on %2$s.', 'assurio-social-publisher' ),
						'' !== $conn['user_name'] ? $conn['user_name'] : '?',
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $conn['connected_at'] )
					)
				)
			);

			$health = get_option( Plugin::OPTION_HEALTH, array() );
			echo '<table class="widefat striped assurio-sp-accounts"><thead><tr><th>' . esc_html__( 'Facebook Page', 'assurio-social-publisher' ) . '</th><th>' . esc_html__( 'Instagram', 'assurio-social-publisher' ) . '</th><th>' . esc_html__( 'Status', 'assurio-social-publisher' ) . '</th></tr></thead><tbody>';
			foreach ( $conn['pages'] as $page ) {
				$h = isset( $health['pages'][ $page['id'] ] ) ? $health['pages'][ $page['id'] ] : null;
				if ( null === $h ) {
					$state = '<span class="assurio-sp-dot"></span>' . esc_html__( 'not checked yet', 'assurio-social-publisher' );
				} elseif ( ! empty( $h['valid'] ) ) {
					$state = '<span class="assurio-sp-dot assurio-sp-dot--ok"></span>' . esc_html__( 'OK', 'assurio-social-publisher' );
				} else {
					$state = '<span class="assurio-sp-dot assurio-sp-dot--bad"></span>' . esc_html( ! empty( $h['error'] ) ? $h['error'] : __( 'invalid', 'assurio-social-publisher' ) );
				}
				printf(
					'<tr><td><strong>%1$s</strong><br><span class="description">ID %2$s</span></td><td>%3$s</td><td>%4$s</td></tr>',
					esc_html( $page['name'] ),
					esc_html( $page['id'] ),
					'' !== $page['ig_id'] ? esc_html( '@' . $page['ig_username'] ) : '<span class="description">' . esc_html__( 'no Instagram professional account linked to this Page', 'assurio-social-publisher' ) . '</span>',
					$state // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
				);
			}
			echo '</tbody></table>';

			if ( ! empty( $health['checked'] ) ) {
				/* translators: %s: date */
				echo '<p class="description">' . esc_html( sprintf( __( 'Last check: %s. The check runs daily.', 'assurio-social-publisher' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $health['checked'] ) ) ) . '</p>';
			}

			echo '<p class="assurio-sp-row">';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'assurio_sp_check_now' );
			echo '<input type="hidden" name="action" value="assurio_sp_check_now">';
			submit_button( __( 'Check connection now', 'assurio-social-publisher' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(this.dataset.confirm);" data-confirm="' . esc_attr__( 'Disconnect all accounts and delete the tokens from this site?', 'assurio-social-publisher' ) . '">';
			wp_nonce_field( 'assurio_sp_disconnect' );
			echo '<input type="hidden" name="action" value="assurio_sp_disconnect">';
			submit_button( __( 'Disconnect', 'assurio-social-publisher' ), 'delete', 'submit', false );
			echo '</form></p>';
		}

		/**
		 * Add-on sections at the end of the Connection tab (more networks).
		 */
		do_action( 'assurio_sp_connection_after' );

		self::upsell();

		if ( ! Plugin::site_is_public() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'This site has a local or test address. Facebook posts work, but Instagram cannot download images from here. Use test mode on this environment.', 'assurio-social-publisher' ) . '</p></div>';
		}
	}

	/**
	 * A row of the "fill these in" table.
	 *
	 * @param string $label Label.
	 * @param string $value Value to copy.
	 * @param string $where Where it goes.
	 * @return string
	 */
	public static function copy_row( $label, $value, $where ) {
		return sprintf(
			'<tr><th scope="row">%1$s</th><td><code class="assurio-sp-copy-source">%2$s</code> <button type="button" class="button button-small assurio-sp-copy">%3$s</button><p class="description">%4$s</p></td></tr>',
			esc_html( $label ),
			esc_html( $value ),
			esc_html__( 'Copy', 'assurio-social-publisher' ),
			esc_html( $where )
		);
	}

	/**
	 * Secret input with show button.
	 *
	 * @param string $id     Field id.
	 * @param string $name   Field name.
	 * @param string $stored Stored (encrypted) value.
	 * @return string
	 */
	public static function secret_input( $id, $name, $stored ) {
		$plain = Crypto::decrypt( (string) $stored );
		return sprintf(
			'<input id="%1$s" class="regular-text code" type="password" name="%2$s" value="" autocomplete="new-password" spellcheck="false" placeholder="%3$s"> <button type="button" class="button assurio-sp-toggle-secret" aria-controls="%1$s">%4$s</button>',
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( '' !== $plain ? Crypto::mask( $plain ) : '' ),
			esc_html__( 'Show', 'assurio-social-publisher' )
		);
	}

	/**
	 * Setup progress at the top of the Connection tab: what is done, what comes next.
	 */
	private static function progress() {
		$s     = Plugin::settings();
		$conn  = Connections::raw();
		$keys  = Connections::uses_central_app() || ( '' !== $s['app_id'] && '' !== $s['app_name'] && '' === $s['app_error'] );
		$pages = Connections::is_meta_connected();
		$ig    = false;
		foreach ( $conn['pages'] as $page ) {
			$ig = $ig || '' !== $page['ig_id'];
		}
		$first = (int) get_option( Plugin::OPTION_FIRST_SHARE, 0 ) > 0;

		$steps = array(
			array( $keys, __( 'Meta app created and keys checked', 'assurio-social-publisher' ) ),
			array( $pages, __( 'Facebook Page connected', 'assurio-social-publisher' ) ),
			array( $ig, __( 'Instagram account found (optional)', 'assurio-social-publisher' ) ),
			array( $first, __( 'First post shared', 'assurio-social-publisher' ) ),
		);
		$done  = count( array_filter( wp_list_pluck( $steps, 0 ) ) );
		if ( count( $steps ) === $done ) {
			return;
		}
		echo '<div class="assurio-sp-progress" aria-label="' . esc_attr__( 'Setup progress', 'assurio-social-publisher' ) . '"><p class="assurio-sp-progress__title">';
		/* translators: 1: steps done, 2: total steps */
		echo esc_html( sprintf( __( 'Setup: %1$d of %2$d steps done', 'assurio-social-publisher' ), $done, count( $steps ) ) );
		echo '</p><ol>';
		$next = true;
		foreach ( $steps as $step ) {
			$class = $step[0] ? 'is-done' : ( $next ? 'is-next' : '' );
			if ( ! $step[0] ) {
				$next = false;
			}
			printf(
				'<li class="%1$s"><span class="dashicons %2$s" aria-hidden="true"></span> %3$s</li>',
				esc_attr( $class ),
				esc_attr( $step[0] ? 'dashicons-yes-alt' : 'dashicons-marker' ),
				esc_html( $step[1] )
			);
		}
		echo '</ol>';
		if ( ! $first && $pages ) {
			echo '<p class="description">' . esc_html__( 'Open a published post, tick an account in the "Share on social media" box and click "Share now". Turn on test mode first if you want to try without posting.', 'assurio-social-publisher' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Short note about the Pro add-on, only on this settings page and only when it is not installed.
	 */
	private static function upsell() {
		if ( defined( 'ASSURIO_SPP_VERSION' ) ) {
			return;
		}
		/**
		 * Address of the page about the Pro add-on.
		 *
		 * @param string $url URL.
		 */
		$url = (string) apply_filters( 'assurio_sp_pro_url', 'https://assurio.be/social-publisher/' );
		echo '<div class="assurio-sp-pro"><h2>' . esc_html__( 'Social Publisher Pro', 'assurio-social-publisher' ) . '</h2>';
		echo '<p>' . esc_html__( 'Connect Facebook and Instagram in one click without creating a Meta app, and share to Threads and LinkedIn company pages too.', 'assurio-social-publisher' ) . '</p>';
		printf( '<p><a class="button" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>', esc_url( $url ), esc_html__( 'More about Pro', 'assurio-social-publisher' ) );
		echo '</div>';
	}

	/**
	 * General settings tab.
	 */
	private function tab_settings() {
		$s     = Plugin::settings();
		$langs = Lang::languages();
		$dests = Connections::destinations();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assurio_sp_save_settings' );
		echo '<input type="hidden" name="action" value="assurio_sp_save_settings"><input type="hidden" name="section" value="general">';
		echo '<table class="form-table" role="presentation">';

		// Post types.
		echo '<tr><th scope="row">' . esc_html__( 'Post types', 'assurio-social-publisher' ) . '</th><td><fieldset>';
		$skip_types = (array) apply_filters( 'assurio_sp_hidden_post_types', array( 'attachment', 'elementor_library', 'elementor-hf', 'e-floating-buttons', 'e-landing-page' ) );
		foreach ( get_post_types(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'objects'
		) as $type ) {
			if ( in_array( $type->name, $skip_types, true ) ) {
				continue;
			}
			printf(
				'<label><input type="checkbox" name="post_types[]" value="%1$s" %2$s> %3$s</label><br>',
				esc_attr( $type->name ),
				checked( in_array( $type->name, (array) $s['post_types'], true ), true, false ),
				esc_html( $type->labels->name )
			);
		}
		echo '<p class="description">' . esc_html__( 'The share box appears on these post types.', 'assurio-social-publisher' ) . '</p></fieldset></td></tr>';

		// Defaults per language.
		echo '<tr><th scope="row">' . esc_html__( 'Ticked by default', 'assurio-social-publisher' ) . '</th><td>';
		if ( ! $dests ) {
			echo '<p class="description">' . esc_html__( 'Connect accounts first.', 'assurio-social-publisher' ) . '</p>';
		} else {
			echo '<table class="assurio-sp-matrix"><thead><tr><th></th>';
			foreach ( $langs as $slug => $name ) {
				echo '<th>' . esc_html( $name ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $dests as $key => $d ) {
				echo '<tr><th scope="row">' . esc_html( Connections::label( $key ) ) . '</th>';
				foreach ( $langs as $slug => $name ) {
					$on = isset( $s['defaults'][ $slug ] ) && in_array( $key, (array) $s['defaults'][ $slug ], true );
					printf(
						'<td><input type="checkbox" name="defaults[%1$s][]" value="%2$s" %3$s aria-label="%4$s"></td>',
						esc_attr( '' === $slug ? '_' : $slug ),
						esc_attr( $key ),
						checked( $on, true, false ),
						esc_attr( Connections::label( $key ) . ' ' . $name )
					);
				}
				echo '</tr>';
			}
			echo '</tbody></table>';
			echo '<p class="description">' . esc_html__( 'Accounts ticked here are pre-selected in the box of new posts in that language. Nothing is shared unless the box stays ticked. Leave everything empty to always choose by hand.', 'assurio-social-publisher' ) . '</p>';
		}
		echo '</td></tr>';

		// Links.
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="utm_enabled" value="1" %2$s> %3$s</label><br><label>%4$s <input class="regular-text" name="utm_campaign" value="%5$s"></label><p class="description">%6$s</p></td></tr>',
			esc_html__( 'Link tracking', 'assurio-social-publisher' ),
			checked( (int) $s['utm_enabled'], 1, false ),
			esc_html__( 'Add UTM tags to the link', 'assurio-social-publisher' ),
			esc_html__( 'utm_campaign:', 'assurio-social-publisher' ),
			esc_attr( $s['utm_campaign'] ),
			esc_html__( 'Lets you see in Google Analytics how many visitors came from each social network.', 'assurio-social-publisher' )
		);
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="refresh_og" value="1" %2$s> %3$s</label></td></tr>',
			esc_html__( 'Link preview', 'assurio-social-publisher' ),
			checked( (int) $s['refresh_og'], 1, false ),
			esc_html__( 'Ask Facebook to re-read the title and image of the post before posting', 'assurio-social-publisher' )
		);

		// Text settings.
		printf(
			'<tr><th scope="row"><label for="sp-words">%1$s</label></th><td><input id="sp-words" type="number" min="5" max="150" class="small-text" name="excerpt_words" value="%2$d"> <span class="description">%3$s</span></td></tr>',
			esc_html__( 'Excerpt length', 'assurio-social-publisher' ),
			(int) $s['excerpt_words'],
			esc_html__( 'words, used when a post has no manual excerpt', 'assurio-social-publisher' )
		);
		printf(
			'<tr><th scope="row"><label for="sp-tags">%1$s</label></th><td><input id="sp-tags" type="number" min="0" max="30" class="small-text" name="hashtag_limit" value="%2$d"> <span class="description">%3$s</span></td></tr>',
			esc_html__( 'Maximum hashtags', 'assurio-social-publisher' ),
			(int) $s['hashtag_limit'],
			esc_html__( 'made from tags and categories (0 = none)', 'assurio-social-publisher' )
		);

		// Ignored categories.
		$cats = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'lang'       => '',
			)
		);
		if ( $cats && ! is_wp_error( $cats ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Skip categories', 'assurio-social-publisher' ) . '</th><td><fieldset class="assurio-sp-columns">';
			foreach ( $cats as $cat ) {
				printf(
					'<label><input type="checkbox" name="ignored_terms[]" value="%1$d" %2$s> %3$s</label>',
					(int) $cat->term_id,
					checked( in_array( (int) $cat->term_id, array_map( 'intval', (array) $s['ignored_terms'] ), true ), true, false ),
					esc_html( $cat->name . ' (' . $cat->slug . ')' )
				);
			}
			echo '</fieldset><p class="description">' . esc_html__( 'Technical categories that should never become a hashtag or {category}. The default category is always skipped.', 'assurio-social-publisher' ) . '</p></td></tr>';
		}

		// Test mode.
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="test_mode" value="1" %2$s %3$s> %4$s</label></td></tr>',
			esc_html__( 'Test mode', 'assurio-social-publisher' ),
			checked( Plugin::is_test_mode(), true, false ),
			disabled( defined( 'ASSURIO_SP_TEST_MODE' ), true, false ),
			esc_html__( 'Send nothing to the social networks, only write what would be posted to the log', 'assurio-social-publisher' )
		);
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="delete_on_uninstall" value="1" %2$s> %3$s</label></td></tr>',
			esc_html__( 'Uninstall', 'assurio-social-publisher' ),
			checked( (int) $s['delete_on_uninstall'], 1, false ),
			esc_html__( 'Delete all settings, tokens and share history when the plugin is deleted', 'assurio-social-publisher' )
		);

		echo '</table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Templates tab.
	 */
	private function tab_templates() {
		$s     = Plugin::settings();
		$langs = Lang::languages();

		echo '<p>' . esc_html__( 'Default texts per language. Editors can still write their own text per post. Available placeholders:', 'assurio-social-publisher' ) . '</p><ul class="assurio-sp-placeholders">';
		foreach ( Template::placeholders() as $tag => $desc ) {
			echo '<li><code>' . esc_html( $tag ) . '</code> ' . esc_html( $desc ) . '</li>';
		}
		echo '</ul><p class="description">' . esc_html__( 'Links in an Instagram caption are not clickable, which is why the Instagram text refers to the link in the bio.', 'assurio-social-publisher' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assurio_sp_save_settings' );
		echo '<input type="hidden" name="action" value="assurio_sp_save_settings"><input type="hidden" name="section" value="templates">';
		echo '<table class="form-table" role="presentation">';
		foreach ( $langs as $slug => $name ) {
			foreach ( Connections::networks() as $network ) {
				$label = Connections::network_name( $network );
				$key   = $network . '|' . $slug;
				$value = isset( $s['templates'][ $key ] ) ? $s['templates'][ $key ] : '';
				printf(
					'<tr><th scope="row"><label for="sp-tpl-%1$s">%2$s</label></th><td><textarea id="sp-tpl-%1$s" class="large-text" rows="6" name="templates[%3$s]" placeholder="%4$s">%5$s</textarea></td></tr>',
					esc_attr( sanitize_html_class( $network . '-' . $slug ) ),
					esc_html( $label . ( count( $langs ) > 1 || '' !== $slug ? ' (' . $name . ')' : '' ) ),
					esc_attr( $key ),
					esc_attr( Template::builtin( $network, Lang::base( $slug ) ) ),
					esc_textarea( $value )
				);
			}
		}
		echo '</table><p class="description">' . esc_html__( 'Leave a field empty to use the text shown in grey.', 'assurio-social-publisher' ) . '</p>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Log tab.
	 */
	private function tab_log() {
		$entries = Logger::entries( 200 );
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'Nothing in the log yet.', 'assurio-social-publisher' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped assurio-sp-log"><thead><tr><th>' . esc_html__( 'When', 'assurio-social-publisher' ) . '</th><th>' . esc_html__( 'Post', 'assurio-social-publisher' ) . '</th><th>' . esc_html__( 'Message', 'assurio-social-publisher' ) . '</th></tr></thead><tbody>';
		foreach ( $entries as $e ) {
			$post_link = '';
			if ( ! empty( $e['post_id'] ) && get_post( $e['post_id'] ) ) {
				$post_link = sprintf( '<a href="%s">%s</a>', esc_url( (string) get_edit_post_link( $e['post_id'] ) ), esc_html( get_the_title( $e['post_id'] ) ) );
			}
			printf(
				'<tr class="assurio-sp-log--%1$s"><td>%2$s</td><td>%3$s</td><td><span class="assurio-sp-badge assurio-sp-badge--%1$s">%4$s</span> %5$s %6$s</td></tr>',
				esc_attr( $e['level'] ),
				esc_html( wp_date( 'd/m/Y H:i:s', (int) $e['time'] ) ),
				$post_link, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				esc_html( $e['level'] ),
				esc_html( $e['message'] ),
				! empty( $e['link'] ) ? '<a href="' . esc_url( $e['link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'view', 'assurio-social-publisher' ) . '</a>' : ''
			);
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'assurio_sp_clear_log' );
		echo '<input type="hidden" name="action" value="assurio_sp_clear_log">';
		submit_button( __( 'Clear log', 'assurio-social-publisher' ), 'delete' );
		echo '</form>';
	}

	/**
	 * Help tab: how to set up the Meta app.
	 */
	private function tab_help() {
		$redirect = OAuth::redirect_uri();
		$steps    = array(
			__( 'Make sure the Instagram account is a professional account (Business or Creator) and is linked to the Facebook Page (Instagram app: Settings > Account type and tools, or Meta Business Suite > Settings > Linked accounts).', 'assurio-social-publisher' ),
			__( 'Go to developers.facebook.com, log in with a Facebook user that manages the Page, and choose My Apps > Create app.', 'assurio-social-publisher' ),
			__( 'Choose the use case "Manage everything on your Page" (or type "Business"), give the app a name and link it to the Business portfolio of the client if there is one.', 'assurio-social-publisher' ),
			__( 'In the app, add the products/permissions: Facebook Login (or Facebook Login for Business), pages_show_list, pages_read_engagement, pages_manage_posts, business_management, instagram_basic and instagram_content_publish.', 'assurio-social-publisher' ),
			/* translators: %s: redirect URI */
			sprintf( __( 'Under Facebook Login > Settings, add this Valid OAuth Redirect URI: %s', 'assurio-social-publisher' ), $redirect ),
			__( 'Under App settings > Basic, fill in the app domain, site URL and privacy policy URL. The Connection tab lists the exact values with a Copy button.', 'assurio-social-publisher' ),
			__( 'Copy the App ID and App Secret from App settings > Basic into the Connection tab and click "Save and check the keys". A green message with the app name means the keys are right.', 'assurio-social-publisher' ),
			__( 'Only people with a role on the app (administrator, developer, tester) can connect. For a company posting on its own Page that is enough: no App Review needed. If the app dashboard shows a Publish or Go live step, go live once the connection works: posts from an app in development mode are only visible to people with a role on the app. Apps of type Business have no development mode.', 'assurio-social-publisher' ),
			__( 'Click "Connect with Facebook", choose the Page (and its Instagram account) and accept all permissions.', 'assurio-social-publisher' ),
			__( 'Open a published post, tick an account in the "Share on social media" box and click "Share now". Turn on test mode first if you want to try without posting.', 'assurio-social-publisher' ),
		);
		echo '<h2>' . esc_html__( 'Setting up the Meta app', 'assurio-social-publisher' ) . '</h2><ol class="assurio-sp-steps">';
		foreach ( $steps as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol>';

		/**
		 * Add-on help sections, after the Meta app steps.
		 */
		do_action( 'assurio_sp_help_after' );

		echo '<h2>' . esc_html__( 'Good to know', 'assurio-social-publisher' ) . '</h2><ul class="assurio-sp-steps">';
		$notes = array(
			__( 'Nothing is shared automatically. Only accounts ticked in the box of a post are used, and every account is shared at most once per post (use "share again" to repeat it).', 'assurio-social-publisher' ),
			__( 'Facebook gets a link post: Facebook builds the preview from the title and image of the post (Open Graph tags from your SEO plugin).', 'assurio-social-publisher' ),
			__( 'Instagram gets a photo post with the caption. The image is converted to JPEG and cropped to a ratio Instagram accepts. Links in captions are not clickable.', 'assurio-social-publisher' ),
			__( 'Instagram allows 50 posts per account per 24 hours through the API, and at most 30 hashtags and 2200 characters per caption.', 'assurio-social-publisher' ),
			__( 'Tokens are stored encrypted with the salts in wp-config.php. After moving the database to another environment, connect again on that environment.', 'assurio-social-publisher' ),
			__( 'Page tokens obtained through the login do not expire, but become invalid when the user loses the Page role, changes the password or removes the app. The daily check warns administrators when that happens.', 'assurio-social-publisher' ),
			__( 'Sharing uses WP-Cron. On sites with little traffic, set up a real cron job that calls wp-cron.php every few minutes.', 'assurio-social-publisher' ),
			__( 'Add define( \'ASSURIO_SP_TEST_MODE\', true ); to wp-config.php on local and staging copies so they never post by accident.', 'assurio-social-publisher' ),
		);
		foreach ( $notes as $note ) {
			echo '<li>' . esc_html( $note ) . '</li>';
		}
		echo '</ul>';
	}

	/* ------------------------------------------------------------------ Handlers */

	/**
	 * Check nonce + capability for admin-post handlers.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( Plugin::manage_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'assurio-social-publisher' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Save settings (all sections).
	 */
	public function handle_save() {
		self::guard( 'assurio_sp_save_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$section  = isset( $_POST['section'] ) ? sanitize_key( wp_unslash( $_POST['section'] ) ) : '';
		$settings = Plugin::settings();
		$tab      = 'connection';

		$extra = array();
		if ( 'app' === $section ) {
			// Pasted values often carry spaces, quotes or line breaks: keep only what belongs there.
			$app_id = isset( $_POST['app_id'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['app_id'] ) ) ) : '';
			if ( $app_id !== $settings['app_id'] ) {
				// Another app: old tokens belong to the old app.
				Connections::disconnect();
			}
			$settings['app_id'] = $app_id;
			$secret             = isset( $_POST['app_secret'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['app_secret'] ) ) ) : '';
			if ( '' !== $secret ) {
				$settings['app_secret'] = Crypto::encrypt( strtolower( $secret ) );
			}
			$settings['config_id']     = isset( $_POST['config_id'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['config_id'] ) ) ) : '';
			$version                   = isset( $_POST['graph_version'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['graph_version'] ) ) ) : 'v24.0';
			$version                   = preg_match( '/^\d+\.\d+$/', $version ) ? 'v' . $version : $version;
			$settings['graph_version'] = preg_match( '/^v\d+\.\d+$/', $version ) ? $version : 'v24.0';

			// Check the keys right away so a typo shows up here, not at the first share.
			$settings['app_name']    = '';
			$settings['app_error']   = '';
			$settings['app_checked'] = time();
			$plain_secret            = Crypto::decrypt( $settings['app_secret'] );
			if ( '' === $app_id || '' === $plain_secret ) {
				$settings['app_error'] = '';
			} elseif ( strlen( $app_id ) < 8 || strlen( $app_id ) > 24 ) {
				$settings['app_error'] = __( 'The App ID should be a number of about 15 digits.', 'assurio-social-publisher' );
			} elseif ( ! preg_match( '/^[a-f0-9]{32}$/', $plain_secret ) ) {
				$settings['app_error'] = __( 'The App Secret should be 32 characters (0-9 and a-f). Did you copy the App ID or a token by mistake?', 'assurio-social-publisher' );
			} else {
				update_option( Plugin::OPTION_SETTINGS, $settings, false );
				$info = ( new Meta_Client() )->app_info();
				if ( is_wp_error( $info ) ) {
					$data                  = $info->get_error_data();
					$settings['app_error'] = ( is_array( $data ) && ! empty( $data['transient'] ) )
						? __( 'Meta could not be reached to check the keys. Save again in a moment.', 'assurio-social-publisher' )
						: __( 'Meta does not recognise this combination. Check that the App ID and App Secret belong to the same app.', 'assurio-social-publisher' ) . ' ' . ( is_array( $data ) && ! empty( $data['raw'] ) ? $data['raw'] : $info->get_error_message() );
				} else {
					$settings['app_name'] = isset( $info['name'] ) ? sanitize_text_field( $info['name'] ) : $app_id;
				}
			}
			$extra['sp_msg'] = '' === $settings['app_error'] ? 'saved' : 'keys';
		} elseif ( 'general' === $section ) {
			$tab                    = 'settings';
			$types                  = isset( $_POST['post_types'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['post_types'] ) ) : array();
			$settings['post_types'] = array_values( array_filter( $types, 'post_type_exists' ) );

			$valid    = array_keys( Connections::destinations() );
			$defaults = array();
			$posted   = isset( $_POST['defaults'] ) && is_array( $_POST['defaults'] ) ? wp_unslash( $_POST['defaults'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
			foreach ( $posted as $lang => $keys ) {
				$lang              = '_' === $lang ? '' : sanitize_key( $lang );
				$defaults[ $lang ] = array_values( array_intersect( array_map( 'sanitize_text_field', (array) $keys ), $valid ) );
			}
			$settings['defaults'] = $defaults;

			$settings['utm_enabled']   = empty( $_POST['utm_enabled'] ) ? 0 : 1;
			$campaign                  = isset( $_POST['utm_campaign'] ) ? sanitize_title( wp_unslash( $_POST['utm_campaign'] ) ) : '';
			$settings['utm_campaign']  = '' !== $campaign ? $campaign : 'social-publisher';
			$settings['refresh_og']    = empty( $_POST['refresh_og'] ) ? 0 : 1;
			$settings['excerpt_words'] = isset( $_POST['excerpt_words'] ) ? min( 150, max( 5, absint( $_POST['excerpt_words'] ) ) ) : 35;
			$settings['hashtag_limit'] = isset( $_POST['hashtag_limit'] ) ? min( 30, absint( $_POST['hashtag_limit'] ) ) : 5;
			$settings['ignored_terms'] = isset( $_POST['ignored_terms'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['ignored_terms'] ) ) ) ) : array();
			if ( ! defined( 'ASSURIO_SP_TEST_MODE' ) ) {
				$settings['test_mode'] = empty( $_POST['test_mode'] ) ? 0 : 1;
			}
			$settings['delete_on_uninstall'] = empty( $_POST['delete_on_uninstall'] ) ? 0 : 1;
		} elseif ( 'templates' === $section ) {
			$tab       = 'templates';
			$templates = array();
			$posted    = isset( $_POST['templates'] ) && is_array( $_POST['templates'] ) ? wp_unslash( $_POST['templates'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
			foreach ( $posted as $key => $text ) {
				$key  = sanitize_text_field( $key );
				$text = sanitize_textarea_field( $text );
				if ( preg_match( '/^(' . implode( '|', array_map( 'preg_quote', Networks::ids() ) ) . ')\|[a-z0-9_-]*$/', $key ) && '' !== trim( $text ) ) {
					$templates[ $key ] = $text;
				}
			}
			$settings['templates'] = $templates;
		}
		// phpcs:enable

		update_option( Plugin::OPTION_SETTINGS, $settings, false );
		wp_safe_redirect( self::url( $tab, array_merge( array( 'sp_msg' => 'saved' ), $extra ) ) );
		exit;
	}

	/**
	 * Disconnect.
	 */
	public function handle_disconnect() {
		self::guard( 'assurio_sp_disconnect' );
		Connections::disconnect();
		Logger::add( 'info', __( 'Facebook and Instagram disconnected.', 'assurio-social-publisher' ) );
		wp_safe_redirect( self::url( 'connection', array( 'sp_msg' => 'disconnected' ) ) );
		exit;
	}

	/**
	 * Clear the log.
	 */
	public function handle_clear_log() {
		self::guard( 'assurio_sp_clear_log' );
		Logger::clear();
		wp_safe_redirect( self::url( 'log', array( 'sp_msg' => 'cleared' ) ) );
		exit;
	}

	/**
	 * Run the token check now.
	 */
	public function handle_check_now() {
		self::guard( 'assurio_sp_check_now' );
		Health::run();
		wp_safe_redirect( self::url( 'connection', array( 'sp_msg' => 'checked' ) ) );
		exit;
	}
}
