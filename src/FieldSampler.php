<?php
/**
 * Campionamento dei custom field.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Trova i campi davvero compilati leggendo un campione di post recenti. */
final class FieldSampler {

	private const SAMPLE_SIZE = 50;

	/**
	 * Campi compilati nel campione.
	 *
	 * @param string $post_type Tipo di contenuto.
	 * @return array<string, string> Esempio di valore per nome del campo.
	 */
	public function sample( string $post_type ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Nessuna API elenca i campi di un gruppo di post.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_key, MAX(LEFT(m.meta_value, 80)) AS example
				FROM {$wpdb->postmeta} m
				INNER JOIN (
					SELECT ID FROM {$wpdb->posts}
					WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'trash', 'inherit')
					ORDER BY ID DESC LIMIT %d
				) p ON p.ID = m.post_id
				WHERE m.meta_value <> ''
				GROUP BY m.meta_key
				ORDER BY m.meta_key",
				$post_type,
				self::SAMPLE_SIZE
			)
		);

		$fields = array();
		foreach ( $rows as $row ) {
			if ( ! FieldRules::is_internal( $row->meta_key, (string) $row->example ) ) {
				$fields[ $row->meta_key ] = (string) $row->example;
			}
		}
		return $fields;
	}
}
