<?php
/**
 * Sincronizzazione di un singolo post.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Allinea un post alla knowledge: lo invia, lo salta o lo toglie. */
final class Syncer {

	public const META_HASH  = '_concierge_chat_hash';
	public const META_DATE  = '_concierge_chat_synced_at';
	public const META_ERROR = '_concierge_chat_error';

	/**
	 * Costruttore.
	 *
	 * @param ApiClient       $client  Client delle API.
	 * @param DocumentBuilder $builder Costruttore del documento.
	 */
	public function __construct( private ApiClient $client, private DocumentBuilder $builder ) {}

	/**
	 * Il post risulta già inviato?
	 *
	 * @param int $post_id ID del post.
	 */
	public static function is_synced( int $post_id ): bool {
		return '' !== (string) get_post_meta( $post_id, self::META_HASH, true );
	}

	/** Dimentica tutti gli invii: con un'altra licenza la knowledge riparte vuota. */
	public static function forget(): void {
		foreach ( array( self::META_HASH, self::META_DATE, self::META_ERROR ) as $key ) {
			delete_post_meta_by_key( $key );
		}
	}

	/**
	 * Allinea il post allo stato attuale. Decide qui, non quando l'evento è stato creato.
	 *
	 * @param int  $post_id ID del post.
	 * @param bool $force   Invia anche se il contenuto non è cambiato.
	 * @return string|\WP_Error Esito: sent, unchanged, removed o skipped.
	 */
	public function sync( int $post_id, bool $force = false ) {
		$started = time();
		$post    = get_post( $post_id );
		if ( ! $post || ! Settings::is_eligible( $post ) ) {
			// Mai inviato e senza errori: il servizio non può averlo.
			$unknown = $post && ! self::is_synced( $post_id ) && ! metadata_exists( 'post', $post_id, self::META_ERROR );
			return $unknown && ! $force ? 'skipped' : $this->remove( $post_id );
		}

		$document = $this->builder->build( $post );
		if ( is_wp_error( $document ) ) {
			return $this->failed( $post_id, $document );
		}

		// La data di modifica cambia a ogni salvataggio: da sola non giustifica un nuovo invio.
		$hash = hash( 'sha256', (string) wp_json_encode( array_diff_key( $document, array( 'modified_at' => 1 ) ) ) );
		if ( ! $force && get_post_meta( $post_id, self::META_HASH, true ) === $hash ) {
			update_post_meta( $post_id, self::META_DATE, $started );
			delete_post_meta( $post_id, self::META_ERROR );
			return 'unchanged';
		}

		$result = $this->client->put_document( $document );
		if ( is_wp_error( $result ) ) {
			return $this->failed( $post_id, $result );
		}
		update_post_meta( $post_id, self::META_HASH, $hash );
		update_post_meta( $post_id, self::META_DATE, $started );
		delete_post_meta( $post_id, self::META_ERROR );
		return 'sent';
	}

	/**
	 * Toglie il documento dalla knowledge.
	 *
	 * @param int $post_id ID del post.
	 * @return string|\WP_Error
	 */
	private function remove( int $post_id ) {
		$synced = self::is_synced( $post_id );
		$result = $this->client->delete_document( $post_id );
		if ( is_wp_error( $result ) && 404 !== (int) ( $result->get_error_data()['status'] ?? 0 ) ) {
			return $this->failed( $post_id, $result );
		}
		foreach ( array( self::META_HASH, self::META_DATE, self::META_ERROR ) as $key ) {
			delete_post_meta( $post_id, $key );
		}
		return $synced ? 'removed' : 'skipped';
	}

	/**
	 * Annota l'errore sul post, se esiste ancora.
	 *
	 * @param int       $post_id ID del post.
	 * @param \WP_Error $error   Errore.
	 */
	private function failed( int $post_id, \WP_Error $error ): \WP_Error {
		if ( get_post( $post_id ) ) {
			update_post_meta( $post_id, self::META_ERROR, $error->get_error_message() );
		}
		return $error;
	}
}
