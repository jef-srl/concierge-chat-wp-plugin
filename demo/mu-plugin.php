<?php
/**
 * Tipo di contenuto "Corsi" con tassonomia e campi ACF, solo per la demo.
 *
 * @package ConciergeChat
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'init',
	static function (): void {
		register_post_type(
			'corso',
			array(
				'labels'       => array(
					'name'          => 'Corsi',
					'singular_name' => 'Corso',
				),
				'public'       => true,
				'has_archive'  => 'corsi',
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-art',
				'supports'     => array( 'title', 'editor', 'excerpt', 'revisions' ),
			)
		);
		register_taxonomy(
			'tecnica',
			'corso',
			array(
				'label'        => 'Tecniche',
				'hierarchical' => true,
				'show_in_rest' => true,
			)
		);
	}
);

add_action(
	'acf/init',
	static function (): void {
		$field = static fn( string $name, string $label, string $type, array $more = array() ): array => array(
			'key'   => "field_demo_$name",
			'name'  => $name,
			'label' => $label,
			'type'  => $type,
		) + $more;
		acf_add_local_field_group(
			array(
				'key'      => 'group_demo_corso',
				'title'    => 'Dati del corso',
				'location' => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'corso',
						),
					),
				),
				'fields'   => array(
					$field( 'durata', 'Durata', 'text' ),
					$field( 'prezzo', 'Prezzo in euro', 'number' ),
					$field( 'livello', 'Livello', 'select', array( 'choices' => array( 'Base' => 'Base', 'Avanzato' => 'Avanzato' ) ) ),
					$field( 'inizio', 'Prossima data', 'date_picker' ),
					$field( 'docente', 'Docente', 'text' ),
					$field( 'materiali', 'Materiali inclusi', 'textarea' ),
					$field(
						'sede',
						'Sede',
						'group',
						array( 'sub_fields' => array( $field( 'citta', 'Città', 'text' ), $field( 'indirizzo', 'Indirizzo', 'text' ) ) )
					),
				),
			)
		);
	}
);
