<?php
/**
 * Aggiornamenti dalla bacheca, presi dai rilasci su GitHub.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress lo interroga grazie a Update URI, in concierge-chat.php.
 */
final class Updates {

	/** Descrizione dell'ultimo rilascio. È un file: le API di GitHub hanno un limite orario per IP. */
	public const INFO_URL = 'https://github.com/jef-srl/concierge-chat-wp-plugin/releases/latest/download/info.json';

	/** Gli aggiornamenti automatici sono già stati attivati una volta. */
	public const OPTION = 'concierge_chat_auto_update';

	private const SLUG = 'concierge-chat';

	/** Registra gli hook. */
	public static function register(): void {
		add_filter( 'update_plugins_github.com', array( self::class, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( self::class, 'details' ), 10, 3 );
		add_action( 'admin_init', array( self::class, 'enable_auto_update' ) );
	}

	/**
	 * Attiva gli aggiornamenti automatici, come il link nella pagina Plugin. Una volta sola: chi li spegne
	 * non se li ritrova accesi. Non all'attivazione, che non scatta sui siti dove il plugin c'è già.
	 */
	public static function enable_auto_update(): void {
		if ( get_site_option( self::OPTION ) ) {
			return;
		}
		update_site_option( self::OPTION, 1 );
		$plugins = (array) get_site_option( 'auto_update_plugins', array() );
		update_site_option( 'auto_update_plugins', array_values( array_unique( array_merge( $plugins, array( plugin_basename( CONCIERGE_CHAT_FILE ) ) ) ) ) );
	}

	/**
	 * Ultima versione pubblicata. Il confronto con quella installata lo fa WordPress.
	 *
	 * @param array<string, mixed>|false $update      Risposta di altri plugin.
	 * @param array<string, string>      $plugin_data Intestazioni del plugin.
	 * @param string                     $plugin_file File del plugin.
	 * @return array<string, mixed>|false
	 */
	public static function check( $update, array $plugin_data, string $plugin_file ) {
		// Il filtro vale per tutti i plugin con Update URI su GitHub.
		if ( plugin_basename( CONCIERGE_CHAT_FILE ) !== $plugin_file ) {
			return $update;
		}
		$info = self::info();
		return null === $info ? $update : array(
			'slug'         => self::SLUG,
			'version'      => $info['version'],
			'url'          => $info['homepage'],
			'package'      => $info['download_url'],
			'requires'     => $info['requires'],
			'requires_php' => $info['requires_php'],
			'tested'       => $info['tested'],
		);
	}

	/**
	 * Finestra con i dettagli della versione. Senza, WordPress cercherebbe nello store un plugin con lo stesso nome.
	 *
	 * @param false|object|array<string, mixed> $result Risposta di altri plugin.
	 * @param string                            $action Richiesta.
	 * @param object                            $args   Argomenti.
	 * @return false|object|array<string, mixed>
	 */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$info = self::info();
		return null === $info ? $result : (object) ( $info + array( 'download_link' => $info['download_url'] ) );
	}

	/**
	 * Legge la descrizione dell'ultimo rilascio, creata da scripts/build.sh.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function info(): ?array {
		$response = wp_remote_get( self::INFO_URL, array( 'timeout' => 10 ) );
		$info     = json_decode( wp_remote_retrieve_body( $response ), true );
		return 200 === wp_remote_retrieve_response_code( $response ) && isset( $info['version'], $info['download_url'] ) ? $info : null;
	}
}
