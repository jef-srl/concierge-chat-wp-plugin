<?php
/**
 * Client delle API del servizio.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Tutte le chiamate partono dal server: la licenza non arriva mai al browser. */
final class ApiClient {

	/** Indirizzo di produzione. */
	private const DEFAULT_URL = 'https://d1glhiyis55o68.cloudfront.net';

	/** Indirizzo base delle API, senza barra finale. CONCIERGE_CHAT_API_URL in wp-config.php lo sostituisce. */
	public static function base_url(): string {
		$url = defined( 'CONCIERGE_CHAT_API_URL' ) ? (string) CONCIERGE_CHAT_API_URL : self::DEFAULT_URL;

		/**
		 * Filtra l'indirizzo base delle API.
		 *
		 * @param string $url Indirizzo base.
		 */
		return untrailingslashit( (string) apply_filters( 'concierge_chat_api_url', $url ) );
	}

	/**
	 * Versione di un invio, in millisecondi: tra due versioni di un contenuto vince la più alta.
	 *
	 * Va presa prima di leggere il contenuto. La data di modifica del post non basta: è precisa
	 * al secondo e non cambia quando si aggiorna solo un custom field.
	 */
	public static function version(): int {
		return (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * Stato della licenza, scadenza, funzioni attive e utilizzo.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function license() {
		return $this->request( 'GET', '/v1/license' );
	}

	/**
	 * Quantità e peso di ciò che è nella knowledge.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function stats() {
		return $this->request( 'GET', '/v1/stats' );
	}

	/**
	 * Crea o aggiorna un documento della knowledge.
	 *
	 * @param array<string, mixed> $document Documento.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function put_document( array $document ) {
		return $this->request( 'PUT', '/v1/documents/' . rawurlencode( $document['id'] ), $document );
	}

	/**
	 * Toglie un documento dalla knowledge.
	 *
	 * @param int $post_id ID del post.
	 * @param int $version Versione, presa prima di decidere che il post va tolto.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function delete_document( int $post_id, int $version ) {
		return $this->request( 'DELETE', '/v1/documents/' . $post_id . '?version=' . $version );
	}

	/**
	 * Invia i prompt e i tipi di contenuto.
	 *
	 * @param array<string, mixed> $config Configurazione.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function put_config( array $config ) {
		return $this->request( 'PUT', '/v1/config', $config );
	}

	/**
	 * Definisce le tassonomie usate nei documenti.
	 *
	 * @param array<int, array<string, mixed>> $taxonomies Definizioni.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function put_taxonomies( array $taxonomies ) {
		return $this->request( 'PUT', '/v1/taxonomies', array( 'taxonomies' => $taxonomies ) );
	}

	/**
	 * Valuta e misura un campione di un tipo di contenuto. Non salva nulla.
	 *
	 * @param array<string, mixed> $sample Campione.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function evaluate( array $sample ) {
		return $this->request( 'POST', '/v1/evaluations', $sample );
	}

	/**
	 * L'errore è temporaneo e ha senso riprovare?
	 *
	 * @param \WP_Error $error Errore restituito dal client.
	 */
	public static function is_retryable( \WP_Error $error ): bool {
		$status = (int) ( $error->get_error_data()['status'] ?? 0 );
		// 0 = errore di rete. I problemi di configurazione non passano da soli.
		return 'concierge_chat_not_configured' !== $error->get_error_code() && ( 0 === $status || 429 === $status || $status >= 500 );
	}

	/**
	 * Esegue una chiamata.
	 *
	 * @param string                    $method Metodo HTTP.
	 * @param string                    $path   Percorso.
	 * @param array<string, mixed>|null $body   Corpo JSON.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( string $method, string $path, ?array $body = null ) {
		$base = self::base_url();
		$key  = Settings::license_key();
		if ( '' === $key ) {
			return new \WP_Error( 'concierge_chat_not_configured', 'License key is missing.' );
		}

		$args = array(
			'method'  => $method,
			// Il servizio può impiegare fino a 25 secondi, quando il suo database riparte da una pausa.
			'timeout' => 30,
			'headers' => array(
				// Con CloudFront davanti alle API la firma sostituisce Authorization: il codice va qui.
				'X-Concierge-License' => $key,
				'Authorization'       => 'Bearer ' . $key,
				'Accept'              => 'application/json',
				// Non home_url(): con un dominio per lingua cambierebbe con la lingua corrente.
				'X-Concierge-Site'    => (string) get_option( 'home' ),
				'User-Agent'          => 'ConciergeChat/' . CONCIERGE_CHAT_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
			),
		);
		if ( null !== $body ) {
			$json = wp_json_encode( $body );
			if ( false === $json ) {
				return new \WP_Error( 'concierge_chat_encoding', 'Content cannot be encoded as JSON.', array( 'status' => 422 ) );
			}
			$args['headers']['Content-Type'] = 'application/json';
			// CloudFront firma il corpo con questa impronta: senza, la richiesta viene rifiutata.
			$args['headers']['x-amz-content-sha256'] = hash( 'sha256', $json );
			$args['body']                            = $json;
		}

		$response = wp_remote_request( $base . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 ) {
			return is_array( $data ) ? $data : array();
		}
		return new \WP_Error(
			Messages::PREFIX . sanitize_key( $data['error']['code'] ?? "http_$status" ),
			// Descrizione tecnica in inglese: nel pannello va il testo di Messages.
			sanitize_text_field( $data['error']['message'] ?? "HTTP $status" ),
			array( 'status' => $status )
		);
	}
}
