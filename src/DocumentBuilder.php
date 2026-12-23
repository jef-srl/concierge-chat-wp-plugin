<?php
/**
 * Costruzione del documento da inviare.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Unisce il contenuto renderizzato e i dati a corredo scelti nel pannello. */
final class DocumentBuilder {

	/**
	 * Costruttore.
	 *
	 * @param Renderer $renderer Motore di rendering.
	 */
	public function __construct( private Renderer $renderer ) {}

	/**
	 * Costruisce il documento. La forma è quella di PUT /v1/documents/{id}.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function build( \WP_Post $post ) {
		$html = $this->renderer->render( $post );
		if ( is_wp_error( $html ) ) {
			return $html;
		}

		$config   = Settings::knowledge()[ $post->post_type ] ?? array();
		$type     = get_post_type_object( $post->post_type );
		$document = array(
			'id'                => (string) $post->ID,
			'type'              => $post->post_type,
			'type_label'        => $type ? $type->labels->singular_name : $post->post_type,
			'status'            => $post->post_status,
			'language'          => Language::of( $post ),
			'translation_group' => Language::group( $post ),
			'url'               => (string) get_permalink( $post ),
			'title'             => self::plain( $post->post_title ),
			'name'              => $post->post_name,
			'excerpt'           => self::plain( $post->post_excerpt ),
			'published_at'      => self::date( $post->post_date_gmt ),
			'modified_at'       => self::date( $post->post_modified_gmt ),
			'content'           => array(
				'html' => $html,
				'text' => self::text( $html ),
			),
			'taxonomies'        => $this->taxonomies( $post, $config['taxonomies'] ?? array() ),
			// Oggetto anche da vuoto: in JSON un array PHP vuoto diventerebbe [].
			'fields'            => (object) $this->fields( $post, $config['fields'] ?? array(), $config['prefixes'] ?? array() ),
		);

		/**
		 * Filtra il documento prima dell'invio.
		 *
		 * @param array<string, mixed> $document Documento.
		 * @param \WP_Post             $post     Post.
		 */
		return (array) apply_filters( 'concierge_chat_document', $document, $post );
	}

	/**
	 * Termini delle tassonomie scelte.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string[] $names Tassonomie.
	 * @return array<int, array<string, mixed>>
	 */
	private function taxonomies( \WP_Post $post, array $names ): array {
		$taxonomies = array();
		foreach ( $names as $name ) {
			$taxonomy = get_taxonomy( $name );
			$terms    = get_the_terms( $post, $name );
			if ( ! $taxonomy || ! is_array( $terms ) ) {
				continue;
			}
			$taxonomies[] = array(
				'name'  => $name,
				'label' => $taxonomy->label,
				'terms' => array_map(
					static fn( \WP_Term $term ): array => array(
						'id'     => $term->term_id,
						'slug'   => $term->slug,
						'name'   => self::plain( $term->name ),
						'parent' => $term->parent ? $term->parent : null,
						'path'   => self::path( $term ),
					),
					array_values( $terms )
				),
			);
		}
		return $taxonomies;
	}

	/**
	 * Nomi dalla radice al termine: il termine padre può non essere assegnato al post.
	 *
	 * @param \WP_Term $term Termine.
	 * @return string[]
	 */
	private static function path( \WP_Term $term ): array {
		$path = array( self::plain( $term->name ) );
		foreach ( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) as $id ) {
			$ancestor = get_term( $id, $term->taxonomy );
			if ( $ancestor instanceof \WP_Term ) {
				array_unshift( $path, self::plain( $ancestor->name ) );
			}
		}
		return $path;
	}

	/**
	 * Valori dei custom field scelti.
	 *
	 * @param \WP_Post $post     Post.
	 * @param string[] $names    Nomi esatti.
	 * @param string[] $prefixes Prefissi.
	 * @return array<string, mixed>
	 */
	private function fields( \WP_Post $post, array $names, array $prefixes ): array {
		$fields = array();
		foreach ( get_post_meta( $post->ID ) as $key => $raw ) {
			if ( ! FieldRules::matches( (string) $key, $names, $prefixes ) || FieldRules::is_internal( (string) $key, (string) $raw[0] ) ) {
				continue;
			}
			$values         = get_post_meta( $post->ID, $key, false );
			$fields[ $key ] = 1 === count( $values ) ? $values[0] : $values;
		}
		ksort( $fields );
		return $fields;
	}

	/**
	 * Data GMT in formato ISO 8601, null se assente (bozze).
	 *
	 * @param string $gmt Data GMT di WordPress.
	 */
	private static function date( string $gmt ): ?string {
		return '' === $gmt || str_starts_with( $gmt, '0000' ) ? null : str_replace( ' ', 'T', $gmt ) . 'Z';
	}

	/**
	 * Testo senza tag ed entità.
	 *
	 * @param string $value Valore.
	 */
	private static function plain( string $value ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Testo semplice che conserva gli a capo tra i blocchi.
	 *
	 * @param string $html HTML renderizzato.
	 */
	private static function text( string $html ): string {
		$html = preg_replace( '~<(?:br\s*/?|/(?:p|div|h[1-6]|li|tr|section|article|blockquote|figcaption))>~i', "$0\n", $html );
		$text = self::plain( (string) $html );
		return trim( (string) preg_replace( array( '/[ \t\x{00A0}]+/u', '/\s*\n\s*/u' ), array( ' ', "\n" ), $text ) );
	}
}
