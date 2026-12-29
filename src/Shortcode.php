<?php
/**
 * Chat nelle pagine pubbliche.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/**
 * Inserisce il web component della chat e carica il suo JavaScript dalla CDN: con [concierge_chat]
 * dentro una pagina, oppure con un pulsante flottante in tutte.
 */
final class Shortcode {

	public const TAG = 'concierge_chat';

	/**
	 * La pagina ha già una chat?
	 *
	 * @var bool
	 */
	private bool $shown = false;

	/**
	 * Costruttore.
	 *
	 * @param Account $account Stato dell'abbonamento.
	 */
	public function __construct( private Account $account ) {}

	/** Registra lo shortcode e il pulsante flottante. */
	public function register(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
		// Prima della priorità 20, quando WordPress stampa gli script in fondo alla pagina.
		add_action( 'wp_footer', array( $this, 'floating' ) );
	}

	/** HTML dello shortcode. */
	public function render(): string {
		// Durante la sincronizzazione la chat non fa parte del contenuto.
		if ( wp_doing_cron() ) {
			return '';
		}
		// I plugin SEO leggono il contenuto per la descrizione, ma lì la chat non si vede.
		$this->shown = $this->shown || ! doing_action( 'wp_head' );
		return $this->chat();
	}

	/** Pulsante flottante, se scelto nel pannello e se la pagina non ha già la chat. */
	public function floating(): void {
		$look = Settings::appearance();
		if ( 'floating' !== $look['display'] || $this->shown ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ogni attributo è già protetto.
		echo $this->chat( array( 'mode' => 'floating', 'position' => $look['position'] ) );
	}

	/**
	 * Elemento della chat, con titolo, saluto e colore scelti nel pannello.
	 *
	 * @param array<string, string> $attributes Altri attributi.
	 */
	private function chat( array $attributes = array() ): string {
		$widget = $this->account->widget();
		if ( null === $widget ) {
			return current_user_can( 'manage_options' )
				? '<p>' . esc_html__( 'Concierge Chat: the license is not active. Only administrators can see this notice.', 'concierge-chat' ) . '</p>'
				: '';
		}

		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- La versione è gestita dal servizio.
		wp_enqueue_script( 'concierge-chat-widget', $widget['script_url'], array(), null, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		$look       = Settings::appearance();
		$attributes = array(
			'public-key' => $widget['public_key'],
			'api-url'    => esc_url_raw( ApiClient::base_url() ),
			// Nel pannello vale la lingua del sito, come per i visitatori, non quella di chi amministra.
			'language'   => substr( is_admin() ? get_locale() : determine_locale(), 0, 2 ),
			'heading'    => $look['heading'],
			'welcome'    => $look['welcome'],
			'style'      => '' === $look['color'] ? '' : '--concierge-chat-accent:' . $look['color'],
		) + $attributes;

		$html = '';
		foreach ( array_filter( $attributes, 'strlen' ) as $name => $value ) {
			$html .= sprintf( ' %s="%s"', $name, esc_attr( $value ) );
		}
		return "<concierge-chat$html></concierge-chat>";
	}
}
