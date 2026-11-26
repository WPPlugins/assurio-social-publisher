<?php
/**
 * "Social" column in the post list.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Admin list column.
 */
final class Admin_Columns {

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'init' ) );
	}

	/**
	 * Register per post type.
	 */
	public function init() {
		if ( ! Connections::is_connected() ) {
			return;
		}
		foreach ( Plugin::post_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( $this, 'columns' ) );
			add_action( "manage_{$type}_posts_custom_column", array( $this, 'cell' ), 10, 2 );
		}
		add_action( 'admin_enqueue_scripts', array( $this, 'style' ) );
	}

	/**
	 * Small inline style for the list.
	 *
	 * @param string $hook Hook.
	 */
	public function style( $hook ) {
		if ( 'edit.php' === $hook ) {
			wp_enqueue_style( 'assurio-sp-admin', ASSURIO_SP_URL . 'assets/admin.css', array(), ASSURIO_SP_VERSION );
		}
	}

	/**
	 * Add the column before the date.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public function columns( $cols ) {
		$out = array();
		foreach ( $cols as $key => $label ) {
			if ( 'date' === $key ) {
				$out['assurio_sp'] = __( 'Social', 'assurio-social-publisher' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out['assurio_sp'] ) ) {
			$out['assurio_sp'] = __( 'Social', 'assurio-social-publisher' );
		}
		return $out;
	}

	/**
	 * Cell content: one chip per selected destination.
	 *
	 * @param string $col     Column.
	 * @param int    $post_id Post id.
	 */
	public function cell( $col, $post_id ) {
		if ( 'assurio_sp' !== $col ) {
			return;
		}
		$targets  = Metabox::targets( $post_id );
		$statuses = Publisher::statuses( $post_id );
		$when     = (string) get_post_meta( $post_id, Metabox::META_WHEN, true );
		if ( ! $targets || 'none' === $when ) {
			echo '<span aria-hidden="true">-</span>';
			return;
		}
		foreach ( $targets as $dest ) {
			$d     = Connections::destination( $dest );
			$state = isset( $statuses[ $dest ]['state'] ) ? $statuses[ $dest ]['state'] : 'planned';
			$label = Connections::label( $dest ) . ': ' . ( 'planned' === $state ? __( 'planned', 'assurio-social-publisher' ) : Metabox::state_label( $state ) );
			$url   = isset( $statuses[ $dest ]['url'] ) ? $statuses[ $dest ]['url'] : '';
			$chip  = sprintf(
				'<span class="assurio-sp-chip assurio-sp-chip--%1$s assurio-sp-chip--%2$s" title="%3$s">%4$s</span>',
				esc_attr( $d ? $d['network'] : 'facebook' ),
				esc_attr( $state ),
				esc_attr( $label ),
				esc_html( $d ? self::short( $d['network'] ) : 'FB' )
			);
			if ( $url ) {
				printf( '<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a> ', esc_url( $url ), $chip ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			} else {
				echo $chip . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			}
		}
	}

	/**
	 * Two letter chip label.
	 *
	 * @param string $network Network.
	 * @return string
	 */
	private static function short( $network ) {
		return Networks::short( $network );
	}
}
