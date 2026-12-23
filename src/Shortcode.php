<?php
/**
 * Shortcode della chat.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** [concierge_chat] inserisce il contenitore e carica il JavaScript del servizio. */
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
				? '<p>' . esc_html__( 'Concierge Chat: licenza non attiva. Questo avviso è visibile solo agli amministratori.', 'concierge-chat' ) . '</p>'
				: '';
		}

		if ( ! wp_script_is( 'concierge-chat-widget' ) ) {
			// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- La versione è gestita dal servizio.
			wp_enqueue_script( 'concierge-chat-widget', $widget['script_url'], array(), null, array( 'in_footer' => true, 'strategy' => 'defer' ) );
			$config = array(
				'apiUrl'    => ApiClient::base_url(),
				'publicKey' => $widget['public_key'],
				'language'  => substr( determine_locale(), 0, 2 ),
			);
			wp_add_inline_script( 'concierge-chat-widget', 'window.ConciergeChatConfig = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
		return '<div class="concierge-chat" data-concierge-chat></div>';
	}
}
