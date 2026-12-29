<?php
/**
 * Lettura e sanificazione delle impostazioni.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Opzioni separate, una per scheda del pannello, più i tipi confermati. */
final class Settings {

	public const KNOWLEDGE = 'concierge_chat_knowledge';
	public const LICENSE   = 'concierge_chat_license';
	public const PROMPTS   = 'concierge_chat_prompts';
	/** Dove e come si vede la chat. */
	public const APPEARANCE = 'concierge_chat_appearance';
	/** Tipi confermati dopo la valutazione: solo questi si inviano. */
	public const CONFIRMED = 'concierge_chat_confirmed';

	/** Le pagine fanno sempre parte della knowledge, ma si configurano come gli altri tipi. */
	public const ALWAYS_ON = 'page';

	/** Tipi interni di WordPress e dei builder che non sono contenuti del sito. */
	private const EXCLUDED_TYPES = array( 'attachment', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'elementor_library', 'acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy' );

	/** Stati che non rappresentano mai una versione ufficiale. */
	private const EXCLUDED_STATUSES = array( 'auto-draft', 'inherit', 'trash' );

	/**
	 * Tipi di contenuto selezionabili nel pannello.
	 *
	 * @return array<string, \WP_Post_Type>
	 */
	public static function available_types(): array {
		$types = array_diff_key( get_post_types( array( 'show_ui' => true ), 'objects' ), array_flip( self::EXCLUDED_TYPES ) );

		/**
		 * Filtra i tipi di contenuto proposti nel pannello.
		 *
		 * @param array<string, \WP_Post_Type> $types Tipi di contenuto per nome.
		 */
		return (array) apply_filters( 'concierge_chat_available_types', $types );
	}

	/**
	 * Stati selezionabili nel pannello.
	 *
	 * @return array<string, string> Etichette per nome dello stato.
	 */
	public static function available_statuses(): array {
		$statuses = array();
		foreach ( get_post_stati( array( 'internal' => false ), 'objects' ) as $name => $status ) {
			if ( ! in_array( $name, self::EXCLUDED_STATUSES, true ) ) {
				$statuses[ $name ] = (string) $status->label;
			}
		}
		return $statuses;
	}

	/**
	 * Configurazione dei soli tipi abilitati.
	 *
	 * @return array<string, array{prompt: string, statuses: string[], taxonomies: string[], fields: string[], prefixes: string[]}>
	 */
	public static function knowledge(): array {
		$saved = get_option( self::KNOWLEDGE, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/** Codice di licenza, stringa vuota se non impostato. CONCIERGE_CHAT_LICENSE_KEY in wp-config.php lo sostituisce. */
	public static function license_key(): string {
		if ( defined( 'CONCIERGE_CHAT_LICENSE_KEY' ) ) {
			return (string) CONCIERGE_CHAT_LICENSE_KEY;
		}
		return (string) get_option( self::LICENSE, '' );
	}

	/**
	 * Scheda Risposte: prompt e modello. Senza modello risponde quello predefinito del servizio.
	 *
	 * @return array{site: string, answers: string, model: string}
	 */
	public static function prompts(): array {
		return wp_parse_args( (array) get_option( self::PROMPTS, array() ), array( 'site' => '', 'answers' => '', 'model' => '' ) );
	}

	/**
	 * Aspetto della chat. Titolo, saluto e colore vuoti lasciano quelli del widget.
	 *
	 * @return array{display: string, position: string, heading: string, welcome: string, color: string}
	 */
	public static function appearance(): array {
		return self::sanitize_appearance( get_option( self::APPEARANCE, array() ) );
	}

	/**
	 * Configurazione inviata al servizio: prompt generali, prompt dei tipi confermati e modello scelto.
	 *
	 * @return array{prompts: array<string, string>, content_types: array<int, array<string, string>>, model?: string}
	 */
	public static function remote_config(): array {
		$types = array();
		foreach ( array_intersect_key( self::knowledge(), array_flip( self::confirmed() ) ) as $name => $row ) {
			$type    = get_post_type_object( $name );
			$types[] = array(
				'name'   => $name,
				'label'  => $type ? $type->label : $name,
				'prompt' => $row['prompt'],
			);
		}
		$prompts = self::prompts();
		$config  = array(
			'prompts'       => array( 'site' => $prompts['site'], 'answers' => $prompts['answers'] ),
			'content_types' => $types,
		);
		return $config + array_filter( array( 'model' => $prompts['model'] ) );
	}

	/**
	 * Definizioni delle tassonomie scelte per i tipi confermati.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function remote_taxonomies(): array {
		$definitions = array();
		foreach ( array_intersect_key( self::knowledge(), array_flip( self::confirmed() ) ) as $type => $row ) {
			foreach ( $row['taxonomies'] as $name ) {
				$taxonomy = get_taxonomy( $name );
				if ( ! $taxonomy ) {
					continue;
				}
				$definitions[ $name ]                  ??= array(
					'name'           => $name,
					'label'          => $taxonomy->label,
					'singular_label' => $taxonomy->labels->singular_name,
					'description'    => $taxonomy->description,
					'hierarchical'   => $taxonomy->hierarchical,
					'content_types'  => array(),
				);
				$definitions[ $name ]['content_types'][] = $type;
			}
		}
		return array_values( $definitions );
	}

	/**
	 * Tipi confermati.
	 *
	 * @return string[]
	 */
	public static function confirmed(): array {
		return array_values( array_intersect( (array) get_option( self::CONFIRMED, array() ), array_keys( self::knowledge() ) ) );
	}

	/**
	 * Conferma un tipo abilitato, o tutti.
	 *
	 * @param string $type Tipo di contenuto, vuoto per tutti.
	 */
	public static function confirm( string $type = '' ): void {
		$enabled = array_keys( self::knowledge() );
		update_option( self::CONFIRMED, '' === $type ? $enabled : array_values( array_intersect( $enabled, array( ...self::confirmed(), $type ) ) ) );
	}

	/** Dimentica la conferma dei tipi disabilitati: se tornano, vanno rivalutati. */
	public static function prune_confirmed(): void {
		update_option( self::CONFIRMED, self::confirmed() );
	}

	/**
	 * Il post va inviato? Serve anche la conferma del suo tipo.
	 *
	 * @param \WP_Post $post Post da valutare.
	 */
	public static function is_eligible( \WP_Post $post ): bool {
		return in_array( $post->post_type, self::confirmed(), true ) && self::is_in_scope( $post );
	}

	/**
	 * Il post rientra nelle scelte del pannello, confermate o no?
	 *
	 * @param \WP_Post $post Post da valutare.
	 */
	public static function is_in_scope( \WP_Post $post ): bool {
		$config   = self::knowledge()[ $post->post_type ] ?? null;
		$eligible = null !== $config
			&& in_array( $post->post_status, $config['statuses'], true )
			&& ! in_array( $post->post_status, self::EXCLUDED_STATUSES, true )
			&& '' === $post->post_password
			&& Language::is_main( $post );

		/**
		 * Permette di escludere o includere un singolo post.
		 *
		 * @param bool     $eligible Esito calcolato dalle impostazioni.
		 * @param \WP_Post $post     Post valutato.
		 */
		return (bool) apply_filters( 'concierge_chat_is_eligible', $eligible, $post );
	}

	/**
	 * Argomenti di WP_Query per i contenuti di un tipo che rientrano nelle scelte del pannello.
	 *
	 * @param string $type Tipo di contenuto abilitato.
	 * @return array<string, mixed>
	 */
	public static function scope_query( string $type ): array {
		return array(
			'post_type'           => $type,
			'post_status'         => self::knowledge()[ $type ]['statuses'] ?? array( 'publish' ),
			'has_password'        => false,
			'ignore_sticky_posts' => true,
			'suppress_filters'    => false,
			// Letto da Polylang. Per WPML la query va fatta dentro Language::in_main().
			'lang'                => Language::main(),
		);
	}

	/**
	 * Sanifica la scheda Knowledge.
	 *
	 * @param mixed $input Valore inviato dal form, o già sanificato.
	 * @return array<string, array<string, string|string[]>>
	 */
	public static function sanitize_knowledge( $input ): array {
		$clean    = array();
		$types    = self::available_types();
		$statuses = array_keys( self::available_statuses() );

		foreach ( is_array( $input ) ? $input : array() as $type => $row ) {
			// Il form invia "enabled"; il valore già sanificato contiene solo i tipi abilitati.
			$is_form = isset( $row['form'] );
			if ( ! isset( $types[ $type ] ) || ! is_array( $row ) || ( $is_form && empty( $row['enabled'] ) && self::ALWAYS_ON !== $type ) ) {
				continue;
			}
			$chosen         = array_values( array_intersect( self::names( $row['statuses'] ?? array() ), $statuses ) );
			$clean[ $type ] = array(
				'prompt'     => sanitize_textarea_field( $row['prompt'] ?? '' ),
				'statuses'   => $chosen ? $chosen : array( 'publish' ),
				'taxonomies' => array_values( array_intersect( self::names( $row['taxonomies'] ?? array() ), get_object_taxonomies( $type ) ) ),
				'fields'     => self::merge( $row, 'fields' ),
				'prefixes'   => self::merge( $row, 'prefixes' ),
			);
		}
		if ( isset( $types[ self::ALWAYS_ON ] ) && ! isset( $clean[ self::ALWAYS_ON ] ) ) {
			$clean += self::sanitize_knowledge( array( self::ALWAYS_ON => array() ) );
		}
		return $clean;
	}

	/**
	 * Sanifica il codice di licenza. Il campo vuoto conserva quello salvato.
	 *
	 * @param mixed $input Array dal form, o stringa già sanificata.
	 */
	public static function sanitize_license( $input ): string {
		if ( is_string( $input ) ) {
			return sanitize_text_field( $input );
		}
		if ( ! empty( $input['remove'] ) ) {
			return '';
		}
		$key = sanitize_text_field( $input['key'] ?? '' );
		return '' === $key ? self::license_key() : $key;
	}

	/**
	 * Sanifica i prompt e il modello.
	 *
	 * @param mixed $input Valore inviato dal form.
	 * @return array{site: string, answers: string, model: string}
	 */
	public static function sanitize_prompts( $input ): array {
		$input = is_array( $input ) ? $input : array();
		return array(
			'site'    => sanitize_textarea_field( $input['site'] ?? '' ),
			'answers' => sanitize_textarea_field( $input['answers'] ?? '' ),
			// Se il modello non esiste più, risponde quello predefinito del servizio.
			'model'   => sanitize_key( $input['model'] ?? '' ),
		);
	}

	/**
	 * Sanifica l'aspetto della chat.
	 *
	 * @param mixed $input Valore inviato dal form, o già sanificato.
	 * @return array{display: string, position: string, heading: string, welcome: string, color: string}
	 */
	public static function sanitize_appearance( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$color = $input['color'] ?? '';
		return array(
			'display'  => 'floating' === ( $input['display'] ?? '' ) ? 'floating' : 'shortcode',
			'position' => 'left' === ( $input['position'] ?? '' ) ? 'left' : 'right',
			'heading'  => sanitize_text_field( $input['heading'] ?? '' ),
			'welcome'  => sanitize_textarea_field( $input['welcome'] ?? '' ),
			// Finisce in un attributo style: solo la forma #rrggbb.
			'color'    => is_string( $color ) && preg_match( '/\A#[0-9a-f]{6}\z/i', $color ) ? strtolower( $color ) : '',
		);
	}

	/**
	 * Unisce le voci spuntate e quelle scritte a mano, una per riga.
	 *
	 * @param array<string, mixed> $row Riga del form.
	 * @param string               $key Campo da unire.
	 * @return string[]
	 */
	private static function merge( array $row, string $key ): array {
		$typed = preg_split( '/\R/', (string) ( $row[ $key . '_extra' ] ?? '' ) );
		return self::names( array_merge( (array) ( $row[ $key ] ?? array() ), $typed ) );
	}

	/**
	 * Pulisce un elenco di nomi senza cambiarne maiuscole e trattini.
	 *
	 * @param mixed $values Elenco di nomi.
	 * @return string[]
	 */
	private static function names( $values ): array {
		$names = array_map( 'sanitize_text_field', array_filter( (array) $values, 'is_string' ) );
		return array_values( array_unique( array_filter( $names, static fn( string $name ): bool => '' !== $name ) ) );
	}
}
