<?php
/**
 * Lingua dei contenuti.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/**
 * Nella knowledge entra solo la lingua principale. Usa gli hook di WPML, che Polylang offre
 * uguali: senza nessuno dei due vale la lingua del sito.
 */
final class Language {

	/**
	 * Codice lingua del post.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function of( \WP_Post $post ): string {
		// Un tipo che non si traduce vale per tutte le lingue.
		if ( false === apply_filters( 'wpml_is_translated_post_type', null, $post->post_type ) ) {
			return self::main();
		}
		$details = apply_filters( 'wpml_post_language_details', null, $post->ID );
		$code    = is_array( $details ) ? ( $details['language_code'] ?? '' ) : '';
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
		$id = apply_filters( 'wpml_object_id', $post->ID, $post->post_type, true, self::main() );
		return (string) ( $id ? $id : $post->ID );
	}

	/** Codice della lingua principale del sito. */
	public static function main(): string {
		$code = apply_filters( 'wpml_default_language', null );
		return is_string( $code ) && '' !== $code ? $code : substr( get_locale(), 0, 2 );
	}

	/**
	 * Esegue un lavoro come se la pagina fosse nella lingua principale: WPML filtra query, termini
	 * e testi con la lingua corrente, che nel pannello è quella scelta da chi lo usa.
	 *
	 * @template T
	 * @param callable(): T $work Lavoro. Non può contenerne un altro: Polylang non annida i cambi.
	 * @return T
	 */
	public static function in_main( callable $work ) {
		do_action( 'wpml_switch_language', self::main() );
		try {
			return $work();
		} finally {
			do_action( 'wpml_switch_language', null );
		}
	}
}
