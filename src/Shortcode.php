<?php
/**
 * Shortcode della chat.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** [concierge_chat] inserisce il web component della chat e carica il suo JavaScript dalla CDN. */
final class Shortcode {

	public const TAG = 'concierge_chat';

	/**
	 * Costruttore.
	 *
	 * @param Account $account Stato dell'abbonamento.
	 */
	public function __construct( private Account $account ) {}

	/** Registra lo shortcode. */
	public function register(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/** HTML dello shortcode. */
	public function render(): string {
		// Durante la sincronizzazione la chat non fa parte del contenuto.
		if ( wp_doing_cron() ) {
			return '';
		}
		$widget = $this->account->widget();
		if ( null === $widget ) {
			return current_user_can( 'manage_options' )
				? '<p>' . esc_html__( 'Concierge Chat: the license is not active. Only administrators can see this notice.', 'concierge-chat' ) . '</p>'
				: '';
		}

		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- La versione è gestita dal servizio.
		wp_enqueue_script( 'concierge-chat-widget', $widget['script_url'], array(), null, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		return sprintf(
			'<concierge-chat public-key="%s" api-url="%s" language="%s"></concierge-chat>',
			esc_attr( $widget['public_key'] ),
			esc_url( ApiClient::base_url() ),
			esc_attr( substr( determine_locale(), 0, 2 ) )
		);
	}
}
