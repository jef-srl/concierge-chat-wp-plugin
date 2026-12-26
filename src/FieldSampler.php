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

	public const SAMPLE_SIZE = 50;

	/**
	 * Campi compilati nel campione.
	 *
	 * @param string $post_type Tipo di contenuto.
	 * @return array<string, string> Esempio di valore per nome del campo.
	 */
	public function sample( string $post_type ): array {
		global $wpdb;
		$recent = array(
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => self::SAMPLE_SIZE,
			'orderby'        => 'ID',
			'no_found_rows'  => true,
		);
		$ids    = Language::in_main( static fn(): array => ( new \WP_Query( $recent + Settings::scope_query( $post_type ) ) )->posts );
		if ( ! $ids ) {
			return array();
		}

		$places = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB -- Nessuna API elenca i campi di un gruppo di post; $places contiene solo segnaposto.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, MAX(LEFT(meta_value, 80)) AS example
				FROM {$wpdb->postmeta}
				WHERE post_id IN ($places) AND meta_value <> ''
				GROUP BY meta_key
				ORDER BY meta_key",
				$ids
			)
		);
		// phpcs:enable

		$fields = array();
		foreach ( $rows as $row ) {
			if ( ! FieldRules::is_internal( $row->meta_key, (string) $row->example ) ) {
				$fields[ $row->meta_key ] = (string) $row->example;
			}
		}
		return $fields;
	}
}
