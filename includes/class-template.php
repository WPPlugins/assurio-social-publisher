<?php
/**
 * Text templates with placeholders.
 *
 * @package Assurio\SocialPublisher
 */

namespace Assurio\SocialPublisher;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the text of a share for each network.
 */
final class Template {

	const IG_MAX_CHARS    = 2200;
	const IG_MAX_HASHTAGS = 30;

	/**
	 * Available placeholders with a description (for the help text).
	 *
	 * @return array
	 */
	public static function placeholders() {
		return array(
			'{title}'     => __( 'Post title', 'assurio-social-publisher' ),
			'{excerpt}'   => __( 'Excerpt, or the start of the text', 'assurio-social-publisher' ),
			'{url}'       => __( 'Link to the post (with UTM tags if enabled). Facebook always adds the link preview, so {url} is only needed if you want the address in the text as well.', 'assurio-social-publisher' ),
			'{category}'  => __( 'First category', 'assurio-social-publisher' ),
			'{hashtags}'  => __( 'Hashtags made from the tags (and categories)', 'assurio-social-publisher' ),
			'{site_name}' => __( 'Site name', 'assurio-social-publisher' ),
			'{author}'    => __( 'Author name', 'assurio-social-publisher' ),
		);
	}

	/**
	 * Built-in default templates per base language.
	 *
	 * @param string $network Network key.
	 * @param string $base    nl|fr|en|...
	 * @return string
	 */
	public static function builtin( $network, $base ) {
		$defaults   = array(
			'facebook'  => array(
				'nl' => "{title}\n\n{excerpt}",
				'fr' => "{title}\n\n{excerpt}",
				'en' => "{title}\n\n{excerpt}",
			),
			'instagram' => array(
				'nl' => "{title}\n\n{excerpt}\n\nLees het volledige artikel via de link in onze bio.\n\n{hashtags}",
				'fr' => "{title}\n\n{excerpt}\n\nLisez l'article complet via le lien dans notre bio.\n\n{hashtags}",
				'en' => "{title}\n\n{excerpt}\n\nRead the full article via the link in our bio.\n\n{hashtags}",
			),
		);
		$registered = Networks::get( $network );
		if ( $registered && ! empty( $registered['templates'] ) ) {
			$defaults[ $network ] = array_merge( array( 'en' => "{title}\n\n{excerpt}" ), (array) $registered['templates'] );
		}
		$set = isset( $defaults[ $network ] ) ? $defaults[ $network ] : $defaults['facebook'];
		return isset( $set[ $base ] ) ? $set[ $base ] : $set['en'];
	}

	/**
	 * Template for a network and language (setting, else built-in).
	 *
	 * @param string $network Network key.
	 * @param string $lang    Language slug ('' = default).
	 * @return string
	 */
	public static function get( $network, $lang ) {
		$templates = (array) Plugin::setting( 'templates', array() );
		$key       = $network . '|' . $lang;
		if ( ! empty( $templates[ $key ] ) ) {
			return (string) $templates[ $key ];
		}
		return self::builtin( $network, Lang::base( $lang ) );
	}

	/**
	 * Text for a post: the custom text from the metabox, else the template.
	 *
	 * @param WP_Post $post    Post.
	 * @param string  $network facebook|instagram.
	 * @param string  $custom  Custom text ('' = use template).
	 * @param string  $dest    Destination key (for UTM source).
	 * @return string
	 */
	public static function render( WP_Post $post, $network, $custom = '', $dest = '' ) {
		$lang = Lang::of_post( $post->ID );
		$tpl  = '' !== trim( (string) $custom ) ? (string) $custom : self::get( $network, $lang );

		$values = array(
			'{title}'     => self::clean( get_the_title( $post ) ),
			'{excerpt}'   => self::excerpt( $post ),
			'{url}'       => self::url( $post, $network ),
			'{category}'  => self::category( $post ),
			'{hashtags}'  => self::hashtags( $post ),
			'{site_name}' => self::clean( get_bloginfo( 'name' ) ),
			'{author}'    => self::clean( get_the_author_meta( 'display_name', (int) $post->post_author ) ),
		);

		/**
		 * Filter the placeholder values.
		 *
		 * @param array   $values  Placeholder => value.
		 * @param WP_Post $post    Post.
		 * @param string  $network Network.
		 * @param string  $dest    Destination key.
		 */
		$values = (array) apply_filters( 'assurio_sp_placeholder_values', $values, $post, $network, $dest );

		$text = strtr( $tpl, $values );
		// Collapse the empty lines left behind by empty placeholders.
		$text = preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r\n", "\n", $text ) );
		$text = trim( $text );

		if ( 'instagram' === $network ) {
			$text = self::limit_instagram( $text );
		} elseif ( Networks::limit( $network ) > 0 ) {
			$text = self::limit( $text, Networks::limit( $network ) );
		}

		/**
		 * Filter the final text.
		 *
		 * @param string  $text    Text.
		 * @param WP_Post $post    Post.
		 * @param string  $network Network.
		 * @param string  $dest    Destination key.
		 */
		return (string) apply_filters( 'assurio_sp_text', $text, $post, $network, $dest );
	}

	/**
	 * Decode entities and strip tags.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function clean( $text ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Excerpt: manual excerpt, else the first words of the content.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function excerpt( WP_Post $post ) {
		$words = max( 5, (int) Plugin::setting( 'excerpt_words', 35 ) );
		if ( '' !== trim( $post->post_excerpt ) ) {
			return self::clean( $post->post_excerpt );
		}
		$content = strip_shortcodes( $post->post_content );
		$content = excerpt_remove_blocks( $content );
		return self::clean( wp_trim_words( self::clean( $content ), $words, '...' ) );
	}

	/**
	 * Permalink with optional UTM tags.
	 *
	 * @param WP_Post $post    Post.
	 * @param string  $network Network.
	 * @return string
	 */
	public static function url( WP_Post $post, $network ) {
		$url = get_permalink( $post );
		if ( ! $url ) {
			return '';
		}
		if ( Plugin::setting( 'utm_enabled', 1 ) ) {
			$url = add_query_arg(
				array(
					'utm_source'   => in_array( $network, Connections::networks(), true ) ? $network : 'facebook',
					'utm_medium'   => 'social',
					'utm_campaign' => sanitize_title( (string) Plugin::setting( 'utm_campaign', 'social-publisher' ) ),
				),
				$url
			);
		}
		return $url;
	}

	/**
	 * First category name.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	private static function category( WP_Post $post ) {
		$terms = get_the_terms( $post, 'category' );
		if ( ! $terms || is_wp_error( $terms ) ) {
			return '';
		}
		foreach ( $terms as $term ) {
			// Skip technical base categories that sit on every post (filterable).
			if ( in_array( (int) $term->term_id, self::ignored_term_ids(), true ) ) {
				continue;
			}
			return self::clean( $term->name );
		}
		return '';
	}

	/**
	 * Term ids that never become hashtags or {category}.
	 *
	 * @return int[]
	 */
	private static function ignored_term_ids() {
		$ids = array_merge( array( (int) get_option( 'default_category' ) ), (array) Plugin::setting( 'ignored_terms', array() ) );
		return array_map( 'intval', (array) apply_filters( 'assurio_sp_ignored_term_ids', $ids ) );
	}

	/**
	 * Hashtags from tags, then categories.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function hashtags( WP_Post $post ) {
		$limit = (int) Plugin::setting( 'hashtag_limit', 5 );
		if ( $limit <= 0 ) {
			return '';
		}
		$names = array();
		foreach ( array( 'post_tag', 'category' ) as $tax ) {
			$terms = get_the_terms( $post, $tax );
			if ( ! $terms || is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				if ( 'category' === $tax && in_array( (int) $term->term_id, self::ignored_term_ids(), true ) ) {
					continue;
				}
				$names[] = $term->name;
			}
		}
		$tags = array();
		foreach ( $names as $name ) {
			$tag = self::to_hashtag( $name );
			if ( '' !== $tag && ! in_array( $tag, $tags, true ) ) {
				$tags[] = $tag;
			}
			if ( count( $tags ) >= min( $limit, self::IG_MAX_HASHTAGS ) ) {
				break;
			}
		}
		return implode( ' ', $tags );
	}

	/**
	 * "Tips & techniek" => "#TipsTechniek". Keeps letters (with accents) and digits.
	 *
	 * @param string $name Term name.
	 * @return string
	 */
	public static function to_hashtag( $name ) {
		$name  = self::clean( $name );
		$parts = preg_split( '/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $parts ) {
			return '';
		}
		$out = '';
		foreach ( $parts as $part ) {
			$out .= function_exists( 'mb_convert_case' ) ? mb_strtoupper( mb_substr( $part, 0, 1 ) ) . mb_substr( $part, 1 ) : ucfirst( $part );
		}
		return preg_match( '/^\p{N}+$/u', $out ) ? '' : '#' . $out;
	}

	/**
	 * Cut a text to a character limit, at a word boundary when possible.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	public static function limit( $text, $limit ) {
		if ( ! function_exists( 'mb_strlen' ) || mb_strlen( $text ) <= $limit ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, $limit - 3 );
		$space = mb_strrpos( $cut, ' ' );
		if ( false !== $space && $space > $limit * 0.7 ) {
			$cut = mb_substr( $cut, 0, $space );
		}
		return rtrim( $cut ) . '...';
	}

	/**
	 * Enforce Instagram limits: 2200 characters, 30 hashtags.
	 *
	 * @param string $text Caption.
	 * @return string
	 */
	public static function limit_instagram( $text ) {
		$count = 0;
		$text  = preg_replace_callback(
			'/#[\p{L}\p{N}_]+/u',
			static function ( $m ) use ( &$count ) {
				++$count;
				return $count > self::IG_MAX_HASHTAGS ? '' : $m[0];
			},
			$text
		);
		$text  = trim( preg_replace( '/[ \t]{2,}/', ' ', $text ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > self::IG_MAX_CHARS ) {
			$text = rtrim( mb_substr( $text, 0, self::IG_MAX_CHARS - 3 ) ) . '...';
		}
		return $text;
	}
}
