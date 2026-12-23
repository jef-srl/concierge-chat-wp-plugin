<?php
/**
 * Lettura delle definizioni di Advanced Custom Fields.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Unico punto che conosce ACF. Senza ACF i valori restano quelli grezzi. */
final class Acf {

	/** Tipi di campo che salvano solo l'ID di un altro contenuto. */
	private const LINKS = array( 'post_object', 'relationship', 'page_link', 'taxonomy', 'user' );

	/** Tipi di campo che servono solo a impaginare il modulo. */
	private const LAYOUT = array( 'tab', 'message', 'accordion' );

	/**
	 * Rende leggibili i campi che collegano altri contenuti: nome e, se c'è, indirizzo.
	 *
	 * @param string $key     Nome del campo.
	 * @param mixed  $value   Valore grezzo.
	 * @param int    $post_id Post che contiene il campo.
	 * @return mixed Null se non resta alcun collegamento da mostrare.
	 */
	public static function readable( string $key, $value, int $post_id ) {
		$field = function_exists( 'get_field_object' ) ? get_field_object( $key, $post_id, false, false ) : false;
		$type  = $field['type'] ?? '';
		if ( ! in_array( $type, self::LINKS, true ) ) {
			return $value;
		}
		$links = array();
		foreach ( (array) $value as $item ) {
			$links[] = self::link( $type, $item );
		}
		$links = array_values( array_filter( $links ) );
		return is_array( $value ) && $links ? $links : ( $links[0] ?? null );
	}

	/**
	 * Campi definiti nei gruppi di un tipo di contenuto, anche se nessuno li ha ancora compilati.
	 *
	 * @param string $post_type Tipo di contenuto.
	 * @return array<string, string> Etichetta per nome del campo.
	 */
	public static function labels( string $post_type ): array {
		$labels = array();
		foreach ( function_exists( 'acf_get_field_groups' ) ? acf_get_field_groups() : array() as $group ) {
			if ( $group['active'] && self::applies( $group['location'], $post_type ) ) {
				$labels += self::flatten( acf_get_fields( $group ), '' );
			}
		}
		return $labels;
	}

	/**
	 * Il gruppo riguarda il tipo di contenuto? Le altre condizioni, come il template, si ignorano:
	 * il gruppo può comparire solo in alcuni post, ma i suoi campi vanno proposti lo stesso.
	 *
	 * @param array<int, array<int, array<string, string>>> $location  Alternative, ciascuna con le sue regole.
	 * @param string                                        $post_type Tipo di contenuto.
	 */
	private static function applies( array $location, string $post_type ): bool {
		foreach ( $location as $rules ) {
			$matches = array();
			foreach ( $rules as $rule ) {
				if ( 'post_type' === $rule['param'] ) {
					$matches[] = ( '==' === $rule['operator'] ) === in_array( $rule['value'], array( $post_type, 'all' ), true );
				} elseif ( str_starts_with( $rule['param'], 'page' ) ) {
					$matches[] = 'page' === $post_type;
				}
			}
			if ( $matches && ! in_array( false, $matches, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Nomi con cui ACF salva i campi: "sede_citta" in un gruppo, "orari_0_giorno" in un ripetitore.
	 *
	 * @param array<int, array<string, mixed>> $fields Definizioni.
	 * @param string                           $prefix Prefisso del campo che li contiene.
	 * @return array<string, string>
	 */
	private static function flatten( array $fields, string $prefix ): array {
		$labels = array();
		foreach ( array_filter( $fields ) as $field ) {
			$name = $prefix . $field['name'];
			if ( ! empty( $field['sub_fields'] ) ) {
				$labels += self::flatten( $field['sub_fields'], 'repeater' === $field['type'] ? "{$name}_0_" : "{$name}_" );
			} elseif ( '' !== $field['name'] && ! in_array( $field['type'], self::LAYOUT, true ) ) {
				$labels[ $name ] = (string) $field['label'];
			}
		}
		return $labels;
	}

	/**
	 * Nome e indirizzo dell'elemento collegato.
	 *
	 * @param string $type Tipo di campo.
	 * @param mixed  $item ID, o indirizzo per i page_link che puntano a un archivio.
	 * @return array<string, string>|null Null se non esiste o non è pubblico.
	 */
	private static function link( string $type, $item ): ?array {
		if ( 'page_link' === $type && is_string( $item ) && '' !== $item && ! is_numeric( $item ) ) {
			return array( 'name' => $item, 'url' => $item );
		}
		// Con zero get_post() restituirebbe il post corrente.
		$id = is_numeric( $item ) ? (int) $item : 0;
		if ( $id <= 0 ) {
			return null;
		}
		return match ( $type ) {
			'taxonomy' => self::term( $id ),
			'user'     => self::user( $id ),
			default    => self::post( $id ),
		};
	}

	/**
	 * Post collegato, solo se pubblicato e senza password.
	 *
	 * @param int $id ID.
	 * @return array<string, string>|null
	 */
	private static function post( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post || 'publish' !== get_post_status( $post ) || '' !== $post->post_password ) {
			return null;
		}
		$link = array( 'name' => Html::plain( $post->post_title ) );
		return is_post_publicly_viewable( $post ) ? $link + array( 'url' => (string) get_permalink( $post ) ) : $link;
	}

	/**
	 * Termine collegato.
	 *
	 * @param int $id ID.
	 * @return array<string, string>|null
	 */
	private static function term( int $id ): ?array {
		$term = get_term( $id );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$link = array( 'name' => Html::plain( $term->name ) );
		return is_taxonomy_viewable( $term->taxonomy ) ? $link + array( 'url' => (string) get_term_link( $term ) ) : $link;
	}

	/**
	 * Utente collegato: solo il nome pubblico. L'indirizzo della sua pagina contiene il nome di accesso.
	 *
	 * @param int $id ID.
	 * @return array<string, string>|null
	 */
	private static function user( int $id ): ?array {
		$user = get_userdata( $id );
		// WordPress usa il nome di accesso, a volte un'email, finché l'utente non ne sceglie uno pubblico.
		if ( ! $user || '' === $user->display_name || $user->display_name === $user->user_login || is_email( $user->display_name ) ) {
			return null;
		}
		return array( 'name' => Html::plain( $user->display_name ) );
	}
}
