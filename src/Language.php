<?php
/**
 * Lingua dei contenuti.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Nella knowledge entra solo la lingua principale di WPML o Polylang. */
final class Language {

	/**
	 * Codice lingua del post.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function of( \WP_Post $post ): string {
		$code = '';
		if ( function_exists( 'pll_get_post_language' ) ) {
			$code = pll_get_post_language( $post->ID );
		} elseif ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$details = apply_filters( 'wpml_post_language_details', null, $post->ID );
			$code    = is_array( $details ) ? ( $details['language_code'] ?? '' ) : '';
		}
		return is_string( $code ) && '' !== $code ? $code : self::main();
	}

	/**
	 * Il post è nella lingua principale?
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function is_main( \WP_Post $post ): bool {
		return self::of( $post ) === self::main();
	}

	/**
	 * ID di correlazione tra le versioni in lingua: l'ID del post nella lingua principale.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function group( \WP_Post $post ): string {
		$id = 0;
		if ( function_exists( 'pll_get_post' ) ) {
			$id = pll_get_post( $post->ID, self::main() );
		} elseif ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$id = apply_filters( 'wpml_object_id', $post->ID, $post->post_type, true, self::main() );
		}
		return (string) ( $id ? $id : $post->ID );
	}

	/** Codice della lingua principale del sito. */
	public static function main(): string {
		$code = '';
		if ( function_exists( 'pll_default_language' ) ) {
			$code = pll_default_language();
		} elseif ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$code = apply_filters( 'wpml_default_language', null );
		}
		return is_string( $code ) && '' !== $code ? $code : substr( get_locale(), 0, 2 );
	}
}
