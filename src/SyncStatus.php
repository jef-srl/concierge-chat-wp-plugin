<?php
/**
 * Stato di invio di un tipo di contenuto.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Conta i contenuti già inviati, quelli cambiati dopo l'invio e quelli in errore. */
final class SyncStatus {

	/**
	 * Conteggi di un tipo abilitato, letti dai dati che Syncer salva su ogni post.
	 *
	 * @param string $type Tipo di contenuto.
	 * @return array{total: int, sent: int, changed: int, errors: int}
	 */
	public static function of( string $type ): array {
		return Language::in_main( static fn(): array => self::counts( $type ) );
	}

	/**
	 * Conteggi nella lingua corrente.
	 *
	 * @param string $type Tipo di contenuto.
	 * @return array{total: int, sent: int, changed: int, errors: int}
	 */
	private static function counts( string $type ): array {
		$sent = array( array( 'key' => Syncer::META_HASH ) );
		add_filter( 'posts_where', array( self::class, 'only_changed' ) );
		$changed = self::count( $type, $sent );
		remove_filter( 'posts_where', array( self::class, 'only_changed' ) );

		return array(
			'total'   => self::count( $type ),
			'sent'    => self::count( $type, $sent ),
			'changed' => $changed,
			'errors'  => self::count( $type, array( array( 'key' => Syncer::META_ERROR ) ) ),
		);
	}

	/**
	 * Limita la query ai post modificati dopo l'ultimo invio.
	 *
	 * @param string $where Condizioni SQL.
	 */
	public static function only_changed( string $where ): string {
		global $wpdb;
		return $where . $wpdb->prepare(
			" AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} d WHERE d.post_id = {$wpdb->posts}.ID AND d.meta_key = %s
			AND {$wpdb->posts}.post_modified_gmt > DATE_ADD( '1970-01-01 00:00:00', INTERVAL CAST( d.meta_value AS UNSIGNED ) SECOND ) )",
			Syncer::META_DATE
		);
	}

	/**
	 * Numero di contenuti nelle scelte del pannello.
	 *
	 * @param string                           $type Tipo di contenuto.
	 * @param array<int, array<string, mixed>> $meta Condizioni sui dati del post.
	 */
	private static function count( string $type, array $meta = array() ): int {
		$query = new \WP_Query(
			Settings::scope_query( $type ) + array(
				'fields'         => 'ids',
				'posts_per_page' => 1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Solo nel pannello.
				'meta_query'     => $meta,
			)
		);
		return (int) $query->found_posts;
	}
}
