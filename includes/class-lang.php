<?php
/**
 * Multilingual bridge (Polylang, WPML, or single language).
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Language helpers. The empty string '' means "no language plugin / default".
 */
final class Lang {

	/**
	 * Is a multilingual plugin active?
	 *
	 * @return bool
	 */
	public static function is_multilingual() {
		return function_exists( 'pll_languages_list' ) || has_filter( 'wpml_active_languages' );
	}

	/**
	 * Languages: slug => name. Single language sites get array( '' => site language name ).
	 *
	 * @return array
	 */
	public static function languages() {
		if ( function_exists( 'pll_languages_list' ) ) {
			$slugs = (array) pll_languages_list( array( 'fields' => 'slug' ) );
			$names = (array) pll_languages_list( array( 'fields' => 'name' ) );
			if ( $slugs ) {
				return array_combine( $slugs, count( $names ) === count( $slugs ) ? $names : $slugs );
			}
		}
		if ( has_filter( 'wpml_active_languages' ) ) {
			$langs = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
			if ( is_array( $langs ) && $langs ) {
				$out = array();
				foreach ( $langs as $code => $lang ) {
					$out[ $code ] = isset( $lang['native_name'] ) ? $lang['native_name'] : $code;
				}
				return $out;
			}
		}
		return array( '' => __( 'All posts', 'assurio-social-publisher' ) );
	}

	/**
	 * Language slug of a post ('' when unknown).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function of_post( $post_id ) {
		if ( function_exists( 'pll_get_post_language' ) ) {
			$slug = pll_get_post_language( $post_id, 'slug' );
			return $slug ? (string) $slug : '';
		}
		if ( has_filter( 'wpml_post_language_details' ) ) {
			$details = apply_filters( 'wpml_post_language_details', null, $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
			if ( is_array( $details ) && ! empty( $details['language_code'] ) ) {
				return (string) $details['language_code'];
			}
		}
		return '';
	}

	/**
	 * Base language (first two letters) of a slug or of the site locale.
	 *
	 * @param string $slug Language slug.
	 * @return string e.g. "nl", "fr", "en".
	 */
	public static function base( $slug ) {
		$slug = '' !== $slug ? $slug : get_locale();
		return strtolower( substr( (string) $slug, 0, 2 ) );
	}

	/**
	 * Translations of a post in the other languages: slug => post id (Polylang/WPML).
	 *
	 * @param int $post_id Post id.
	 * @return array
	 */
	public static function translations( $post_id ) {
		if ( function_exists( 'pll_get_post_translations' ) ) {
			return (array) pll_get_post_translations( $post_id );
		}
		return array();
	}
}
