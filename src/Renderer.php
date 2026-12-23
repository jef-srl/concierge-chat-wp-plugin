<?php
/**
 * Rendering del contenuto.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Produce l'HTML del post come lo vede un visitatore anonimo. */
final class Renderer {

	/**
	 * Restituisce l'HTML del contenuto.
	 *
	 * @param \WP_Post $post Post.
	 * @return string|\WP_Error
	 */
	public function render( \WP_Post $post ) {
		$previous_user  = get_current_user_id();
		$previous_query = $GLOBALS['wp_query'] ?? null;
		$previous_post  = $GLOBALS['post'] ?? null;
		$level          = ob_get_level();

		// Senza utente: i contenuti riservati agli iscritti non finiscono nella knowledge.
		wp_set_current_user( 0 );
		ob_start();
		try {
			// Una query singola fa funzionare gli shortcode che usano is_singular() e get_the_ID().
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Ripristinata nel finally.
			$GLOBALS['wp_query'] = new \WP_Query(
				array(
					'p'           => $post->ID,
					'post_type'   => $post->post_type,
					'post_status' => $post->post_status,
				)
			);
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Ripristinata nel finally.
			$GLOBALS['post'] = $post;
			setup_postdata( $post );

			$html = Html::without_orphan_shortcodes( Html::clean( $this->content( $post ) ) );
			/**
			 * Filtra l'HTML prima dell'invio, per esempio per aggiungere parti gestite dal tema.
			 *
			 * @param string   $html HTML renderizzato.
			 * @param \WP_Post $post Post.
			 */
			return (string) apply_filters( 'concierge_chat_rendered_html', $html, $post );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'concierge_chat_render', $error->getMessage(), array( 'status' => 422 ) );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Ripristino.
			$GLOBALS['wp_query'] = $previous_query;
			$GLOBALS['post']     = $previous_post;
			// phpcs:enable
			if ( $previous_post instanceof \WP_Post ) {
				setup_postdata( $previous_post );
			}
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Sceglie il motore di rendering.
	 *
	 * @param \WP_Post $post Post.
	 */
	private function content( \WP_Post $post ): string {
		if ( class_exists( '\Elementor\Plugin' ) && 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			// Non get_builder_content_for_display(): restituisce una stringa vuota per il post corrente.
			return (string) \Elementor\Plugin::$instance->frontend->get_builder_content( $post->ID );
		}
		// In cron WPBakery non registra da solo i suoi shortcode.
		if ( class_exists( '\WPBMap' ) && method_exists( '\WPBMap', 'addAllMappedShortcodes' ) ) {
			\WPBMap::addAllMappedShortcodes();
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filtro di WordPress.
		return (string) apply_filters( 'the_content', $post->post_content );
	}
}
