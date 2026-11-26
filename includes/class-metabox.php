<?php
/**
 * The "Share on social media" box in the post editor (classic and block editor).
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Metabox + AJAX actions.
 */
final class Metabox {

	const META_TARGETS = '_assurio_sp_targets';
	const META_TEXT    = '_assurio_sp_text_';
	const META_IMAGE   = '_assurio_sp_image';
	const META_WHEN    = '_assurio_sp_when';
	const META_AT      = '_assurio_sp_at';
	const META_STATUS  = '_assurio_sp_status';

	const NONCE = 'assurio_sp_metabox';

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );
		add_action( 'save_post', array( $this, 'save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_assurio_sp_share_now', array( $this, 'ajax_share_now' ) );
		add_action( 'wp_ajax_assurio_sp_preview', array( $this, 'ajax_preview' ) );
		add_action( 'wp_ajax_assurio_sp_reset', array( $this, 'ajax_reset' ) );
	}

	/* ------------------------------------------------------------------ Meta helpers */

	/**
	 * Selected destinations of a post, limited to still connected ones.
	 *
	 * @param int $post_id Post id.
	 * @return string[]
	 */
	public static function targets( $post_id ) {
		$targets = get_post_meta( $post_id, self::META_TARGETS, true );
		$targets = is_array( $targets ) ? $targets : array();
		return array_values( array_intersect( $targets, array_keys( Connections::destinations() ) ) );
	}

	/**
	 * Custom text of a post for a network.
	 *
	 * @param int    $post_id Post id.
	 * @param string $network Network key.
	 * @return string
	 */
	public static function custom_text( $post_id, $network ) {
		return (string) get_post_meta( $post_id, self::META_TEXT . $network, true );
	}

	/* ------------------------------------------------------------------ UI */

	/**
	 * Register the box.
	 */
	public function add() {
		if ( ! current_user_can( Plugin::share_capability() ) ) {
			return;
		}
		foreach ( Plugin::post_types() as $type ) {
			add_meta_box(
				'assurio-social-publisher',
				__( 'Share on social media', 'assurio-social-publisher' ),
				array( $this, 'render' ),
				$type,
				'side',
				'default',
				array( '__back_compat_meta_box' => false )
			);
		}
	}

	/**
	 * Scripts and styles on the post editor and the settings page.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function assets( $hook ) {
		$screen  = get_current_screen();
		$is_edit = in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && $screen && in_array( $screen->post_type, Plugin::post_types(), true );
		$is_set  = 'settings_page_' . Settings::SLUG === $hook;
		if ( ! $is_edit && ! $is_set ) {
			return;
		}

		wp_enqueue_style( 'assurio-sp-admin', ASSURIO_SP_URL . 'assets/admin.css', array(), ASSURIO_SP_VERSION );

		if ( $is_edit ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'assurio-sp-admin', ASSURIO_SP_URL . 'assets/admin.js', array( 'jquery' ), ASSURIO_SP_VERSION, true );
		wp_add_inline_script(
			'assurio-sp-admin',
			'window.assurioSP = ' . wp_json_encode(
				array(
					'ajax'     => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( self::NONCE ),
					'networks' => wp_list_pluck( Networks::all(), 'label' ),
					'i18n'     => array(
						'sharing'      => __( 'Sharing...', 'assurio-social-publisher' ),
						'shareNow'     => __( 'Share now', 'assurio-social-publisher' ),
						'pickImage'    => __( 'Choose image for social media', 'assurio-social-publisher' ),
						'useImage'     => __( 'Use this image', 'assurio-social-publisher' ),
						'noTarget'     => __( 'Tick at least one account first.', 'assurio-social-publisher' ),
						'confirmShare' => __( 'Share this post now on the ticked accounts?', 'assurio-social-publisher' ),
						'confirmReset' => __( 'Forget this share so the post can be shared again on this account?', 'assurio-social-publisher' ),
						'error'        => __( 'Something went wrong. Check the log in the plugin settings.', 'assurio-social-publisher' ),
						'saveFirst'    => __( 'Save the post first.', 'assurio-social-publisher' ),
						'chars'        => __( 'characters', 'assurio-social-publisher' ),
						'copied'       => __( 'Copied', 'assurio-social-publisher' ),
						'show'         => __( 'Show', 'assurio-social-publisher' ),
						'hide'         => __( 'Hide', 'assurio-social-publisher' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Box content.
	 *
	 * @param WP_Post $post Post.
	 */
	public function render( WP_Post $post ) {
		wp_nonce_field( self::NONCE, '_assurio_sp_nonce' );

		$dests = Connections::destinations();
		if ( ! $dests ) {
			echo '<p>' . esc_html__( 'No social media account connected yet.', 'assurio-social-publisher' ) . '</p>';
			if ( current_user_can( Plugin::manage_capability() ) ) {
				printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( Settings::url() ), esc_html__( 'Connect accounts', 'assurio-social-publisher' ) );
			}
			return;
		}

		$targets = self::targets( $post->ID );
		$is_new  = 'auto-draft' === $post->post_status || ! metadata_exists( 'post', $post->ID, self::META_WHEN );
		$lang    = Lang::of_post( $post->ID );
		if ( $is_new && ! $targets ) {
			$defaults = (array) Plugin::setting( 'defaults', array() );
			$targets  = isset( $defaults[ $lang ] ) ? array_intersect( (array) $defaults[ $lang ], array_keys( $dests ) ) : array();
		}
		$when      = (string) get_post_meta( $post->ID, self::META_WHEN, true );
		$when      = in_array( $when, array( 'publish', 'schedule', 'none' ), true ) ? $when : 'publish';
		$at        = (int) get_post_meta( $post->ID, self::META_AT, true );
		$published = 'publish' === $post->post_status;
		$statuses  = Publisher::statuses( $post->ID );
		$image_id  = (int) get_post_meta( $post->ID, self::META_IMAGE, true );
		$present   = array();
		foreach ( $dests as $d ) {
			$present[ $d['network'] ] = true;
		}

		echo '<div class="assurio-sp" data-post="' . esc_attr( $post->ID ) . '" data-published="' . ( $published ? '1' : '0' ) . '">';

		if ( Plugin::is_test_mode() ) {
			echo '<p class="assurio-sp__notice assurio-sp__notice--test">' . esc_html__( 'Test mode is on: nothing is sent to the social networks, the text is only written to the log.', 'assurio-social-publisher' ) . '</p>';
		}

		echo '<p class="assurio-sp__label">' . esc_html__( 'Share on', 'assurio-social-publisher' ) . '</p><ul class="assurio-sp__targets">';
		foreach ( $dests as $key => $d ) {
			$status = isset( $statuses[ $key ] ) ? $statuses[ $key ] : array();
			$state  = isset( $status['state'] ) ? $status['state'] : '';
			printf(
				'<li class="assurio-sp__target assurio-sp__target--%1$s"><label><input type="checkbox" name="assurio_sp_targets[]" value="%2$s" %3$s %4$s> <span class="assurio-sp__net assurio-sp__net--%1$s" aria-hidden="true"></span>%5$s</label>%6$s</li>',
				esc_attr( $d['network'] ),
				esc_attr( $key ),
				checked( in_array( $key, $targets, true ), true, false ),
				disabled( 'done' === $state, true, false ),
				esc_html( Connections::network_name( $d['network'] ) . ': ' . $d['label'] ),
				self::status_html( $key, $status ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
			);
		}
		echo '</ul>';

		// Timing.
		echo '<fieldset class="assurio-sp__when"><legend class="assurio-sp__label">' . esc_html__( 'When', 'assurio-social-publisher' ) . '</legend>';
		$options = array(
			'publish'  => $published ? __( 'Not automatically (use "Share now")', 'assurio-social-publisher' ) : __( 'As soon as the post is published', 'assurio-social-publisher' ),
			'schedule' => __( 'At a set time', 'assurio-social-publisher' ),
			'none'     => __( 'Do not share', 'assurio-social-publisher' ),
		);
		foreach ( $options as $value => $label ) {
			printf(
				'<label class="assurio-sp__radio"><input type="radio" name="assurio_sp_when" value="%1$s" %2$s> %3$s</label>',
				esc_attr( $value ),
				checked( $when, $value, false ),
				esc_html( $label )
			);
		}
		$local_at = $at ? wp_date( 'Y-m-d\TH:i', $at ) : '';
		printf(
			'<input type="datetime-local" class="assurio-sp__at" name="assurio_sp_at" value="%1$s" min="%2$s" %3$s aria-label="%4$s">',
			esc_attr( $local_at ),
			esc_attr( wp_date( 'Y-m-d\TH:i' ) ),
			'schedule' === $when ? '' : 'hidden',
			esc_attr__( 'Date and time to share', 'assurio-social-publisher' )
		);
		/* translators: %s: time zone of the site, e.g. Europe/Brussels or +00:00 */
		echo '<p class="description">' . esc_html( sprintf( __( 'Time zone of the site: %s', 'assurio-social-publisher' ), wp_timezone_string() ) ) . '</p></fieldset>';

		// Texts.
		$has_custom = false;
		foreach ( Connections::networks() as $network ) {
			$has_custom = $has_custom || '' !== self::custom_text( $post->ID, $network );
		}
		echo '<details class="assurio-sp__texts"' . ( $has_custom ? ' open' : '' ) . '><summary>' . esc_html__( 'Text and image', 'assurio-social-publisher' ) . '</summary>';
		$image_networks = array();
		foreach ( Connections::networks() as $network ) {
			if ( ! empty( $present[ $network ] ) ) {
				self::text_field( $post, $network, Networks::text_label( $network ) );
				$n = Networks::get( $network );
				if ( $n && ! empty( $n['uses_image'] ) ) {
					$image_networks[] = Networks::label( $network );
				}
			}
		}
		echo '<p class="description">' . esc_html__( 'Leave empty to use the template from the settings. Placeholders:', 'assurio-social-publisher' ) . ' <code>' . esc_html( implode( ' ', array_keys( Template::placeholders() ) ) ) . '</code></p>';

		// Image.
		$preview = $image_id ? wp_get_attachment_image_url( $image_id, 'medium' ) : '';
		echo '<div class="assurio-sp__image">';
		echo '<p class="assurio-sp__label">' . esc_html__( 'Image', 'assurio-social-publisher' ) . '</p>';
		printf( '<input type="hidden" name="assurio_sp_image" value="%d">', (int) $image_id );
		printf( '<img class="assurio-sp__thumb" src="%s" alt="" %s>', esc_url( $preview ? $preview : '' ), $preview ? '' : 'hidden' );
		echo '<p class="assurio-sp__image-hint"' . ( $preview ? ' hidden' : '' ) . '>' . esc_html__( 'The featured image is used.', 'assurio-social-publisher' ) . '</p>';
		echo '<button type="button" class="button assurio-sp__pick">' . esc_html__( 'Other image', 'assurio-social-publisher' ) . '</button> ';
		echo '<button type="button" class="button-link assurio-sp__unpick"' . ( $preview ? '' : ' hidden' ) . '>' . esc_html__( 'Back to featured image', 'assurio-social-publisher' ) . '</button>';
		if ( $image_networks ) {
			/* translators: %s: list of network names, e.g. "Instagram" */
			echo '<p class="description">' . esc_html( sprintf( __( 'Facebook shows the link preview of the post. %s uses this image, cropped to between 4:5 and 1.91:1 if needed.', 'assurio-social-publisher' ), implode( ', ', $image_networks ) ) ) . '</p>';
		}
		echo '</div>';

		echo '<p><button type="button" class="button-link assurio-sp__preview-btn">' . esc_html__( 'Show preview', 'assurio-social-publisher' ) . '</button></p>';
		echo '<div class="assurio-sp__preview" hidden></div>';
		echo '</details>';

		// Share now.
		if ( $published ) {
			echo '<p class="assurio-sp__actions"><button type="button" class="button button-primary assurio-sp__share-now">' . esc_html__( 'Share now', 'assurio-social-publisher' ) . '</button></p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Nothing is shared before the post is published.', 'assurio-social-publisher' ) . '</p>';
		}
		echo '<div class="assurio-sp__result" role="status" aria-live="polite"></div>';
		echo '</div>';
	}

	/**
	 * One text area.
	 *
	 * @param WP_Post $post    Post.
	 * @param string  $network Network.
	 * @param string  $label   Label.
	 */
	private static function text_field( WP_Post $post, $network, $label ) {
		$value = self::custom_text( $post->ID, $network );
		$tpl   = Template::get( $network, Lang::of_post( $post->ID ) );
		printf(
			'<p class="assurio-sp__label"><label for="assurio-sp-text-%1$s">%2$s</label></p><textarea id="assurio-sp-text-%1$s" class="assurio-sp__text" name="assurio_sp_text_%1$s" rows="5" placeholder="%3$s" data-network="%1$s" %5$s>%4$s</textarea>',
			esc_attr( $network ),
			esc_html( $label ),
			esc_attr( $tpl ),
			esc_textarea( $value ),
			Networks::limit( $network ) ? 'maxlength="' . (int) Networks::limit( $network ) . '"' : ''
		);
		if ( Networks::limit( $network ) ) {
			echo '<p class="assurio-sp__count description"><span>' . esc_html( (string) ( function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value ) ) ) . '</span>/' . (int) Networks::limit( $network ) . '</p>';
		}
	}

	/**
	 * Status line of one destination.
	 *
	 * @param string $key    Destination key.
	 * @param array  $status Status.
	 * @return string HTML.
	 */
	public static function status_html( $key, array $status ) {
		$state = isset( $status['state'] ) ? $status['state'] : '';
		if ( '' === $state ) {
			return '';
		}
		$time  = ! empty( $status['time'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $status['time'] ) : '';
		$label = self::state_label( $state );
		$html  = '<span class="assurio-sp__status assurio-sp__status--' . esc_attr( $state ) . '">' . esc_html( $label );
		if ( $time && in_array( $state, array( 'done', 'error', 'test', 'cancelled' ), true ) ) {
			$html .= ' <span class="assurio-sp__time">' . esc_html( $time ) . '</span>';
		}
		if ( 'done' === $state && ! empty( $status['url'] ) ) {
			$html .= ' <a href="' . esc_url( $status['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'view', 'assurio-social-publisher' ) . '</a>';
		}
		if ( in_array( $state, array( 'done', 'error', 'test', 'cancelled' ), true ) ) {
			$html .= ' <button type="button" class="button-link assurio-sp__reset" data-dest="' . esc_attr( $key ) . '">' . esc_html__( 'share again', 'assurio-social-publisher' ) . '</button>';
		}
		if ( 'error' === $state && ! empty( $status['error'] ) ) {
			$html .= '<span class="assurio-sp__error">' . esc_html( $status['error'] ) . '</span>';
		}
		return $html . '</span>';
	}

	/**
	 * Human label for a state.
	 *
	 * @param string $state State.
	 * @return string
	 */
	public static function state_label( $state ) {
		$labels = array(
			'queued'    => __( 'queued', 'assurio-social-publisher' ),
			'running'   => __( 'busy', 'assurio-social-publisher' ),
			'done'      => __( 'shared', 'assurio-social-publisher' ),
			'error'     => __( 'failed', 'assurio-social-publisher' ),
			'test'      => __( 'test only', 'assurio-social-publisher' ),
			'cancelled' => __( 'cancelled', 'assurio-social-publisher' ),
		);
		return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
	}

	/* ------------------------------------------------------------------ Saving */

	/**
	 * Save from the editor form.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 */
	public function save( $post_id, $post ) {
		if ( ! isset( $_POST['_assurio_sp_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_assurio_sp_nonce'] ) ), self::NONCE ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, Plugin::post_types(), true ) || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( Plugin::share_capability() ) ) {
			return;
		}

		self::store_from_request( $post_id, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field.

		// Destinations unticked or "Do not share" chosen: drop their pending jobs right away.
		Publisher::cancel_unwanted( $post_id );

		$when = (string) get_post_meta( $post_id, self::META_WHEN, true );
		if ( 'schedule' === $when ) {
			$at = (int) get_post_meta( $post_id, self::META_AT, true );
			if ( $at ) {
				Publisher::schedule_dispatch( $post_id, 'schedule', max( time() + 10, $at ) );
			}
		} elseif ( 'publish' === $when && 'publish' === $post->post_status ) {
			// Block editor: the box is saved right after the publish request. If the post was
			// published moments ago, make sure the dispatch picks up the boxes just ticked.
			$published_gmt = strtotime( $post->post_date_gmt . ' UTC' );
			if ( $published_gmt && time() - $published_gmt < 5 * MINUTE_IN_SECONDS ) {
				Publisher::schedule_dispatch( $post_id, 'publish', time() + Publisher::DISPATCH_DELAY );
			}
		}
	}

	/**
	 * Store the box fields from request data.
	 *
	 * @param int   $post_id Post id.
	 * @param array $data    Unslashed request data.
	 */
	public static function store_from_request( $post_id, array $data ) {
		$valid   = array_keys( Connections::destinations() );
		$targets = isset( $data['assurio_sp_targets'] ) ? array_map( 'sanitize_text_field', (array) $data['assurio_sp_targets'] ) : array();
		$targets = array_values( array_intersect( $targets, $valid ) );

		// Destinations already shared are disabled checkboxes (not posted): keep them selected.
		foreach ( Publisher::statuses( $post_id ) as $dest => $status ) {
			if ( isset( $status['state'] ) && 'done' === $status['state'] && in_array( $dest, $valid, true ) && ! in_array( $dest, $targets, true ) ) {
				$targets[] = $dest;
			}
		}
		update_post_meta( $post_id, self::META_TARGETS, $targets );

		$when = isset( $data['assurio_sp_when'] ) ? sanitize_key( $data['assurio_sp_when'] ) : 'publish';
		$when = in_array( $when, array( 'publish', 'schedule', 'none' ), true ) ? $when : 'publish';
		update_post_meta( $post_id, self::META_WHEN, $when );

		$at = 0;
		if ( ! empty( $data['assurio_sp_at'] ) ) {
			$dt = date_create_immutable_from_format( 'Y-m-d\TH:i', sanitize_text_field( $data['assurio_sp_at'] ), wp_timezone() );
			$at = $dt ? $dt->getTimestamp() : 0;
		}
		if ( 'schedule' === $when && ! $at ) {
			update_post_meta( $post_id, self::META_WHEN, 'publish' );
		}
		update_post_meta( $post_id, self::META_AT, $at );

		foreach ( Connections::networks() as $network ) {
			if ( isset( $data[ 'assurio_sp_text_' . $network ] ) ) {
				$text = sanitize_textarea_field( $data[ 'assurio_sp_text_' . $network ] );
				if ( '' === trim( $text ) ) {
					delete_post_meta( $post_id, self::META_TEXT . $network );
				} else {
					update_post_meta( $post_id, self::META_TEXT . $network, $text );
				}
			}
		}

		if ( isset( $data['assurio_sp_image'] ) ) {
			$image = absint( $data['assurio_sp_image'] );
			if ( $image && wp_attachment_is_image( $image ) ) {
				update_post_meta( $post_id, self::META_IMAGE, $image );
			} else {
				delete_post_meta( $post_id, self::META_IMAGE );
			}
		}
	}

	/* ------------------------------------------------------------------ AJAX */

	/**
	 * Common checks for AJAX calls. Returns the post or ends the request.
	 *
	 * @return WP_Post
	 */
	private static function ajax_post() {
		check_ajax_referer( self::NONCE, 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( Plugin::share_capability() ) || ! in_array( $post->post_type, Plugin::post_types(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'assurio-social-publisher' ) ), 403 );
		}
		return $post;
	}

	/**
	 * Share now (published posts only).
	 */
	public function ajax_share_now() {
		$post = self::ajax_post();
		if ( 'publish' !== $post->post_status ) {
			wp_send_json_error( array( 'message' => __( 'Publish the post first.', 'assurio-social-publisher' ) ), 400 );
		}

		self::store_from_request( $post->ID, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in ajax_post, fields sanitized per field.

		$targets = self::targets( $post->ID );
		$results = array();
		$todo    = array();
		foreach ( $targets as $dest ) {
			if ( 'done' !== Publisher::state( $post->ID, $dest ) ) {
				$todo[] = $dest;
			}
		}
		if ( ! $todo ) {
			wp_send_json_error( array( 'message' => __( 'Tick at least one account that has not been shared yet.', 'assurio-social-publisher' ) ), 400 );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- "Share now" waits for Instagram to process the image.
		}

		foreach ( $todo as $dest ) {
			$res = Publisher::publish_now( $post->ID, $dest );
			if ( is_wp_error( $res ) && Meta_Client::is_transient( $res ) ) {
				// Leave it to the background queue.
				Publisher::queue( $post->ID, $dest, 60, 'manual' );
			}
			$results[ $dest ] = self::status_html( $dest, Publisher::status( $post->ID, $dest ) );
		}

		wp_send_json_success( array( 'statuses' => $results ) );
	}

	/**
	 * Render the texts with the current form values.
	 */
	public function ajax_preview() {
		$post = self::ajax_post();
		$out  = array();
		foreach ( Connections::networks() as $network ) {
			$custom          = isset( $_POST[ 'text_' . $network ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ 'text_' . $network ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_post.
			$out[ $network ] = Template::render( $post, $network, $custom );
		}
		wp_send_json_success( $out );
	}

	/**
	 * Forget a share so it can be shared again.
	 */
	public function ajax_reset() {
		$post = self::ajax_post();
		$dest = isset( $_POST['dest'] ) ? sanitize_text_field( wp_unslash( $_POST['dest'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_post.
		if ( '' === $dest ) {
			wp_send_json_error( array(), 400 );
		}
		Publisher::reset( $post->ID, $dest );
		/* translators: %s: destination */
		Logger::add( 'info', sprintf( __( 'Share status reset for %s, can be shared again.', 'assurio-social-publisher' ), Connections::label( $dest ) ), $post->ID, $dest );
		wp_send_json_success();
	}
}
