<?php
/**
 * Stato dell'abbonamento.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Conserva le ultime risposte di GET /v1/license e GET /v1/stats. */
final class Account {

	public const OPTION   = 'concierge_chat_account';
	private const MAX_AGE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Costruttore.
	 *
	 * @param ApiClient $client Client delle API.
	 */
	public function __construct( private ApiClient $client ) {}

	/** Aggiorna i dati quando cambia la licenza. */
	public function register(): void {
		add_action( 'add_option_' . Settings::LICENSE, array( $this, 'refresh' ), 10, 0 );
		add_action( 'update_option_' . Settings::LICENSE, array( $this, 'refresh' ), 10, 0 );
	}

	/**
	 * Dati salvati, riletti dalle API se vecchi. Da usare nel pannello.
	 *
	 * @return array{data: array<string, mixed>, error: string, fetched_at: int}
	 */
	public function fresh(): array {
		$stored = $this->stored();
		return time() - $stored['fetched_at'] > self::MAX_AGE ? $this->refresh() : $stored;
	}

	/**
	 * Dati salvati, senza chiamate di rete. Da usare nelle pagine pubbliche.
	 *
	 * @return array{data: array<string, mixed>, error: string, fetched_at: int}
	 */
	public function stored(): array {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), array( 'data' => array(), 'error' => '', 'fetched_at' => 0 ) );
	}

	/**
	 * Rilegge i dati dalle API.
	 *
	 * @return array{data: array<string, mixed>, error: string, fetched_at: int}
	 */
	public function refresh(): array {
		$result = $this->client->license();
		$failed = is_wp_error( $result );
		if ( ! $failed ) {
			// Le statistiche sono solo informative: se mancano, lo stato della licenza resta valido.
			$stats               = $this->client->stats();
			$result['knowledge'] = is_wp_error( $stats ) ? array() : $stats;
		}
		$state = array(
			// Un errore temporaneo non deve spegnere la chat nelle pagine pubbliche.
			'data'       => $failed ? ( ApiClient::is_retryable( $result ) ? $this->stored()['data'] : array() ) : $result,
			'error'      => $failed ? Messages::code( $result ) : '',
			'fetched_at' => time(),
		);
		update_option( self::OPTION, $state );
		return $state;
	}

	/**
	 * Modelli tra cui scegliere chi risponde, a partire da quello predefinito del servizio.
	 *
	 * @return array<int, array{id: string, name: string, eu_only: bool}>
	 */
	public function models(): array {
		return $this->fresh()['data']['models'] ?? array();
	}

	/**
	 * Dati pubblici per caricare la chat, null se la licenza non è attiva.
	 *
	 * @return array{public_key: string, script_url: string}|null
	 */
	public function widget(): ?array {
		$data   = $this->stored()['data'];
		$key    = $data['widget']['public_key'] ?? '';
		$script = $data['widget']['script_url'] ?? '';
		$scheme = wp_parse_url( $script, PHP_URL_SCHEME );
		$secure = 'https' === $scheme || ( 'http' === $scheme && 'local' === wp_get_environment_type() );
		if ( 'active' !== ( $data['status'] ?? '' ) || '' === $key || ! $secure ) {
			return null;
		}
		return array( 'public_key' => $key, 'script_url' => $script );
	}
}
