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
	 * @param \WP_Post $post    Post.
	 * @param int|null $version Versione, presa prima di leggere il post. Se manca vale l'ora attuale.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function build( \WP_Post $post, ?int $version = null ) {
		$version ??= ApiClient::version();
		return Language::in_main( fn() => $this->document( $post, $version ) );
	}

	/**
	 * Contenuto e dati del documento.
	 *
	 * @param \WP_Post $post    Post.
	 * @param int      $version Versione.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function document( \WP_Post $post, int $version ) {
		$html = $this->renderer->render( $post );
		if ( is_wp_error( $html ) ) {
			return $html;
		}

		$config   = Settings::knowledge()[ $post->post_type ] ?? array();
		$type     = get_post_type_object( $post->post_type );
		$document = array(
			'id'                => (string) $post->ID,
			'version'           => $version,
			'type'              => $post->post_type,
			'type_label'        => $type ? $type->labels->singular_name : $post->post_type,
			'status'            => $post->post_status,
			'language'          => Language::of( $post ),
			'translation_group' => Language::group( $post ),
			'url'               => (string) get_permalink( $post ),
			'title'             => Html::plain( $post->post_title ),
			'name'              => $post->post_name,
			'excerpt'           => Html::plain( $post->post_excerpt ),
			'published_at'      => self::date( $post->post_date_gmt ),
			'modified_at'       => self::date( $post->post_modified_gmt ),
			// Come content.rendered nelle API di WordPress: il testo lo ricava il servizio.
			'content'           => array( 'html' => $html ),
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
						'name'   => Html::plain( $term->name ),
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
		$path = array( Html::plain( $term->name ) );
		foreach ( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) as $id ) {
			$ancestor = get_term( $id, $term->taxonomy );
			if ( $ancestor instanceof \WP_Term ) {
				array_unshift( $path, Html::plain( $ancestor->name ) );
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
			$values = get_post_meta( $post->ID, $key, false );
			$value  = 1 === count( $values ) ? $values[0] : $values;
			$value  = Acf::readable( (string) $key, $value, $post->ID );
			if ( null !== $value ) {
				$fields[ $key ] = self::clean( $value );
			}
		}
		ksort( $fields );
		return $fields;
	}

	/**
	 * Pulisce l'HTML di un campo, anche dentro un array.
	 *
	 * @param mixed $value Valore.
	 * @return mixed
	 */
	private static function clean( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'clean' ), $value );
		}
		return is_string( $value ) ? Html::clean( $value ) : $value;
	}

	/**
	 * Data GMT in formato ISO 8601, null se assente (bozze).
	 *
	 * @param string $gmt Data GMT di WordPress.
	 */
	private static function date( string $gmt ): ?string {
		return '' === $gmt || str_starts_with( $gmt, '0000' ) ? null : str_replace( ' ', 'T', $gmt ) . 'Z';
	}
}
